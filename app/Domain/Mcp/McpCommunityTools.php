<?php

declare(strict_types=1);

namespace App\Domain\Mcp;

use App\Domain\Campaigns\CampaignRepository;
use App\Domain\Security\AuditLogger;
use DomainException;
use InvalidArgumentException;

/** Desvincula somente uma comunidade secundária da campanha; não altera o WhatsApp. */
final class McpCommunityTools
{
    public function __construct(private McpTokenContext $context)
    {
    }

    /** @return array<string,mixed> */
    public function unlinkPrepare(int $clientId, int $campaignId, int $communityInstanceId, string $idempotencyKey): array
    {
        $this->context->requireClient($clientId, McpScopes::UNLINK_COMMUNITIES);
        $state = $this->state($clientId, $campaignId, $communityInstanceId);
        return [...app(McpApprovals::class)->prepare(
            $this->context,
            $clientId,
            McpScopes::UNLINK_COMMUNITIES,
            'grupizo_campaign_community_unlink',
            self::parameters($campaignId, $communityInstanceId, $state),
            ['action_key' => 'community_unlink', 'resource' => (string) $state['community_name'] . ' · #' . $communityInstanceId
                . ' · campanha #' . $campaignId . ' (permanece no WhatsApp)'],
            $idempotencyKey
        ),
            'expected_state' => $state];
    }

    /**
     * @param array<string,mixed> $expectedState
     * @return array<mixed>
     */
    public function unlink(int $clientId, int $campaignId, int $communityInstanceId, array $expectedState, string $approvalId): array
    {
        $this->context->requireClient($clientId, McpScopes::UNLINK_COMMUNITIES);
        $state = self::validateState($expectedState);
        if ($state['community_jid'] === $state['primary_jid']) {
            throw new DomainException('A troca da comunidade principal não está disponível por esta ferramenta.');
        }
        $removed = app(CampaignRepository::class)->removeCommunityFromCampaign(
            $communityInstanceId,
            $campaignId,
            $this->context->userId(),
            null,
            $state,
            function () use ($clientId, $campaignId, $communityInstanceId, $state, $approvalId): void {
                app(McpApprovals::class)->consume(
                    $this->context,
                    $approvalId,
                    $clientId,
                    McpScopes::UNLINK_COMMUNITIES,
                    'grupizo_campaign_community_unlink',
                    self::parameters($campaignId, $communityInstanceId, $state)
                );
                app(AuditLogger::class)->recordStrict('mcp_campaign_community_unlinked', $this->context->userId(), [
                    'client_id' => $clientId, 'campaign_id' => $campaignId,
                    'resource_type' => 'community', 'resource_id' => $communityInstanceId,
                    'mcp_tool' => 'grupizo_campaign_community_unlink',
                    'mcp_grant_id' => $this->context->authorizationId(),
                    'mcp_app_hash' => hash('sha256', $this->context->oauthClientId()),
                    'mcp_approval_hash' => hash('sha256', $approvalId),
                ]);
            }
        );
        if (!$removed) {
            throw new DomainException('Não foi possível desvincular a comunidade: ela pode ter operações pendentes.');
        }
        return ['client_id' => $clientId, 'campaign_id' => $campaignId, 'community_instance_id' => $communityInstanceId,
            'status' => 'unlinked', 'whatsapp_community_deleted' => false];
    }

    /** @return array{community_jid:string,community_name:string,status:string,primary_jid:string} */
    private function state(int $clientId, int $campaignId, int $communityInstanceId): array
    {
        if ($campaignId < 1 || $communityInstanceId < 1) {
            throw new InvalidArgumentException('Identificador inválido.');
        }
        $campaign = app(CampaignRepository::class)->forUser($campaignId, $this->context->userId());
        if (!is_array($campaign) || (int) $campaign['client_id'] !== $clientId) {
            throw new DomainException('Campanha não autorizada.');
        }
        $instance = app(CampaignRepository::class)->communityInstanceForUser($communityInstanceId, $campaignId, $this->context->userId());
        if (!is_array($instance) || !in_array((string) $instance['status'], ['active', 'full'], true)
            || (string) ($instance['community_jid'] ?? '') === '') {
            throw new DomainException('Comunidade não disponível para desvinculação.');
        }
        $state = ['community_jid' => (string) $instance['community_jid'],
            'community_name' => (string) $instance['community_name'], 'status' => (string) $instance['status'],
            'primary_jid' => (string) ($campaign['community_jid'] ?? '')];
        if ($state['community_jid'] === $state['primary_jid']) {
            throw new DomainException('A troca da comunidade principal não está disponível por esta ferramenta.');
        }
        return $state;
    }

    /**
     * @param array<string,mixed> $input
     * @return array<mixed>
     */
    private static function validateState(array $input): array
    {
        foreach (['community_jid', 'community_name', 'status', 'primary_jid'] as $field) {
            if (!isset($input[$field]) || !is_string($input[$field]) || strlen($input[$field]) > 255) {
                throw new InvalidArgumentException('Estado esperado da comunidade inválido.');
            }
        }
        return ['community_jid' => $input['community_jid'], 'community_name' => $input['community_name'],
            'status' => $input['status'], 'primary_jid' => $input['primary_jid']];
    }

    /**
     * @param array<string,mixed> $state
     * @return array<mixed>
     */
    private static function parameters(int $campaignId, int $communityInstanceId, array $state): array
    {
        return ['campaign_id' => $campaignId, 'community_instance_id' => $communityInstanceId, 'expected_state' => $state];
    }
}
