<?php

declare(strict_types=1);

namespace App\Domain\Campaigns;

use App\Domain\WhatsApp\WhatsAppConnector;
use App\Support\LegacyDb;
use Closure;
use DateMalformedStringException;
use DateTimeImmutable;
use DomainException;
use LogicException;
use PDO;
use Throwable;

/**
 * Durable transport protocol for the shared campaign-model workflow.
 * Domain validation/reservation must occur in the caller's transaction first.
 * This protocol never repeats an attempted external effect, including after restart.
 */
final class CampaignModelTransition
{
    private const INVALID_RECEIPT_SCHEDULE = 'MODEL_RECEIPT_INVALID_SCHEDULE';

    public function __construct(
        private PDO $pdo,
        private Closure $cancel,
        private Closure $inspectJob,
        private Closure $create,
        private Closure $inspectOperation,
        private Closure $mayStart,
        private Closure $applyLocal
    ) {
    }

    /**
     * @param array<mixed> $previousJobs
     * @param array<mixed> $snapshot
     */
    public static function reserve(
        PDO $pdo,
        string $operationId,
        int $campaignId,
        int $userId,
        array $snapshot,
        array $previousJobs
    ): void {
        if (!$pdo->inTransaction() || preg_match('/^[a-f0-9]{48}$/D', $operationId) !== 1
            || $campaignId < 1 || $userId < 1 || !array_is_list($previousJobs)) {
            throw new LogicException('Model transition requires a validated transactional reservation.');
        }
        $seen = [];
        foreach ($previousJobs as $job) {
            if (!is_array($job) || preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $job['connection_id'] ?? '') !== 1
                || preg_match('/^[0-9a-f-]{36}$/iD', $job['job_id'] ?? '') !== 1) {
                throw new DomainException('Previous model job has no observable identity.');
            }
            $identity = $job['connection_id'] . '/' . $job['job_id'];
            if (isset($seen[$identity])) {
                throw new DomainException('Duplicate previous model job.');
            }
            $seen[$identity] = true;
        }
        $encoded = self::encode($snapshot);
        $jobs = self::encode($previousJobs);
        $hash = hash('sha256', self::encode([$campaignId, $userId, $snapshot, $previousJobs]));
        $q = $pdo->prepare('SELECT * FROM campaign_model_transitions WHERE operation_id=?');
        $q->execute([$operationId]);
        $existing = $q->fetch(PDO::FETCH_ASSOC);
        if (is_array($existing)) {
            if (!hash_equals($existing['parameters_hash'], $hash)) {
                throw new DomainException('Model operation parameters changed.');
            }
            return;
        }
        // active_campaign_id is a nullable UNIQUE fence. Uncertain rows retain it.
        $pdo->prepare('INSERT INTO campaign_model_transitions '
            . '(operation_id,campaign_id,active_campaign_id,user_id,parameters_hash,snapshot_json,previous_jobs_json) '
            . 'VALUES (?,?,?,?,?,?,?)')->execute([$operationId,$campaignId,$campaignId,$userId,$hash,$encoded,$jobs]);
    }

    /**
     * The caller owns the campaign lock and the reservation transaction.
     * Only a panel save with no current or prior connector work may complete inline.
     */
    public function completeLocalOnly(string $operationId): bool
    {
        if (!$this->pdo->inTransaction()) {
            throw new LogicException('Local model completion requires the reservation transaction.');
        }

        $row = $this->row($operationId);
        $snapshot = json_decode($row['snapshot_json'], true, 64, JSON_THROW_ON_ERROR);
        if (!in_array($row['stage'], ['queued', 'created'], true)
            || (int) $row['active_campaign_id'] !== (int) $row['campaign_id']
            || $row['new_job_id'] !== null || $row['receipt_json'] !== null || $row['last_effect'] !== null
            || (int) $row['previous_job_index'] !== 0
            || json_decode($row['previous_jobs_json'], true, 64, JSON_THROW_ON_ERROR) !== []
            || ($snapshot['authorization'] ?? null) !== null
            || ($snapshot['mode'] ?? null) !== 'now'
            || ($snapshot['instance_id'] ?? null) !== null
            || ($snapshot['schedule_id'] ?? null) !== null
            || ($snapshot['draft_id'] ?? null) !== null
            || ($snapshot['targets'] ?? null) !== []
            || ($snapshot['transport_required'] ?? null) !== false) {
            return false;
        }

        if (!($this->mayStart)($row)) {
            throw new DomainException('Campanha não autorizada.');
        }

        return $this->apply($row)['stage'] === 'completed';
    }

    /** @return array<mixed> */
    public function row(string $operationId): array
    {
        $q = $this->pdo->prepare('SELECT * FROM campaign_model_transitions WHERE operation_id=?');
        $q->execute([$operationId]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            throw new DomainException('Model transition not found.');
        }
        return $row;
    }

    /**
     * Observation cannot cancel, create, apply configuration or release the campaign fence.
     * @return array<mixed>
     */
    public function observe(string $operationId): array
    {
        $row = $this->row($operationId);
        if (in_array($row['stage'], ['cancelling','cancel_uncertain'], true)) {
            $jobs = json_decode($row['previous_jobs_json'], true, 64, JSON_THROW_ON_ERROR);
            $job = $jobs[(int)$row['previous_job_index']];
            try {
                $receipt = ($this->inspectJob)($job);
            } catch (Throwable) {
                $receipt = null;
            }
            if (is_array($receipt) && ($receipt['id'] ?? $receipt['jobId'] ?? null) === $job['job_id']
                && ($receipt['status'] ?? null) === 'cancelled') {
                $this->pdo->prepare("UPDATE campaign_model_transitions SET stage='queued',previous_job_index=previous_job_index+1,"
                    . "last_effect='previous_cancelled',receipt_json=?,last_error=NULL,updated_at=CURRENT_TIMESTAMP "
                    . "WHERE operation_id=? AND previous_job_index=? AND stage IN ('cancelling','cancel_uncertain')")
                    ->execute([self::encode($receipt),$operationId,$row['previous_job_index']]);
            } else {
                $this->transition($row, 'cancel_uncertain', 'Previous cancellation has no confirmed receipt.');
            }
        } elseif (in_array($row['stage'], ['creating','create_uncertain'], true)) {
            $receipt = $this->creationReceipt($row);
            if ($receipt !== null) {
                $this->pdo->prepare("UPDATE campaign_model_transitions SET stage='created',new_job_id=?,receipt_json=?,"
                    . "last_effect='new_job_observed',last_error=NULL,updated_at=CURRENT_TIMESTAMP "
                    . "WHERE operation_id=? AND stage IN ('creating','create_uncertain')")
                    ->execute([$receipt['jobId'] ?? $receipt['id'],self::encode($receipt),$operationId]);
            } else {
                $this->transition($row, 'create_uncertain', 'New model job has no observable receipt.');
            }
        }
        return $this->row($operationId);
    }

    /**
     * One effect per invocation; a fresh process resumes exclusively from committed evidence.
     * @return array<mixed>
     */
    public function processOne(string $operationId): array
    {
        if (PHP_SAPI !== 'cli' || $this->pdo->inTransaction()) {
            throw new LogicException('Model transport must run in a worker outside a SQL transaction.');
        }
        $row = $this->observe($operationId);
        if ($row['stage'] === 'created') {
            $row = $this->refreshInvalidCreationSchedule($row);
            return $row['stage'] === 'created' && $row['last_error'] !== self::INVALID_RECEIPT_SCHEDULE
                ? $this->apply($row) : $row;
        }
        if ($row['stage'] !== 'queued' || !($this->mayStart)($row)) {
            return $row;
        }
        $jobs = json_decode($row['previous_jobs_json'], true, 64, JSON_THROW_ON_ERROR);
        $index = (int)$row['previous_job_index'];
        $snapshot = json_decode($row['snapshot_json'], true, 64, JSON_THROW_ON_ERROR);
        if ($index === count($jobs) && ($snapshot['transport_required'] ?? true) === false) {
            if ($this->transition($row, 'created')) {
                return $this->apply($this->row($operationId));
            }
            return $this->row($operationId);
        }
        $stage = $index < count($jobs) ? 'cancelling' : 'creating';
        if (!$this->transition($row, $stage)) {
            return $this->row($operationId);
        }
        // Claim commits before transport. A crashed claimant is uncertain, never automatically retried.
        $claimed = $this->row($operationId);
        try {
            if (!($this->mayStart)($claimed)) {
                // No external call occurred, so it is safe to return to the pre-transport state.
                $this->transition($claimed, 'queued');
                return $this->row($operationId);
            }
            if ($stage === 'cancelling') {
                ($this->cancel)($jobs[$index], $claimed);
            } else {
                if (($this->create)($claimed) === true) {
                    $this->reconcileMissingCreation($operationId, false, 'creating');
                }
            }
        } catch (Throwable $error) {
            // Store only the class, not provider responses, private content or credentials.
            $this->transition($claimed, $stage === 'cancelling' ? 'cancel_uncertain' : 'create_uncertain', $error::class);
        }
        // A transport response is not sufficient: inspect the persisted connector receipt.
        return $this->observe($operationId);
    }

    /**
     * @param array<mixed> $row
     * @return array<mixed>|null
     */
    private function creationReceipt(array $row): ?array
    {
        try {
            $receipt = ($this->inspectOperation)($row);
        } catch (Throwable) {
            return null;
        }

        $job = is_array($receipt) ? ($receipt['jobId'] ?? $receipt['id'] ?? null) : null;

        return is_array($receipt) && ($receipt['operationId'] ?? null) === $row['operation_id']
            && ($receipt['dispatchGuardEnabled'] ?? false) === true
            && in_array($receipt['status'] ?? null, ['scheduled','retrying','sending','unconfirmed','completed','partially_completed','failed'], true)
            && is_string($job) && preg_match('/^[0-9a-f-]{36}$/iD', $job) === 1
            ? $receipt : null;
    }

    /**
     * @param array<mixed> $row
     * @return array<mixed>
     */
    private function refreshInvalidCreationSchedule(array $row): array
    {
        if ($row['new_job_id'] === null) {
            return $row;
        }
        $snapshot = json_decode($row['snapshot_json'], true, 64, JSON_THROW_ON_ERROR);
        $stored = json_decode($row['receipt_json'], true, 64, JSON_THROW_ON_ERROR);
        if (($snapshot['instance_id'] ?? null) !== null || in_array($snapshot['mode'] ?? null, ['draft','cancel'], true)
            || self::validSchedule($stored['scheduledAt'] ?? $snapshot['scheduled_at'] ?? null)) {
            return $row;
        }

        // The job exists. Keep the fence and recover only through a matching read-only receipt.
        $fresh = $this->creationReceipt($row);
        if ($fresh !== null && ($fresh['jobId'] ?? $fresh['id']) === $row['new_job_id']
            && self::validSchedule($fresh['scheduledAt'] ?? null)) {
            $this->saveCreationSchedule($row, self::encode($fresh), null);
        } elseif ($row['last_error'] !== self::INVALID_RECEIPT_SCHEDULE) {
            $this->saveCreationSchedule($row, $row['receipt_json'], self::INVALID_RECEIPT_SCHEDULE);
        }

        return $this->row($row['operation_id']);
    }

    /** @param array<mixed> $row */
    private function saveCreationSchedule(array $row, string $receipt, ?string $error): void
    {
        $update = $this->pdo->prepare(
            'UPDATE campaign_model_transitions SET receipt_json=?,last_error=? '
            . "WHERE operation_id=? AND stage='created' AND new_job_id=? AND receipt_json=?"
        );
        $update->execute([$receipt, $error, $row['operation_id'], $row['new_job_id'], $row['receipt_json']]);
    }

    public static function validSchedule(mixed $value): bool
    {
        if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})$/D', $value)) {
            return false;
        }

        try {
            new DateTimeImmutable($value);
            return DateTimeImmutable::getLastErrors() === false;
        } catch (DateMalformedStringException) {
            return false;
        }
    }

    public function reconcileMissingCreation(string $operationId, bool $dryRun, string $stage = 'create_uncertain'): bool
    {
        $row = $this->row($operationId);
        if ($row['stage'] !== $stage || $row['new_job_id'] !== null || $row['receipt_json'] !== null
            || $row['active_campaign_id'] === null || ($this->inspectOperation)($row) !== false) {
            return false;
        }
        if ($dryRun) {
            return true;
        }

        // For a live rejection the missing receipt is proof of absence, not the failure cause.
        $reason = $stage === 'creating' ? WhatsAppConnector::MODEL_REJECTED_BEFORE_RESERVATION : 'MODEL_OPERATION_NOT_FOUND';
        $update = $this->pdo->prepare("UPDATE campaign_model_transitions SET stage='failed', active_campaign_id=NULL,"
            . "last_error=?, updated_at=CURRENT_TIMESTAMP "
            . "WHERE operation_id=? AND stage=? AND new_job_id IS NULL AND receipt_json IS NULL AND active_campaign_id=?");
        $update->execute([$reason, $operationId, $stage, $row['active_campaign_id']]);

        return $update->rowCount() === 1;
    }

    /**
     * @param array<mixed> $row
     * @return array<mixed>
     */
    private function apply(array $row): array
    {
        LegacyDb::begin();
        try {
            if (!$this->transition($row, 'applying')) {
                LegacyDb::commit();
                return $this->row($row['operation_id']);
            }
            // Local-only callback must check snapshot/revision and attach the existing job.
            // Its writes and this receipt commit together; rollback leaves stage='created'.
            ($this->applyLocal)($this->pdo, $row);
            $snapshot = json_decode($row['snapshot_json'], true, 64, JSON_THROW_ON_ERROR);
            $this->pdo->prepare("UPDATE campaign_model_transitions SET stage='completed',active_campaign_id="
                . (($snapshot['instance_id'] ?? null) !== null ? 'active_campaign_id' : 'NULL') . ","
                . "last_effect='local_applied',last_error=NULL,updated_at=CURRENT_TIMESTAMP WHERE operation_id=? AND stage='applying'")
                ->execute([$row['operation_id']]);
            LegacyDb::commit();
        } catch (Throwable $error) {
            if ($this->pdo->inTransaction()) {
                LegacyDb::rollBack();
            }
            throw $error;
        }
        return $this->row($row['operation_id']);
    }

    /** @param array<mixed> $row */
    private function transition(array $row, string $to, ?string $error = null): bool
    {
        $q = $this->pdo->prepare('UPDATE campaign_model_transitions SET stage=?,last_error=?,updated_at=CURRENT_TIMESTAMP '
            . 'WHERE operation_id=? AND stage=? AND previous_job_index=?');
        $q->execute([$to,$error,$row['operation_id'],$row['stage'],$row['previous_job_index']]);
        return $q->rowCount() === 1;
    }

    /** @param array<mixed> $value */
    private static function encode(array $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
