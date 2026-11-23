<?php

declare(strict_types=1);

namespace App\Domain\Email;

use Illuminate\Database\DatabaseManager;

final class EmailJobClaim
{
    public function __construct(private readonly DatabaseManager $database)
    {
    }

    /** @return array{id: int, attempts: int, lock_token: string}|null */
    public function claimNext(): ?array
    {
        $db = $this->database->connection();

        return $db->transaction(function () use ($db): ?array {
            $now = now();
            // An interrupted delivery may already have reached SMTP. Never claim processing rows here.
            $query = $db->table('email_logs')
                ->where('status', 'queued')
                ->where('available_at', '<=', $now)
                ->whereColumn('attempts', '<', 'max_attempts')
                ->whereNotNull('payload_encrypted')->where('payload_encrypted', '<>', '')
                ->orderBy('available_at')->orderBy('id');
            $job = ($db->getDriverName() === 'pgsql' ? $query->lock('for update skip locked') : $query->lockForUpdate())
                ->first(['id', 'attempts']);
            if ($job === null) {
                return null;
            }

            $id = (int) $job->id;
            $attempts = (int) $job->attempts + 1;
            $token = bin2hex(random_bytes(24));
            $claimed = $db->table('email_logs')->where('id', $id)
                ->where('status', 'queued')->where('attempts', $attempts - 1)
                ->update([
                    'status' => 'processing',
                    'attempts' => $attempts,
                    'processing_at' => $now,
                    'locked_at' => $now,
                    'lock_token' => $token,
                    'updated_at' => $now,
                ]);

            return $claimed === 1 ? ['id' => $id, 'attempts' => $attempts, 'lock_token' => $token] : null;
        });
    }
}
