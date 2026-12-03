<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Campaigns\CampaignModelWorkflow;
use App\Domain\Security\AuditLogger;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

final class ReconcileUncertainModelTransitionCommand extends Command
{
    protected $signature = 'grupizo:reconcile-uncertain-model-transition {operation_id} {--dry-run}';

    protected $description = 'Reconcile a model transition only when the connector confirms it has no receipt.';

    public function handle(CampaignModelWorkflow $workflow, AuditLogger $audit): int
    {
        $operationId = (string) $this->argument('operation_id');
        if (preg_match('/^[a-f0-9]{48}$/D', $operationId) !== 1) {
            $this->error('Invalid operation ID.');

            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');
        try {
            $changed = DB::transaction(static function () use ($workflow, $audit, $operationId, $dryRun): bool {
                $protocol = $workflow->protocol();
                if (!$protocol->reconcileMissingCreation($operationId, $dryRun)) {
                    return false;
                }
                if (!$dryRun) {
                    $audit->recordStrict('campaign.model_transition.reconciled', null, [
                        'resource_type' => 'campaign',
                        'resource_id' => (int) $protocol->row($operationId)['campaign_id'],
                        'operation_id' => $operationId,
                    ]);
                }

                return true;
            });
        } catch (Throwable) {
            $this->error('Reconciliation could not be confirmed.');

            return self::FAILURE;
        }

        if (!$changed) {
            $this->error('The transition has no confirmed evidence of an absent connector operation.');

            return self::FAILURE;
        }
        $this->info($dryRun ? 'Dry run: transition can be reconciled.' : 'Transition reconciled as failed.');

        return self::SUCCESS;
    }
}
