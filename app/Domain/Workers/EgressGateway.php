<?php

declare(strict_types=1);

namespace App\Domain\Workers;

use App\Domain\Workers\Contracts\EgressPayloadCipherInterface;
use Closure;
use Illuminate\Database\DatabaseManager;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Routes outbound HTTP calls through external workers when the installation has any.
 *
 * Without paired workers nothing changes: callers perform the call directly. With workers,
 * a call never silently leaves through this server unless the owner explicitly allowed fallback.
 */
final class EgressGateway
{
    /** Extra time a job may wait in the queue on top of the call's own timeout. */
    private const QUEUE_GRACE_SECONDS = 20;

    private ?PDO $cachedIndependentPdo = null;

    /** @var (Closure(): PDO)|null */
    private readonly ?Closure $independentPdoResolver;

    /** @var (Closure(int): void)|null */
    private readonly ?Closure $pollSleeper;

    /** @var (Closure(): float)|null */
    private readonly ?Closure $microtime;

    /**
     * @param (Closure(): PDO)|null $independentPdoResolver
     * @param (Closure(int): void)|null $pollSleeper
     * @param (Closure(): float)|null $microtime
     */
    public function __construct(
        private readonly DatabaseManager $db,
        private readonly ExternalWorkerRepository $workers,
        private readonly EgressPayloadCipherInterface $cipher = new EgressPayloadCipher(),
        private readonly ?WorkerRuntime $runtime = null,
        ?Closure $independentPdoResolver = null,
        ?Closure $pollSleeper = null,
        ?Closure $microtime = null,
        private readonly int $purgeProbabilityDenominator = 20,
    ) {
        $this->independentPdoResolver = $independentPdoResolver;
        $this->pollSleeper = $pollSleeper;
        $this->microtime = $microtime;
    }

    /**
     * True when outbound calls must be routed through an external worker.
     */
    public function shouldUseWorkers(): bool
    {
        if (!$this->workers->hasPairedWorkers()) {
            return false;
        }
        if ($this->workers->onlineCount() > 0) {
            return true;
        }

        return !$this->workers->allowDirectFallback();
    }

