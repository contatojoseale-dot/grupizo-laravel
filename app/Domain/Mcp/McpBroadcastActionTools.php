<?php

declare(strict_types=1);

namespace App\Domain\Mcp;

use App\Domain\Campaigns\CampaignBroadcastActions;
use App\Domain\Campaigns\CampaignRepository;
use App\Support\LegacyDb;
use DomainException;
use PDO;
use PDOException;
use Throwable;

/**
 * Sent broadcasts and polls through MCP: list them with what can still be done, delete one for everyone on
 * WhatsApp, or resend it to the Communities whose delivery failed. Both writes need approval in the panel and
 * reuse the same service as the panel buttons.
 */
final class McpBroadcastActionTools
{
    public function __construct(private McpTokenContext $context)
    {
    }

    /** @return array<string,mixed> */
    public function list(int $clientId, int $campaignId, int $page = 1): array
    {
        $this->campaign($clientId, $campaignId, McpScopes::READ_CAMPAIGNS);
        $page = max(1, $page);
        $where = "campaign_id = :campaign_id AND status NOT IN ('draft', 'scheduled', 'archived_unknown')";
        $count = LegacyDb::connection()->prepare('SELECT COUNT(*) FROM campaign_broadcasts WHERE ' . $where);
        $count->execute(['campaign_id' => $campaignId]);
        $total = (int) $count->fetchColumn();
        $ids = LegacyDb::connection()->prepare('SELECT id FROM campaign_broadcasts WHERE ' . $where
            . ' ORDER BY COALESCE(scheduled_for, created_at) DESC, id DESC LIMIT 10 OFFSET :offset');
        $ids->bindValue(':campaign_id', $campaignId, PDO::PARAM_INT);
        $ids->bindValue(':offset', ($page - 1) * 10, PDO::PARAM_INT);
        $ids->execute();
        $items = [];
        foreach ($ids->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $broadcast = app(CampaignRepository::class)->broadcastDetailForUser((int) $id, $campaignId, $this->context->userId());
            if (!is_array($broadcast)) {
                continue;
            }
            $statuses = array_count_values(array_map(static fn (array $target): string =>
                $target['revoked_at'] !== null ? 'revoked' : (string) $target['status'], $broadcast['targets']));
            $items[] = [
                'broadcast_id' => (int) $broadcast['id'],
                'kind' => self::kind($broadcast),
                'text' => mb_substr((string) $broadcast['message_text'], 0, 160),
                'status' => (string) $broadcast['status'],
                'sent_at' => $broadcast['scheduled_for'] ?: $broadcast['created_at'],
                'target_count' => count($broadcast['targets']),
                'delivered' => $statuses['sent'] ?? 0,
                'failed' => $statuses['failed'] ?? 0,
                'unconfirmed' => ($statuses['unconfirmed'] ?? 0) + ($statuses['unknown'] ?? 0),
                'revoked' => $statuses['revoked'] ?? 0,
                'can_revoke' => app(CampaignRepository::class)->revocableBroadcastTargets($broadcast) !== [],
                'can_retry' => app(CampaignRepository::class)->retryableBroadcastTargets($broadcast) !== [],
            ];
        }
        return ['client_id' => $clientId, 'campaign_id' => $campaignId, 'page' => $page,
            'pages' => max(1, (int) ceil($total / 10)), 'total' => $total, 'items' => $items,
            'community_texts' => $page === 1 ? self::communityTexts($campaignId) : []];
    }

    /**
     * Single texts sent to one Community through grupizo_community_text_send (latest 10).
     * @return array<mixed>
     */
    private static function communityTexts(int $campaignId): array
    {
        try {
            $statement = LegacyDb::connection()->prepare('SELECT s.approval_id, s.message_text, s.status, s.created_at, s.updated_at, i.community_name, i.community_sequence '
                . 'FROM mcp_community_text_sends s LEFT JOIN campaign_community_instances i ON i.id = s.community_instance_id '
                . 'WHERE s.campaign_id = :campaign ORDER BY s.created_at DESC LIMIT 10');
            $statement->execute(['campaign' => $campaignId]);
        } catch (PDOException) {
            return []; // Installations without the MCP text ledger.
        }
        return array_map(static fn (array $row): array => [
            'approval_id' => (string) $row['approval_id'],
            'community' => trim((string) ($row['community_name'] ?? '')) ?: ('#' . (int) ($row['community_sequence'] ?? 0)),
            'text' => mb_substr((string) $row['message_text'], 0, 160),
            // sent = WhatsApp confirmed; uncertain = the connector did not confirm (never resent automatically).
            'status' => (string) $row['status'],
            'sent_at' => $row['created_at'],
            'updated_at' => $row['updated_at'],
        ], $statement->fetchAll());
    }

    /** @return array<string,mixed> */
    public function revokePrepare(int $clientId, int $campaignId, int $broadcastId, string $idempotencyKey): array
    {
        $broadcast = $this->broadcast($clientId, $campaignId, $broadcastId);
        $targets = app(CampaignRepository::class)->revocableBroadcastTargets($broadcast);
        if ($targets === []) {
            throw new DomainException('Nada para apagar: o WhatsApp só permite apagar mensagens enviadas há menos de 48 horas, e só onde foram entregues.');
        }
        $prepared = app(McpApprovals::class)->prepare(
            $this->context,
            $clientId,
            self::scope($broadcast),
            'grupizo_campaign_broadcast_revoke',
            ['campaign_id' => $campaignId, 'broadcast_id' => $broadcastId],
            ['action_key' => 'campaign_broadcast_revoke', 'resource' => $this->resource($campaignId, $broadcast, count($targets))],
            $idempotencyKey
        );
        return [...$prepared, 'campaign_id' => $campaignId, 'broadcast_id' => $broadcastId, 'communities' => count($targets)];
    }

