<?php

declare(strict_types=1);

namespace App\Domain\Campaigns;

use DomainException;
use InvalidArgumentException;
use PDO;

/** Read-only fail-closed inventory of durable campaign dependencies.
 * A caller must hold CampaignOperationalState's row fence during revalidation.
 * No cancellation, connector request or deletion is performed here.
 */
final class CampaignDeletionBarrier
{
    /** Unknown states block; these are the only terminal states accepted for intents. */
    private const TERMINAL = ['completed','cancelled','canceled','rejected','sent'];

    public const CAMPAIGN_INTENTS = [
        'campaign_community_configurations' => 'status',
        'mcp_schedule_cancellations' => 'status', 'mcp_schedule_creations' => 'status',
        'mcp_schedule_edits' => 'status', 'mcp_schedule_route_edits' => 'status',
        'mcp_schedule_reschedulings' => 'status', 'mcp_poll_sends' => 'status',
        'mcp_community_text_sends' => 'status', 'mcp_broadcast_sends' => 'status',
        'mcp_direct_messages' => 'status',
        'mcp_community_provision_requests' => 'status', 'mcp_contact_sync_operations' => 'status',
        'mcp_campaign_number_additions' => 'status', 'mcp_welcome_updates' => 'status',
        'mcp_group_provision_requests' => 'status', 'campaign_group_provision_operations' => 'status',
        'campaign_community_creation_operations' => 'progress', 'campaign_model_transitions' => 'stage',
    ];

    /** @return list<array{source:string,state:string,count:int}> */
    public function scan(PDO $pdo, int $campaignId): array
    {
        if ($campaignId < 1) {
            throw new InvalidArgumentException('Invalid campaign identity.');
        }
        $result = [];
        // Legacy SQLite fixtures cannot contain these new durable approval intents.
        $hasAutoQueue = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite'
            || $pdo->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='mcp_approved_executions'")->fetchColumn() !== false;
        if ($hasAutoQueue) {
            $q = $pdo->prepare("SELECT e.status AS state,COUNT(*) AS count FROM mcp_approved_executions e "
                ."JOIN mcp_operation_approvals p ON p.id=e.approval_id WHERE p.tool_name<>'grupizo_campaign_delete' "
                ."AND e.status IN ('queued','processing','uncertain') AND (e.campaign_id=? OR e.entity_jid IN "
                .'(SELECT community_jid FROM campaign_community_instances WHERE campaign_id=? UNION SELECT group_jid FROM campaign_group_instances WHERE campaign_id=?)) GROUP BY e.status');
            $q->execute([$campaignId,$campaignId,$campaignId]);
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $result[] = ['source' => 'mcp_approved_executions','state' => (string)$r['state'],'count' => (int)$r['count']];
            }
        }
        foreach (self::CAMPAIGN_INTENTS as $table => $state) {
            // Identifiers come exclusively from this server-owned constant, never tool inputs.
            $q = $pdo->prepare("SELECT $state AS state,COUNT(*) AS count FROM $table WHERE campaign_id=? GROUP BY $state");
            $q->execute([$campaignId]);
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
                if (!in_array($r['state'], self::TERMINAL, true)) {
                    $result[] = ['source' => $table,'state' => (string)$r['state'],'count' => (int)$r['count']];
                }
            }
        }
        foreach (['campaign_broadcasts','campaign_community_model_updates'] as $table) {
            $q = $pdo->prepare("SELECT status AS state,COUNT(*) AS count FROM $table WHERE campaign_id=? GROUP BY status");
            $q->execute([$campaignId]);
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
                // Local drafts have no job. Failed/unrecognized states require explicit reconciliation.
                if (!in_array($r['state'], [...self::TERMINAL,'draft'], true)) {
                    $result[] = ['source' => $table,'state' => (string)$r['state'],'count' => (int)$r['count']];
                }
            }
        }
        foreach (['mcp_group_metadata_edits','mcp_group_photo_edits','mcp_community_permission_edits'] as $table) {
            $q = $pdo->prepare("SELECT status AS state,COUNT(*) AS count FROM $table WHERE entity_jid IN "
                . '(SELECT community_jid FROM campaign_community_instances WHERE campaign_id=? '
                . 'UNION SELECT group_jid FROM campaign_group_instances WHERE campaign_id=?) GROUP BY status');
            $q->execute([$campaignId,$campaignId]);
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
                if (!in_array($r['state'], self::TERMINAL, true)) {
                    $result[] = ['source' => $table,'state' => (string)$r['state'],'count' => (int)$r['count']];
                }
            }
        }
        $q = $pdo->prepare("SELECT import_progress AS state,COUNT(*) AS count FROM campaign_community_instances WHERE campaign_id=? AND import_progress IS NOT NULL AND import_progress<>'completed' GROUP BY import_progress");
        $q->execute([$campaignId]);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $result[] = ['source' => 'community_import','state' => (string)$r['state'],'count' => (int)$r['count']];
        }
        foreach (['campaign_community_instances','campaign_group_instances'] as $table) {
            $q = $pdo->prepare("SELECT status AS state,COUNT(*) AS count FROM $table WHERE campaign_id=? AND status IN ('creating','pending','uncertain','unconfirmed') GROUP BY status");
            $q->execute([$campaignId]);
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $result[] = ['source' => $table,'state' => (string)$r['state'],'count' => (int)$r['count']];
            }
        }
        $q = $pdo->prepare("SELECT provisioning_status AS state,COUNT(*) AS count FROM campaign_whatsapp_accounts WHERE campaign_id=? AND provisioning_status<>'active' GROUP BY provisioning_status");
        $q->execute([$campaignId]);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $result[] = ['source' => 'campaign_whatsapp_accounts','state' => (string)$r['state'],'count' => (int)$r['count']];
        }
        return $result;
    }

    public function requireClear(PDO $pdo, int $campaignId): void
    {
        app(CampaignOperationalState::class)->requireOperational($pdo, $campaignId);
        if ($this->scan($pdo, $campaignId) !== []) {
            throw new DomainException('A campanha possui operações pendentes ou sem reconciliação.');
        }
    }
}
