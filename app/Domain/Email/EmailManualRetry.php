<?php

declare(strict_types=1);

namespace App\Domain\Email;

use App\Domain\Accounts\InstallationAdministration;
use App\Domain\Security\AuditLogger;
use Illuminate\Support\Facades\DB;
use LogicException;

final class EmailManualRetry
{
    public function __construct(
        private readonly InstallationAdministration $administration,
        private readonly AuditLogger $audit,
    ) {
    }

    public function requeue(int $actor, int $id, string $operationKey): void
    {
        if (!$this->administration->isAdministrator($actor)) {
            throw new LogicException('installation_administrator_required');
        }
        if (preg_match('/^[a-f0-9]{32,64}$/D', $operationKey) !== 1) {
            throw new LogicException('invalid_idempotency_key');
        }

        $db = DB::connection();
        $db->transaction(function () use ($db, $actor, $id, $operationKey): void {
            if ($db->table('installation_configuration_writes')->insertOrIgnore([
                'user_id' => $actor, 'operation_key' => $operationKey,
            ]) !== 1) {
                throw new LogicException('duplicate_email_retry');
            }

            $now = now();
            $changed = $db->table('email_logs')->where('id', $id)
                ->where('status', 'failed')->where('error_code', 'not_delivered')->where('sensitive', false)
                ->whereNull('lock_token')->whereNull('locked_at')->whereNull('sent_at')->whereNull('delivered_at')
                ->whereNotNull('payload_encrypted')->where('payload_encrypted', '<>', '')
                ->update([
                    'status' => 'queued', 'attempts' => 0, 'error_code' => null, 'error_message' => null,
                    'available_at' => $now, 'queued_at' => $now, 'updated_at' => $now,
                ]);
            if ($changed !== 1) {
                throw new LogicException('email_retry_not_allowed');
            }

            $this->audit->recordStrict('installation.email_delivery.requeued', $actor, [
                'resource_type' => 'email_log', 'resource_id' => $id,
            ]);
        });
    }
}
