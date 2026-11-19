<?php

declare(strict_types=1);

namespace App\Domain\Mcp;

use App\Domain\Campaigns\CampaignRepository;
use App\Domain\Campaigns\CampaignWhatsAppAccountRepository;
use DomainException;
use InvalidArgumentException;

/** Removes only a campaign association; it never disconnects the WhatsApp account. */
final class McpCampaignNumberRemovalTools
{
    public function __construct(private McpTokenContext $context)
    {
    }

    /** @return array<string,mixed> */
    public function prepare(int $clientId, int $campaignId, int $whatsappAccountId, string $idempotencyKey): array
    {
        $this->context->requireClient($clientId, McpScopes::REMOVE_CAMPAIGN_NUMBER);
        $snapshot = $this->snapshot($clientId, $campaignId, $whatsappAccountId);
        $params = self::parameters($campaignId, $whatsappAccountId, $snapshot);
        return [...app(McpApprovals::class)->prepare(
            $this->context,
            $clientId,
            McpScopes::REMOVE_CAMPAIGN_NUMBER,
            'grupizo_campaign_numbers_remove',
            $params,
            ['action_key' => 'campaign_number_remove',
                'resource' => 'Campanha #' . $campaignId . ' · número #' . $whatsappAccountId,
                'current_state' => count($snapshot) . ' números ativos; o número permanece conectado ao WhatsApp',
                'new_state' => (count($snapshot) - 1) . ' números ativos; vínculo com esta campanha removido'],
            $idempotencyKey
        ), 'expected_accounts' => $snapshot];
    }

    /**
     * @param list<array<string,int>> $expectedAccounts
     * @return array<mixed>
     */
    public function remove(
        int $clientId,
        int $campaignId,
        int $whatsappAccountId,
        array $expectedAccounts,
        string $approvalId
    ): array {
        $this->context->requireClient($clientId, McpScopes::REMOVE_CAMPAIGN_NUMBER);
        $expected = self::normalize($expectedAccounts);
        $params = self::parameters($campaignId, $whatsappAccountId, $expected);
        return app(McpIdempotency::class)->execute(
            $this->context,
            $clientId,
            McpScopes::REMOVE_CAMPAIGN_NUMBER,
            'grupizo_campaign_numbers_remove',
            $approvalId,
            $params,
            function () use ($clientId, $campaignId, $whatsappAccountId, $expected, $approvalId, $params): array {
                app(McpApprovals::class)->consume(
                    $this->context,
                    $approvalId,
                    $clientId,
                    McpScopes::REMOVE_CAMPAIGN_NUMBER,
                    'grupizo_campaign_numbers_remove',
                    $params
                );
                $result = app(CampaignWhatsAppAccountRepository::class)->removeFromCampaign(
                    $campaignId,
                    $whatsappAccountId,
                    $this->context->userId(),
                    static function (
                        array $removed,
                        int $replacement,
                        bool $wasPrimary,
                        array $before
                    ) use ($expected): void {
                        if (self::normalize($before) !== $expected) {
                            throw new DomainException('Os números da campanha mudaram após a aprovação. Consulte novamente.');
                        }
                    }
                );
                return ['client_id' => $clientId, 'campaign_id' => $campaignId,
                    'removed_account_id' => $result['removed_account_id'],
                    'replacement_account_id' => $result['replacement_account_id'],
                    'whatsapp_memberships_unchanged' => true];
            },
            'mcp_campaign_whatsapp_account_removed',
            ['resource_type' => 'campaign', 'mcp_approval_hash' => hash('sha256', $approvalId),
                'removed_account_id' => $whatsappAccountId]
        );
    }

    /** @return list<array<string,int>> */
    private function snapshot(int $clientId, int $campaignId, int $whatsappAccountId): array
    {
        $campaign = app(CampaignRepository::class)->forUser($campaignId, $this->context->userId());
        if (!is_array($campaign) || (int) $campaign['client_id'] !== $clientId) {
            throw new DomainException('Campanha não autorizada.');
        }
        $accounts = self::normalize(app(CampaignWhatsAppAccountRepository::class)->allForCampaign(
            $campaignId,
            $this->context->userId()
        ));
        if (count($accounts) < 2 || !in_array(
            $whatsappAccountId,
            array_column($accounts, 'whatsapp_account_id'),
            true
        )) {
            throw new DomainException('A campanha precisa manter outro número ativo.');
        }
        return $accounts;
    }

    /**
     * @param array<mixed> $accounts
     * @return array<mixed>
     */
    private static function normalize(array $accounts): array
    {
        if (count($accounts) > 100) {
            throw new InvalidArgumentException('Quantidade de números inválida.');
        }
        $result = [];
        foreach ($accounts as $account) {
            if (!is_array($account) || !isset($account['whatsapp_account_id'], $account['is_primary'],
                $account['execution_weight'])) {
                throw new InvalidArgumentException('Estado de números inválido.');
            }
            if (isset($account['provisioning_status']) && $account['provisioning_status'] !== 'active') {
                continue;
            }
            $id = (int) $account['whatsapp_account_id'];
            if ($id < 1 || isset($result[$id])) {
                throw new InvalidArgumentException('Números duplicados ou inválidos.');
            }
            $result[$id] = ['whatsapp_account_id' => $id, 'is_primary' => (int) $account['is_primary'],
                'execution_weight' => (int) $account['execution_weight']];
        }
        ksort($result);
        return array_values($result);
    }

    /**
     * @param list<array<string,int>> $snapshot
     * @return array<mixed>
     */
    private static function parameters(int $campaignId, int $whatsappAccountId, array $snapshot): array
    {
        return ['campaign_id' => $campaignId, 'whatsapp_account_id' => $whatsappAccountId,
            'expected_accounts' => $snapshot];
    }
}