    /** @return array<string,mixed> */
    public function revoke(int $clientId, int $campaignId, int $broadcastId, string $approvalId): array
    {
        $broadcast = $this->broadcast($clientId, $campaignId, $broadcastId);
        $this->consume($clientId, $broadcast, 'grupizo_campaign_broadcast_revoke', $campaignId, $broadcastId, $approvalId);
        $result = app(CampaignBroadcastActions::class)->revoke($broadcastId, $campaignId, $this->context->userId());
        return ['client_id' => $clientId, 'campaign_id' => $campaignId, 'broadcast_id' => $broadcastId, ...$result];
    }

    /** @return array<string,mixed> */
    public function retryPrepare(int $clientId, int $campaignId, int $broadcastId, string $idempotencyKey): array
    {
        $broadcast = $this->broadcast($clientId, $campaignId, $broadcastId);
        $targets = app(CampaignRepository::class)->retryableBroadcastTargets($broadcast);
        if ($targets === []) {
            throw new DomainException('Nada para reenviar: não há comunidades com falha definitiva neste envio, ou ele ainda está em andamento.');
        }
        $prepared = app(McpApprovals::class)->prepare(
            $this->context,
            $clientId,
            self::scope($broadcast),
            'grupizo_campaign_broadcast_retry',
            ['campaign_id' => $campaignId, 'broadcast_id' => $broadcastId],
            ['action_key' => 'campaign_broadcast_retry', 'resource' => $this->resource($campaignId, $broadcast, count($targets))],
            $idempotencyKey
        );
        return [...$prepared, 'campaign_id' => $campaignId, 'broadcast_id' => $broadcastId, 'communities' => count($targets)];
    }

    /** @return array<string,mixed> */
    public function retry(int $clientId, int $campaignId, int $broadcastId, string $approvalId): array
    {
        $broadcast = $this->broadcast($clientId, $campaignId, $broadcastId);
        $this->consume($clientId, $broadcast, 'grupizo_campaign_broadcast_retry', $campaignId, $broadcastId, $approvalId);
        $result = app(CampaignBroadcastActions::class)->retry($broadcastId, $campaignId, $this->context->userId());
        return ['client_id' => $clientId, 'campaign_id' => $campaignId, 'broadcast_id' => $broadcastId, ...$result,
            'next_step' => 'Reenvio enfileirado. Consulte grupizo_campaign_broadcasts_list para ver o resultado por comunidade; não repita a operação.'];
    }

    /** @param array<mixed> $broadcast */
    private function consume(int $clientId, array $broadcast, string $tool, int $campaignId, int $broadcastId, string $approvalId): void
    {
        $pdo = LegacyDb::connection();
        LegacyDb::begin();
        try {
            app(McpApprovals::class)->consume(
                $this->context,
                $approvalId,
                $clientId,
                self::scope($broadcast),
                $tool,
                ['campaign_id' => $campaignId, 'broadcast_id' => $broadcastId]
            );
            LegacyDb::commit();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                LegacyDb::rollBack();
            }
            throw $exception;
        }
    }

    /** @return array<string,mixed> */
    private function campaign(int $clientId, int $campaignId, string $scope): array
    {
        $this->context->requireClient($clientId, $scope);
        $campaign = app(CampaignRepository::class)->forUser($campaignId, $this->context->userId());
        if (!is_array($campaign) || (int) $campaign['client_id'] !== $clientId) {
            throw new DomainException('Campanha não autorizada.');
        }
        return $campaign;
    }

    /** @return array<string,mixed> */
    private function broadcast(int $clientId, int $campaignId, int $broadcastId): array
    {
        $this->campaign($clientId, $campaignId, McpScopes::READ_CAMPAIGNS);
        $broadcast = app(CampaignRepository::class)->broadcastDetailForUser($broadcastId, $campaignId, $this->context->userId());
        if (!is_array($broadcast)) {
            throw new DomainException('Disparo ou enquete não encontrado nesta campanha.');
        }
        $this->context->requireClient($clientId, self::scope($broadcast));
        return $broadcast;
    }

    /** @param array<mixed> $broadcast */
    private static function scope(array $broadcast): string
    {
        return $broadcast['poll_options_json'] !== null ? McpScopes::SEND_POLLS : McpScopes::SEND_BROADCASTS;
    }

    /** @param array<mixed> $broadcast */
    private static function kind(array $broadcast): string
    {
        return $broadcast['poll_options_json'] !== null ? 'poll' : (!empty($broadcast['audio_path']) ? 'audio' : (!empty($broadcast['image_path']) ? 'image' : 'text'));
    }

    /** @param array<mixed> $broadcast */
    private function resource(int $campaignId, array $broadcast, int $communities): string
    {
        $text = trim((string) $broadcast['message_text']);
        $label = self::kind($broadcast) === 'poll' ? 'Enquete' : 'Disparo';
        return 'Campanha #' . $campaignId . ' · ' . $label . ' #' . (int) $broadcast['id']
            . ($text !== '' ? ' "' . mb_substr($text, 0, 60) . (mb_strlen($text) > 60 ? '…' : '') . '"' : '')
            . ' · ' . $communities . ' comunidade(s)';
    }
}
