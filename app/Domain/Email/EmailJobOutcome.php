<?php

declare(strict_types=1);

namespace App\Domain\Email;

use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;

final class EmailJobOutcome
{
    private const RETRY_DELAYS = [60, 300, 900, 1800, 3600];

    public function __construct(private readonly DatabaseManager $database)
    {
    }

    public function markSent(int $id, string $lockToken): bool
    {
        $db = $this->database->connection();
        $timestamp = now();

        return $this->heldJob($db, $id, $lockToken)->update([
            'status' => 'sent',
            'sent_at' => $timestamp,
            'lock_token' => null,
            'locked_at' => null,
            'error_code' => null,
            'error_message' => null,
            'payload_encrypted' => $db->raw('CASE WHEN sensitive THEN NULL ELSE payload_encrypted END'),
            'updated_at' => $timestamp,
        ]) === 1;
    }

    // Call only when non-delivery is known. An ambiguous SMTP outcome must not enter the retry path.
    public function markConfirmedFailure(int $id, string $lockToken, bool $retryable): bool
    {
        $db = $this->database->connection();

        return $db->transaction(function () use ($db, $id, $lockToken, $retryable): bool {
            $query = $this->heldJob($db, $id, $lockToken);
            $job = (clone $query)->lockForUpdate()->first(['attempts', 'max_attempts', 'sensitive']);
            if ($job === null) {
                return false;
            }

            $attempts = (int) $job->attempts;
            $retry = $retryable && $attempts < (int) $job->max_attempts;
            $timestamp = now();
            $delay = self::RETRY_DELAYS[min(max($attempts - 1, 0), count(self::RETRY_DELAYS) - 1)];
            $changes = [
                'status' => $retry ? 'queued' : 'failed',
                'available_at' => $retry ? $timestamp->copy()->addSeconds($delay) : $timestamp,
                'error_code' => 'not_delivered',
                'error_message' => null,
                'lock_token' => null,
                'locked_at' => null,
                'updated_at' => $timestamp,
            ];
            if (!$retry && (bool) $job->sensitive) {
                $changes['payload_encrypted'] = null;
            }

            return $query->update($changes) === 1;
        });
    }

    private function heldJob(Connection $db, int $id, string $lockToken): Builder
    {
        return $db->table('email_logs')->where('id', $id)->where('status', 'processing')
            ->where('lock_token', $lockToken)->where('lock_token', '<>', '');
    }
}
