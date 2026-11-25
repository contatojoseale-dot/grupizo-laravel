<?php

declare(strict_types=1);

namespace App\Domain\Mcp;

use App\Domain\Campaigns\CampaignModelWorkflow;
use App\Support\LegacyDb;
use DomainException;
use InvalidArgumentException;
use Throwable;

/** OAuth/approval adapter only; the panel and MCP use CampaignModelWorkflow. */
final class McpCampaignModelTools
{
    public function __construct(private McpTokenContext $context)
    {
    }

    /**
     * @param array<mixed> $model
     * @return array<mixed>
     */
    private function input(int $clientId, array $model): array
    {
        $this->context->requireClient($clientId, McpScopes::EDIT_CAMPAIGN_MODEL);
        $allowed = ['name','description','mode','capacity','settings','scheduled_at','draft_id','schedule_id','image_asset_id','image_sha256'];
        if (array_diff(array_keys($model), $allowed) !== []) {
            throw new InvalidArgumentException('Campo de modelo não permitido.');
        }
        if (isset($model['image_asset_id'])) {
            if (!is_int($model['image_asset_id']) || !is_string($model['image_sha256'] ?? null)) {
                throw new InvalidArgumentException('Imagem inválida.');
            }
            $asset = app(McpContentAssets::class)->resolve($this->context, $clientId, McpScopes::EDIT_CAMPAIGN_MODEL, $model['image_asset_id'], $model['image_sha256'], 'image', 'model');
            $model['image_path'] = $asset['path'];
            unset($model['image_asset_id'],$model['image_sha256']);
        }
        return $model;
    }

    /**
     * @param array<string,mixed> $model
     * @return array<mixed>
     */
    public function prepare(int $clientId, int $campaignId, array $model, string $idempotencyKey): array
    {
        $input = $this->input($clientId, $model);
        $snapshot = CampaignModelWorkflow::snapshot($campaignId, $this->context->userId(), $input);
        if ($snapshot['client_id'] !== $clientId) {
            throw new DomainException('Campanha de outro cliente.');
        }
        $revisionHash = hash('sha256', json_encode($snapshot, JSON_THROW_ON_ERROR));
        $params = compact('campaignId', 'model', 'revisionHash');
        $prepared = app(McpApprovals::class)->prepare(
            $this->context,
            $clientId,
            McpScopes::EDIT_CAMPAIGN_MODEL,
            'grupizo_campaign_model_update',
            $params,
            ['action_key' => 'campaign_model_update','resource' => 'Modelo da campanha #'.$campaignId.' · '.$snapshot['mode'].' · '.$snapshot['name']
                .' · '.$snapshot['description'].' · comunidades: '.implode(', ', array_column($snapshot['targets'], 'communityId'))
                .' · configuração atual: '.json_encode($snapshot['previous_settings'], JSON_UNESCAPED_UNICODE)
                .' · nova: '.json_encode($snapshot['settings'], JSON_UNESCAPED_UNICODE)
                .' · capacidade '.$snapshot['previous_capacity'].' → '.$snapshot['capacity'].' · imagem SHA-256 '.($snapshot['image_hash'] ?? 'sem alteração')],
            $idempotencyKey
        );
        return [...$prepared,'revision_hash' => $revisionHash,'target_count' => count($snapshot['targets'])];
    }

    /**
     * @param array<string,mixed> $model
     * @return array<mixed>
     */
    public function update(int $clientId, int $campaignId, array $model, string $revisionHash, string $approvalId): array
    {
        $this->context->requireClient($clientId, McpScopes::EDIT_CAMPAIGN_MODEL);
        $params = compact('campaignId', 'model', 'revisionHash');
        $hash = hash('sha256', json_encode($params, JSON_THROW_ON_ERROR));
        $pdo = LegacyDb::connection();
        $q = $pdo->prepare('SELECT * FROM campaign_model_transitions WHERE operation_id=?');
        $q->execute([$approvalId]);
        $row = $q->fetch();
        if (is_array($row)) {
            $s = json_decode($row['snapshot_json'], true);
            if ((int)$row['user_id'] !== $this->context->userId() || (int)$row['campaign_id'] !== $campaignId || $s['client_id'] !== $clientId
                || ($s['authorization']['grant_id'] ?? null) !== $this->context->authorizationId() || ($s['authorization']['parameters_hash'] ?? null) !== $hash) {
                throw new DomainException('Operação divergente.');
            }
            return CampaignModelWorkflow::publicStatus($approvalId, $campaignId, $this->context->userId());
        }
        $input = $this->input($clientId, $model);
        $snapshot = CampaignModelWorkflow::snapshot($campaignId, $this->context->userId(), $input);
        if ($snapshot['client_id'] !== $clientId || !hash_equals(hash('sha256', json_encode($snapshot, JSON_THROW_ON_ERROR)), $revisionHash)) {
            throw new DomainException('Modelo alterado após a prévia.');
        }
        LegacyDb::begin();
        try {
            app(McpApprovals::class)->consume($this->context, $approvalId, $clientId, McpScopes::EDIT_CAMPAIGN_MODEL, 'grupizo_campaign_model_update', $params);
            $result = CampaignModelWorkflow::submit(
                $campaignId,
                $this->context->userId(),
                $input,
                $approvalId,
                $snapshot,
                ['grant_id' => $this->context->authorizationId(),'parameters_hash' => $hash]
            );
            LegacyDb::commit();
            return $result;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                LegacyDb::rollBack();
            }
            // A concurrent request can consume the same approval while we wait.
            // Only observe its exact persisted intent; never start another operation.
            $q = $pdo->prepare('SELECT * FROM campaign_model_transitions WHERE operation_id=?');
            $q->execute([$approvalId]);
            $existing = $q->fetch();
            if (is_array($existing)) {
                $saved = json_decode($existing['snapshot_json'], true);
                if ((int)$existing['user_id'] === $this->context->userId() && (int)$existing['campaign_id'] === $campaignId
                    && ($saved['client_id'] ?? null) === $clientId && ($saved['authorization']['grant_id'] ?? null) === $this->context->authorizationId()
                    && ($saved['authorization']['parameters_hash'] ?? null) === $hash) {
                    $this->context->requireClient($clientId, McpScopes::EDIT_CAMPAIGN_MODEL);
                    return CampaignModelWorkflow::publicStatus($approvalId, $campaignId, $this->context->userId());
                }
            }
            throw $e;
        }
    }

    /**
     * Pure local status; worker owns provider reconciliation.
     * @return array<mixed>
     */
    public function status(int $clientId, int $campaignId, string $operationId): array
    {
        $this->context->requireClient($clientId, McpScopes::EDIT_CAMPAIGN_MODEL);
        $q = LegacyDb::connection()->prepare('SELECT snapshot_json FROM campaign_model_transitions WHERE operation_id=?');
        $q->execute([$operationId]);
        $s = json_decode((string)$q->fetchColumn(), true);
        if (!is_array($s) || $s['client_id'] !== $clientId || ($s['authorization']['grant_id'] ?? null) !== $this->context->authorizationId()) {
            throw new DomainException('Operação não autorizada.');
        }
        return CampaignModelWorkflow::publicStatus($operationId, $campaignId, $this->context->userId());
    }
}
