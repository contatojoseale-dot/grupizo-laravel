<?php

declare(strict_types=1);

namespace App\Domain\Mcp;

use App\Domain\Campaigns\CampaignCommunityConfigurationWorkflow;
use App\Domain\Campaigns\CampaignRepository;
use App\Domain\Campaigns\WelcomeConfigurationGate;
use App\Support\LegacyDb;
use Closure;
use DomainException;

/** OAuth adapter only; panel and MCP use the same domain transition. */
final class McpCommunityConfigurationTools
{
    public function __construct(private McpTokenContext $context, private ?Closure $read = null)
    {
    }

    /**
     * Prepare acceptance of a verified unchanged baseline; never repeats the old operation.
     * @return array<mixed>
     */
    public function recoveryPrepare(int $clientId, int $campaignId, string $operationId, string $idempotencyKey): array
    {
        $this->owned($clientId, $campaignId);
        $recovery = app(WelcomeConfigurationGate::class)->canonical(app(CampaignCommunityConfigurationWorkflow::class)->recoverySnapshot($operationId, $this->context->userId(), $this->read));
        if ($recovery['campaign_id'] !== $campaignId) {
            throw new DomainException('Campanha divergente.');
        }
        return [...app(McpApprovals::class)->prepare(
            $this->context,
            $clientId,
            McpScopes::CONFIGURE_COMMUNITIES,
            'grupizo_campaign_community_configuration_recover',
            ['campaign_id' => $campaignId,'recovery' => $recovery],
            ['action_key' => 'campaign_community_configuration_recover','resource' => 'Campanha #'.$campaignId,
                'message' => (($recovery['fence_missing_receipt'] ?? false) ? 'Antes de liberar a reserva, o worker deverá persistir uma barreira contra execução tardia da identidade original. ' : '')
                    .'Encerrar a alteração de teste e preservar o estado observado no WhatsApp. Não altera permissões nem capacidade. O resultado antigo permanece incerto na auditoria. Após liberar a reserva, outras operações previamente aprovadas poderão prosseguir.'],
            $idempotencyKey
        ),
            'recovery' => $recovery];
    }

    /**
     * @param array<string,mixed> $recovery
     * @return array<mixed>
     */
    public function recover(int $clientId, int $campaignId, array $recovery, string $approvalId): array
    {
        $this->owned($clientId, $campaignId);
        if (($recovery['campaign_id'] ?? null) !== $campaignId) {
            throw new DomainException('Campanha divergente.');
        }
        $recovery = app(WelcomeConfigurationGate::class)->canonical($recovery);
        $params = ['campaign_id' => $campaignId,'recovery' => $recovery];
        $approval = LegacyDb::connection()->prepare('SELECT authorization_id,user_id,client_id,scope,tool_name,params_sha256,status FROM mcp_operation_approvals WHERE id=?');
        $approval->execute([$approvalId]);
        $record = $approval->fetch();
        $row = app(CampaignCommunityConfigurationWorkflow::class)->row((string)($recovery['operation_id'] ?? ''));
        if (is_array($row) && $row['status'] === 'rejected' && is_array($record) && $record['status'] === 'consumed'
            && (int)$record['authorization_id'] === $this->context->authorizationId()
            && (int)$record['user_id'] === $this->context->userId() && (int)$record['client_id'] === $clientId
            && $record['scope'] === McpScopes::CONFIGURE_COMMUNITIES
            && $record['tool_name'] === 'grupizo_campaign_community_configuration_recover'
            && hash_equals($record['params_sha256'], hash('sha256', json_encode($params, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)))) {
            return ['operation_id' => $recovery['operation_id'],'status' => 'recovery_closed','original_external_result' => 'uncertain','external_actions' => 0];
        }
        if (($recovery['fence_missing_receipt'] ?? false) === true && (!is_array($record) || $record['status'] !== 'approved'
            || (int)$record['authorization_id'] !== $this->context->authorizationId() || (int)$record['user_id'] !== $this->context->userId()
            || (int)$record['client_id'] !== $clientId || $record['scope'] !== McpScopes::CONFIGURE_COMMUNITIES
            || $record['tool_name'] !== 'grupizo_campaign_community_configuration_recover'
            || !hash_equals($record['params_sha256'], hash('sha256', json_encode($params, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE))))) {
            throw new DomainException('A barreira exige aprovação autenticada dos parâmetros exatos.');
        }
        return app(CampaignCommunityConfigurationWorkflow::class)->closeRecovery(
            $this->context->userId(),
            $recovery,
            fn () => app(McpApprovals::class)->consume(
                $this->context,
                $approvalId,
                $clientId,
                McpScopes::CONFIGURE_COMMUNITIES,
                'grupizo_campaign_community_configuration_recover',
                $params
            ),
            $this->read
        );
    }