    /**
     * Hands a call to an external worker via an independent database connection and awaits its result.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function run(string $kind, array $payload, int $timeoutSeconds): array
    {
        if ($kind !== 'http') {
            throw new RuntimeException('Unsupported egress job kind.');
        }
        $this->maybePurgeExpiredJobs();

        // Uses an independent connection on PostgreSQL so the queued job commits immediately and is visible
        // to external workers even when the caller is inside an open transaction (e.g., OAuth/MCP checks).
        $pdo = $this->independentPdo();
        $boundedTimeout = max(2, min(60, $timeoutSeconds));
        $expires = gmdate('Y-m-d H:i:sP', time() + $boundedTimeout + self::QUEUE_GRACE_SECONDS);
        $encryptedPayload = $this->cipher->encrypt(
            json_encode($payload + ['timeout' => $boundedTimeout], JSON_THROW_ON_ERROR),
        );

        $id = $this->insertJob($pdo, $kind, $encryptedPayload, $expires);
        $this->runtime?->signal('egress', $id);

        $deadline = $this->nowFloat() + $boundedTimeout + self::QUEUE_GRACE_SECONDS + 5;
        $select = $pdo->prepare('SELECT status, result_ciphertext, error FROM egress_jobs WHERE id = :id');
        do {
            $this->sleepMicroseconds(200_000);
            $select->execute(['id' => $id]);
            /** @var array<string, mixed>|false $job */
            $job = $select->fetch(PDO::FETCH_ASSOC);
            if (!is_array($job)) {
                throw new RuntimeException('A chamada externa foi descartada antes de concluir.');
            }
            if ($job['status'] === 'done') {
                $decoded = json_decode(
                    $this->cipher->decrypt((string) $job['result_ciphertext']),
                    true,
                    32,
                    JSON_THROW_ON_ERROR,
                );
                $pdo->prepare('DELETE FROM egress_jobs WHERE id = :id')->execute(['id' => $id]);

                return is_array($decoded) ? $decoded : [];
            }
            if ($job['status'] === 'failed') {
                $pdo->prepare('DELETE FROM egress_jobs WHERE id = :id')->execute(['id' => $id]);
                $errorMessage = is_string($job['error'] ?? null) && $job['error'] !== ''
                    ? $job['error']
                    : 'O worker externo não conseguiu concluir a chamada.';
                throw new RuntimeException($errorMessage);
            }
        } while ($this->nowFloat() < $deadline);

        // A queued job must never execute late; a claimed one may still complete, so its outcome is uncertain.
        $expire = $pdo->prepare(
            "UPDATE egress_jobs SET status = 'expired', completed_at = :now WHERE id = :id AND status = 'queued'"
        );
        $expire->execute(['now' => gmdate('Y-m-d H:i:sP'), 'id' => $id]);

        throw new RuntimeException(
            $expire->rowCount() === 1
                ? 'Nenhum worker externo disponível atendeu a chamada a tempo.'
                : 'O worker externo não confirmou o resultado da chamada a tempo.',
        );
    }

    /**
     * Claims the next non-expired queued job for a worker under a lease, or returns null.
     *
     * @return array{id: int, kind: string, lease: string, payload: array<string, mixed>}|null
     */
    public function claim(int $workerId): ?array
    {
        $pdo = $this->db->connection()->getPdo();
        $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $now = gmdate('Y-m-d H:i:sP');

        $ownsTransaction = !$pdo->inTransaction();
        if ($ownsTransaction) {
            $pdo->beginTransaction();
        } else {
            $pdo->exec('SAVEPOINT grupizo_egress_claim');
        }

        try {
            $suffix = $driver === 'pgsql' ? ' FOR UPDATE SKIP LOCKED' : '';
            $select = $pdo->prepare(
                "SELECT id, kind, payload_ciphertext, expires_at FROM egress_jobs "
                . "WHERE kind = 'http' AND status = 'queued' AND expires_at > :now ORDER BY id ASC LIMIT 1" . $suffix
            );
            $select->execute(['now' => $now]);
            /** @var array<string, mixed>|false $job */
            $job = $select->fetch(PDO::FETCH_ASSOC);
            if (!is_array($job)) {
                if ($ownsTransaction) {
                    $pdo->commit();
                } else {
                    $pdo->exec('RELEASE SAVEPOINT grupizo_egress_claim');
                }

                return null;
            }

            $decodedPayload = json_decode(
                $this->cipher->decrypt((string) $job['payload_ciphertext']),
                true,
                32,
                JSON_THROW_ON_ERROR,
            );
            /** @var array<string, mixed> $payload */
            $payload = is_array($decodedPayload) ? $decodedPayload : [];
            $lease = bin2hex(random_bytes(16));
            $timeout = is_int($payload['timeout'] ?? null) ? $payload['timeout'] : 15;

            $pdo->prepare(
                "UPDATE egress_jobs SET status = 'claimed', worker_id = :worker, lease_token = :lease, lease_until = :until WHERE id = :id"
            )->execute([
                'worker' => $workerId,
                'lease' => $lease,
                'until' => gmdate('Y-m-d H:i:sP', time() + $timeout + 15),
                'id' => $job['id'],
            ]);

            if ($ownsTransaction) {
                $pdo->commit();
            } else {
                $pdo->exec('RELEASE SAVEPOINT grupizo_egress_claim');
            }

            return [
                'id' => (int) $job['id'],
                'kind' => (string) $job['kind'],
                'lease' => $lease,
                'payload' => $payload,
            ];
        } catch (Throwable $error) {
            if ($ownsTransaction) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
            } else {
                $pdo->exec('ROLLBACK TO SAVEPOINT grupizo_egress_claim');
            }
            throw $error;
        }
    }

    /**
     * Stores a worker's outcome for a job whose lease it holds.
     *
     * @param array<string, mixed>|null $result
     */
    public function complete(
        int $workerId,
        int $jobId,
        string $lease,
        bool $ok,
        ?array $result,
        string $error = '',
    ): bool {
        $statement = $this->db->connection()->getPdo()->prepare(
            'UPDATE egress_jobs SET status = :status, result_ciphertext = :result, error = :error, completed_at = :now '
            . "WHERE id = :id AND worker_id = :worker AND lease_token = :lease AND kind = 'http' AND status = 'claimed'"
        );
        $statement->execute([
            'status' => $ok ? 'done' : 'failed',
            'result' => $ok ? $this->cipher->encrypt(json_encode($result ?? [], JSON_THROW_ON_ERROR)) : null,
            'error' => $ok ? null : mb_substr(trim(preg_replace('/[\p{C}]+/u', ' ', $error) ?? ''), 0, 400),
            'now' => gmdate('Y-m-d H:i:sP'),
            'id' => $jobId,
            'worker' => $workerId,
            'lease' => $lease,
        ]);

        return $statement->rowCount() === 1;
    }

    /**
     * @return array{queued: int, claimed: int}
     */
    public function queueStats(): array
    {
        $statement = $this->db->connection()->getPdo()->query(
            "SELECT status, COUNT(*) AS total FROM egress_jobs WHERE kind = 'http' AND status IN ('queued', 'claimed') GROUP BY status"
        );
        /** @var list<array<string, mixed>> $rows */
        $rows = $statement !== false ? $statement->fetchAll(PDO::FETCH_ASSOC) : [];

        $stats = ['queued' => 0, 'claimed' => 0];
        foreach ($rows as $row) {
            $status = (string) ($row['status'] ?? '');
            if ($status === 'queued' || $status === 'claimed') {
                $stats[$status] = (int) $row['total'];
            }
        }

        return $stats;
    }

    public function independentPdo(): PDO
    {
        if ($this->independentPdoResolver !== null) {
            return ($this->independentPdoResolver)();
        }

        $connection = $this->db->connection();
        if ($connection->getDriverName() === 'sqlite') {
            return $connection->getPdo();
        }

        if ($this->cachedIndependentPdo instanceof PDO) {
            return $this->cachedIndependentPdo;
        }

        /** @var array<string, mixed> $config */
        $config = $connection->getConfig();
        $host = (string) ($config['host'] ?? '127.0.0.1');
        $port = (int) ($config['port'] ?? 5432);
        $database = (string) ($config['database'] ?? '');
        $sslMode = (string) ($config['sslmode'] ?? 'prefer');
        $dsn = sprintf('pgsql:host=%s;port=%d;dbname=%s;sslmode=%s', $host, $port, $database, $sslMode);

        $pdo = new PDO(
            $dsn,
            is_string($config['username'] ?? null) ? $config['username'] : null,
            is_string($config['password'] ?? null) ? $config['password'] : null,
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
                PDO::ATTR_STRINGIFY_FETCHES => false,
            ],
        );
        $pdo->exec("SET TIME ZONE 'UTC'");
        $pdo->exec("SET application_name = 'grupizo-egress'");

        return $this->cachedIndependentPdo = $pdo;
    }

    private function insertJob(PDO $pdo, string $kind, string $encryptedPayload, string $expires): int
    {
        $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver === 'pgsql') {
            $insert = $pdo->prepare(
                'INSERT INTO egress_jobs (kind, payload_ciphertext, expires_at) VALUES (:kind, :payload, :expires) RETURNING id'
            );
            $insert->execute(['kind' => $kind, 'payload' => $encryptedPayload, 'expires' => $expires]);

            return (int) $insert->fetchColumn();
        }

        $insert = $pdo->prepare(
            'INSERT INTO egress_jobs (kind, payload_ciphertext, expires_at) VALUES (:kind, :payload, :expires)'
        );
        $insert->execute(['kind' => $kind, 'payload' => $encryptedPayload, 'expires' => $expires]);

        return (int) $pdo->lastInsertId();
    }

    /**
     * HTTP payloads may hold OAuth headers. Retired SMTP rows are kept for history.
     */
    private function maybePurgeExpiredJobs(): void
    {
        $denominator = max(1, $this->purgeProbabilityDenominator);
        if ($denominator > 1 && random_int(1, $denominator) !== 1) {
            return;
        }

        $this->independentPdo()
            ->prepare("DELETE FROM egress_jobs WHERE kind = 'http' AND expires_at < :cutoff")
            ->execute(['cutoff' => gmdate('Y-m-d H:i:sP', time() - 3600)]);
    }

    private function sleepMicroseconds(int $microseconds): void
    {
        if ($this->pollSleeper !== null) {
            ($this->pollSleeper)($microseconds);

            return;
        }

        usleep($microseconds);
    }

    private function nowFloat(): float
    {
        if ($this->microtime !== null) {
            return ($this->microtime)();
        }

        return microtime(true);
    }
}
