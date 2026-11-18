<?php

declare(strict_types=1);

/**
 * Routes outbound HTTP/SMTP calls through external workers when the installation has any.
 *
 * Without paired workers nothing changes: callers perform the call directly. With workers,
 * a call never silently leaves through this server unless the owner allowed that fallback.
 */
final class EgressGateway
{
    /** Extra time a job may wait in the queue on top of the call's own timeout. */
    private const QUEUE_GRACE_SECONDS = 20;

    /** True when this call must go through a worker. */
    public static function shouldUseWorkers(): bool
    {
        if (!ExternalWorkerRepository::hasPairedWorkers()) {
            return false;
        }
        if (ExternalWorkerRepository::onlineCount() > 0) {
            return true;
        }
        return !ExternalWorkerRepository::allowDirectFallback();
    }

    /**
     * Hands a call to a worker and waits for its result.
     * @param array<string,mixed> $payload @return array<string,mixed>
     */
    public static function run(string $kind, array $payload, int $timeoutSeconds): array
    {
        self::purge();
        // Own connection: the job must be visible to the worker even if the caller is inside a transaction
        // (the OAuth token exchange validates the MCP client inside one).
        $pdo = Database::independentConnection();
        $timeoutSeconds = max(2, min(60, $timeoutSeconds));
        $expires = gmdate('Y-m-d H:i:s', time() + $timeoutSeconds + self::QUEUE_GRACE_SECONDS);
        $insert = $pdo->prepare('INSERT INTO egress_jobs (kind, payload_ciphertext, expires_at) VALUES (:kind, :payload, :expires)');
        $insert->execute(['kind' => $kind, 'payload' => PersonalData::encrypt(json_encode($payload + ['timeout' => $timeoutSeconds], JSON_THROW_ON_ERROR)), 'expires' => $expires]);
        $id = Database::lastInsertId($pdo);
        if (RedisClient::configured()) {
            try {
                WorkerRuntime::signal('egress', $id);
            } catch (Throwable) {
            }
        }
        $deadline = microtime(true) + $timeoutSeconds + self::QUEUE_GRACE_SECONDS + 5;
        $select = $pdo->prepare('SELECT status, result_ciphertext, error FROM egress_jobs WHERE id = :id');
        do {
            usleep(200_000);
            $select->execute(['id' => $id]);
            $job = $select->fetch();
            if (!is_array($job)) {
                throw new RuntimeException('A chamada externa foi descartada antes de concluir.');
            }
            if ($job['status'] === 'done') {
                $result = json_decode(PersonalData::decrypt((string) $job['result_ciphertext']), true, 32, JSON_THROW_ON_ERROR);
                $pdo->prepare('DELETE FROM egress_jobs WHERE id = :id')->execute(['id' => $id]);
                return is_array($result) ? $result : [];
            }
            if ($job['status'] === 'failed') {
                $pdo->prepare('DELETE FROM egress_jobs WHERE id = :id')->execute(['id' => $id]);
                throw new RuntimeException((string) ($job['error'] ?: 'O worker externo não conseguiu concluir a chamada.'));
            }
        } while (microtime(true) < $deadline);
        // A queued job must never run late; a claimed one may still finish, so its result is uncertain.
        $expire = $pdo->prepare("UPDATE egress_jobs SET status = 'expired', completed_at = :now WHERE id = :id AND status = 'queued'");
        $expire->execute(['now' => gmdate('Y-m-d H:i:s'), 'id' => $id]);
        throw new RuntimeException($expire->rowCount() === 1
            ? 'Nenhum worker externo disponível atendeu a chamada a tempo.'
            : 'O worker externo não confirmou o resultado da chamada a tempo.');
    }

    /** Next job for a worker (with a lease), or null. @return array<string,mixed>|null */
    public static function claim(int $workerId): ?array
    {
        $pdo = Database::connection();
        $now = gmdate('Y-m-d H:i:s');
        $pdo->beginTransaction();
        try {
            $suffix = Database::supportsForUpdate() ? ' FOR UPDATE' . (Database::isPostgreSql() ? ' SKIP LOCKED' : '') : '';
            $select = $pdo->prepare("SELECT id, kind, payload_ciphertext, expires_at FROM egress_jobs WHERE status = 'queued' AND expires_at > :now ORDER BY id ASC LIMIT 1" . $suffix);
            $select->execute(['now' => $now]);
            $job = $select->fetch();
            if (!is_array($job)) {
                $pdo->commit();
                return null;
            }
            $payload = json_decode(PersonalData::decrypt((string) $job['payload_ciphertext']), true, 32, JSON_THROW_ON_ERROR);
            $lease = bin2hex(random_bytes(16));
            $timeout = (int) ($payload['timeout'] ?? 15);
            $pdo->prepare("UPDATE egress_jobs SET status = 'claimed', worker_id = :worker, lease_token = :lease, lease_until = :until WHERE id = :id")
                ->execute(['worker' => $workerId, 'lease' => $lease, 'until' => gmdate('Y-m-d H:i:s', time() + $timeout + 15), 'id' => $job['id']]);
            $pdo->commit();
            return ['id' => (int) $job['id'], 'kind' => (string) $job['kind'], 'lease' => $lease, 'payload' => $payload];
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $error;
        }
    }

    /** Stores a worker's outcome for a job it holds the lease of. @param array<string,mixed>|null $result */
    public static function complete(int $workerId, int $jobId, string $lease, bool $ok, ?array $result, string $error = ''): bool
    {
        $statement = Database::connection()->prepare(
            "UPDATE egress_jobs SET status = :status, result_ciphertext = :result, error = :error, completed_at = :now "
            . "WHERE id = :id AND worker_id = :worker AND lease_token = :lease AND status = 'claimed'"
        );
        $statement->execute([
            'status' => $ok ? 'done' : 'failed',
            'result' => $ok ? PersonalData::encrypt(json_encode($result ?? [], JSON_THROW_ON_ERROR)) : null,
            'error' => $ok ? null : mb_substr(trim(preg_replace('/[\p{C}]+/u', ' ', $error) ?? ''), 0, 400),
            'now' => gmdate('Y-m-d H:i:s'), 'id' => $jobId, 'worker' => $workerId, 'lease' => $lease,
        ]);
        return $statement->rowCount() === 1;
    }

    /** @return array{queued:int,claimed:int} */
    public static function queueStats(): array
    {
        $rows = Database::connection()->query("SELECT status, COUNT(*) AS total FROM egress_jobs WHERE status IN ('queued','claimed') GROUP BY status")->fetchAll();
        $stats = ['queued' => 0, 'claimed' => 0];
        foreach ($rows as $row) {
            $stats[(string) $row['status']] = (int) $row['total'];
        }
        return $stats;
    }

    /** Payloads hold credentials (SMTP password, auth headers): never keep them around. */
    private static function purge(): void
    {
        if (random_int(1, 20) !== 1) {
            return;
        }
        Database::independentConnection()->prepare('DELETE FROM egress_jobs WHERE expires_at < :cutoff')
            ->execute(['cutoff' => gmdate('Y-m-d H:i:s', time() - 3600)]);
    }
}