    /**
     * @param array<string,mixed> $settings
     * @return array<mixed>
     */
    public function prepare(int $clientId, int $campaignId, int $capacity, array $settings, string $idempotencyKey): array
    {
        $this->owned($clientId, $campaignId);
        $prepared = app(CampaignCommunityConfigurationWorkflow::class)->prepare($campaignId, $this->context->userId(), $capacity, $settings, $this->read);
        $prepared = app(WelcomeConfigurationGate::class)->canonical($prepared);
        $snapshot = $prepared['snapshot'];
        $approval = app(McpApprovals::class)->prepare(
            $this->context,
            $clientId,
            McpScopes::CONFIGURE_COMMUNITIES,
            'grupizo_campaign_community_configuration_update',
            $prepared,
            ['action_key' => 'campaign_community_configuration_update','resource' => 'Campanha #'.$campaignId,
                'current_state' => json_encode(['capacity' => $snapshot['capacity'],'settings' => $snapshot['settings']], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'new_state' => json_encode(['capacity' => $capacity,'settings' => $settings], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'destinations' => array_column($snapshot['targets'], 'entity_jid'),
                'permission_targets' => array_map(static fn (array $t): array => ['resource' => $t['entity_jid'],'before' => $t['expected'],'after' => $t['desired']], $prepared['targets']),
                'message' => ($snapshot['active_operation_id'] !== null ? 'Há uma transição pendente. Esta aprovação poderá substituí-la somente se todos os efeitos iniciados estiverem reconciliados; efeitos confirmados não serão revertidos. ' : '')
                    .'Aplicar permissões às comunidades listadas. Capacidade regula a campanha; chat geral afeta somente comunidades futuras. Falhas parciais ficam pendentes de reconciliação.'],
            $idempotencyKey
        );
        return [...$approval,'prepared_configuration' => $prepared];
    }

    /**
     * @param array<string,mixed> $preparedConfiguration
     * @return array<mixed>
     */
    public function update(int $clientId, int $campaignId, array $preparedConfiguration, string $approvalId): array
    {
        $this->owned($clientId, $campaignId);
        $preparedConfiguration = app(WelcomeConfigurationGate::class)->canonical($preparedConfiguration);
        if ((int)($preparedConfiguration['snapshot']['campaign_id'] ?? 0) !== $campaignId
            || (int)($preparedConfiguration['snapshot']['client_id'] ?? 0) !== $clientId) {
            throw new DomainException('Campanha divergente.');
        }
        return app(CampaignCommunityConfigurationWorkflow::class)->submit(
            $this->context->userId(),
            $preparedConfiguration,
            $approvalId,
            $this->context->authorizationId(),
            fn () => app(McpApprovals::class)->consume($this->context, $approvalId, $clientId, McpScopes::CONFIGURE_COMMUNITIES, 'grupizo_campaign_community_configuration_update', $preparedConfiguration)
        );
    }

    /** @return array<string,mixed> */
    public function status(int $clientId, string $operationId): array
    {
        $this->context->requireClient($clientId, McpScopes::CONFIGURE_COMMUNITIES);
        $row = app(CampaignCommunityConfigurationWorkflow::class)->row($operationId);
        if (!is_array($row) || (int)$row['user_id'] !== $this->context->userId() || (int)$row['client_id'] !== $clientId
            || (int)$row['authorization_id'] !== $this->context->authorizationId()) {
            throw new DomainException('Operação não autorizada.');
        }
        // DB-only. The worker observes external receipts even after flags/revocation.
        return app(CampaignCommunityConfigurationWorkflow::class)->result($operationId);
    }
    private function owned(int $client, int $campaign): void
    {
        $this->context->requireClient($client, McpScopes::CONFIGURE_COMMUNITIES);
        $row = app(CampaignRepository::class)->forUser($campaign, $this->context->userId());
        if (!is_array($row) || (int)$row['client_id'] !== $client) {
            throw new DomainException('Campanha não autorizada.');
        }
    }
}
