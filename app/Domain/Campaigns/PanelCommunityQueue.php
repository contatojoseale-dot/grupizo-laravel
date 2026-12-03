<?php

declare(strict_types=1);

namespace App\Domain\Campaigns;

use App\Domain\Mcp\McpCampaignNumberAdditionTools;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Polls durable panel operations. Redis messages never authorize a dispatch. */
final class PanelCommunityQueue
{
    public const NAME = 'panel-community';
    private const BATCH_SIZE = 4;

    /** @var array<string, string> */
    private array $cursors = [];

    public function __construct(
        private readonly CampaignModelWorkflow $models,
        private readonly CampaignCommunityConfigurationWorkflow $configurations,
        private readonly CampaignGroupProvisionWorkflow $groups,
    ) {
    }

    /** @param callable(): bool $running */
    public function tick(callable $running): bool
    {
        $healthy = true;
        foreach (['model', 'configuration', 'group', 'number'] as $type) {
            if (!$running()) {
                break;
            }
            try {
                if (!$this->processBatch($type, $running)) {
                    $healthy = false;
                }
            } catch (Throwable $error) {
                $this->reportFailure($type, $error);
                $healthy = false;
            }
        }

        return $healthy;
    }

    /**
     * @param 'model'|'configuration'|'group'|'number' $type
     * @param callable(): bool $running
     */
    private function processBatch(string $type, callable $running): bool
    {
        $idColumn = match ($type) {
            'group' => 'operation_key',
            'number' => 'approval_id',
            default => 'operation_id',
        };
        $scope = $this->eligible($type);
        $batch = (clone $scope)->where($idColumn, '>', $this->cursors[$type] ?? '')
            ->orderBy($idColumn)->limit(self::BATCH_SIZE)->pluck($idColumn);
        $healthy = true;
        foreach ($batch as $id) {
            if (!$running()) {
                return $healthy;
            }
            $this->cursors[$type] = (string) $id;
            try {
                if (!(clone $scope)->where($idColumn, $id)->exists()) {
                    continue;
                }

                match ($type) {
                    'model' => $this->models->processOne((string) $id),
                    'configuration' => $this->configurations->processOne((string) $id),
                    'group' => $this->groups->processOne((string) $id),
                    'number' => McpCampaignNumberAdditionTools::processOne((string) $id),
                };
            } catch (Throwable $error) {
                $this->reportFailure($type, $error);
                $healthy = false;
            }
        }
        if ($batch->count() < self::BATCH_SIZE) {
            unset($this->cursors[$type]);
        }

        return $healthy;
    }

    /** @param 'model'|'configuration'|'group'|'number' $type */
    private function eligible(string $type): Builder
    {
        return match ($type) {
            'model' => DB::table('campaign_model_transitions')
                ->where(static fn (Builder $query): Builder => $query->where('stage', '<>', 'completed')->orWhereNotNull('new_job_id'))
                ->whereRaw(DB::getDriverName() === 'pgsql'
                    ? "CASE WHEN snapshot_json IS JSON OBJECT THEN snapshot_json::jsonb -> 'authorization' = 'null'::jsonb ELSE FALSE END"
                    : "CASE WHEN json_valid(snapshot_json) THEN json_type(snapshot_json, '$.authorization') = 'null' ELSE 0 END")
                ->whereNotExists(DB::table('mcp_operation_approvals')->whereColumn('id', 'campaign_model_transitions.operation_id')->selectRaw('1')),
            'configuration' => DB::table('campaign_community_configurations')
                ->whereNotIn('status', ['completed', 'rejected'])
                ->whereNull('authorization_id')
                ->whereNotExists(DB::table('mcp_operation_approvals')->whereColumn('id', 'campaign_community_configurations.operation_id')->selectRaw('1')),
            'group' => DB::table('campaign_group_provision_operations')
                ->where('status', '<>', 'completed')
                ->whereNotExists(DB::table('mcp_group_provision_requests')
                    ->whereColumn('operation_key', 'campaign_group_provision_operations.operation_key')->selectRaw('1')),
            'number' => DB::table('mcp_campaign_number_additions')
                ->where('origin', 'panel')
                ->whereNull('authorization_id')
                ->whereIn('status', ['queued', 'reserved', 'running', 'uncertain']),
        };
    }

    private function reportFailure(string $type, Throwable $error): void
    {
        Log::warning('Panel community worker could not process an operation.', [
            'workflow' => $type,
            'exception' => $error::class,
        ]);
    }
}
