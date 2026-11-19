<?php

declare(strict_types=1);

namespace App\Domain\Mcp;

use App\Domain\Campaigns\CampaignDeletionBarrier;
use App\Domain\Campaigns\CampaignLogicalDeletion;
use App\Domain\Campaigns\CampaignOperationalState;
use App\Domain\Security\AuditLogger;
use App\Support\LegacyDb;
use DomainException;

/** Soft deletion only. No connector call and no implicit deletion of WhatsApp resources. */
final class McpCampaignDeletionTools
{
    public function __construct(private McpTokenContext $context)
    {
    }

    /** @return array<string,mixed> */
    public function prepare(int $clientId, int $campaignId, string $idempotencyKey): array
    {
        $this->context->requireClient($clientId, McpScopes::DELETE_CAMPAIGNS);
        $campaign = app(CampaignOperationalState::class)->historicalForUser(LegacyDb::connection(), $campaignId, $this->context->userId());
        if (!is_array($campaign) || (int)$campaign['client_id'] !== $clientId || $campaign['deleted_at'] !== null) {
            throw new DomainException('Campanha operacional não encontrada.');
        }
        $dependencies = app(CampaignDeletionBarrier::class)->scan(LegacyDb::connection(), $campaignId);
        if ($dependencies !== []) {
            throw new DomainException('A campanha possui operações pendentes ou sem reconciliação.');
        }
        $revision = app(CampaignLogicalDeletion::class)->revision($campaign);
        $params = ['campaignId' => $campaignId,'revision' => $revision,'policy' => 'soft_delete_no_restore'];
        return app(McpApprovals::class)->prepare(
            $this->context,
            $clientId,
            McpScopes::DELETE_CAMPAIGNS,
            'grupizo_campaign_delete',
            $params,
            ['action_key' => 'campaign_delete','resource' => (string)$campaign['name'],
                'message' => 'A campanha ficará indisponível operacionalmente. Histórico, relatórios e auditoria serão preservados. Nenhum recurso será apagado do WhatsApp.',
                'history_preserved' => true,'whatsapp_resources_deleted' => false,'restore_available' => false],
            $idempotencyKey
        );
    }

    /** @return array<string,mixed> */
    public function execute(int $clientId, int $campaignId, string $revision, string $approvalId): array
    {
        $this->context->requireClient($clientId, McpScopes::DELETE_CAMPAIGNS);
        $params = ['campaignId' => $campaignId,'revision' => $revision,'policy' => 'soft_delete_no_restore'];
        $result = app(CampaignLogicalDeletion::class)->apply(
            LegacyDb::connection(),
            $campaignId,
            $this->context->userId(),
            $approvalId,
            $revision,
            function (array $campaign, bool $alreadyDeleted) use ($clientId, $approvalId, $params): void {
                $this->context->requireClient($clientId, McpScopes::DELETE_CAMPAIGNS);
                if ((int)$campaign['client_id'] !== $clientId) {
                    throw new DomainException('Campanha não autorizada.');
                }
                if (!$alreadyDeleted) {
                    app(McpApprovals::class)->consume(
                        $this->context,
                        $approvalId,
                        $clientId,
                        McpScopes::DELETE_CAMPAIGNS,
                        'grupizo_campaign_delete',
                        $params
                    );
                }
            },
            function (array $campaign, string $operationId) use ($clientId): void {
                app(AuditLogger::class)->recordStrict('mcp_campaign_logically_deleted', $this->context->userId(), [
                    'client_id' => $clientId,'resource_type' => 'campaign','resource_id' => (int)$campaign['id'],
                    'mcp_tool' => 'grupizo_campaign_delete','mcp_grant_id' => $this->context->authorizationId(),
                    'mcp_approval_hash' => hash('sha256', $operationId),'history_preserved' => true,
                    'whatsapp_resources_deleted' => false]);
            }
        );
        return [...$result,'history_preserved' => true,'whatsapp_resources_deleted' => false,'restore_available' => false];
    }
}
