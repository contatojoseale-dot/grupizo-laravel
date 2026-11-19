<?php

declare(strict_types=1);

namespace App\Domain\Mcp;

use App\Domain\Campaigns\CampaignRepository;
use App\Domain\Contacts\ContactRepository;
use App\Domain\Security\AuditLogger;
use App\Domain\WhatsApp\WhatsAppAccountRepository;
use App\Domain\WhatsApp\WhatsAppConnector;
use App\Domain\Workers\WorkerRuntime;
use App\Support\LegacyConfig;
use App\Support\LegacyDb;
use Closure;
use DomainException;
use InvalidArgumentException;
use LogicException;
use PDO;
use Throwable;

/** Manual "save contacts now": approved snapshot, atomic writes and bounded durable batches. */
final class McpContactSyncTools
{
    private Closure $members;
    public function __construct(private McpTokenContext $context, ?Closure $members = null)
    {
        $this->members = $members ?? static fn (string $connection, string $jid): ?array => app(WhatsAppConnector::class)->communityMembers($connection, $jid);
    }

    /** @return array<mixed> */
    public function prepare(int $clientId, int $campaignId, ?int $tagId, string $key): array
    {
        $this->context->requireClient($clientId, McpScopes::SYNC_CAMPAIGN_CONTACTS);
        $campaign = $this->campaign($clientId, $campaignId);
        $this->tag($clientId, $tagId);
        $snapshot = $this->snapshot($campaignId);
        $params = self::params($campaignId, (string) $campaign['whatsapp_connection_id'], $snapshot, $tagId);
        $approval = app(McpApprovals::class)->prepare(
            $this->context,
            $clientId,
            McpScopes::SYNC_CAMPAIGN_CONTACTS,
            'grupizo_campaign_contacts_sync',
            $params,
            ['action_key' => 'campaign_contacts_sync', 'resource' => (string) $campaign['name'] . ' · #' . $campaignId,
                'current_state' => count($snapshot) . ' comunidades selecionadas',
                'new_state' => 'Salvar membros como contatos' . ($tagId === null ? '' : ' · tag #' . $tagId)],
            $key
        );
        return [...$approval, 'community_count' => count($snapshot), 'snapshot' => $snapshot];
    }

    /**
     * @param array<mixed> $snapshot
     * @return array<mixed>
     */
    public function execute(int $clientId, int $campaignId, ?int $tagId, array $snapshot, string $approvalId): array
    {
        $this->context->requireClient($clientId, McpScopes::SYNC_CAMPAIGN_CONTACTS);
        $prior = self::row($approvalId);
        if (is_array($prior)) {
            $this->assertIntent(
                $prior,
                $clientId,
                $campaignId,
                $tagId,
                self::params($campaignId, (string)$prior['connection_id'], $snapshot, $tagId)
            );
            return self::result($prior);
        }
        $campaign = $this->campaign($clientId, $campaignId);
        $this->tag($clientId, $tagId);
        if ($snapshot !== $this->snapshot($campaignId)) {
            throw new DomainException('Comunidades da campanha alteradas; prepare nova aprovação.');
        }
        $params = self::params($campaignId, (string) $campaign['whatsapp_connection_id'], $snapshot, $tagId);
        $pdo = LegacyDb::connection();
        LegacyDb::begin();
        try {
            $lock = $pdo->prepare('SELECT whatsapp_account_id FROM campaigns WHERE id=? AND client_id=?'
                . (LegacyDb::supportsForUpdate() ? ' FOR UPDATE' : ''));
            $lock->execute([$campaignId, $clientId]);
            if ((int) $lock->fetchColumn() !== (int) $campaign['whatsapp_account_id']
                || $this->snapshot($campaignId) !== $snapshot) {
                throw new DomainException('Campanha ou comunidades alteradas.');
            }
            app(McpApprovals::class)->consume(
                $this->context,
                $approvalId,
                $clientId,
                McpScopes::SYNC_CAMPAIGN_CONTACTS,
                'grupizo_campaign_contacts_sync',
                $params
            );
            $pdo->prepare('INSERT INTO mcp_contact_sync_operations (approval_id,authorization_id,user_id,client_id,campaign_id,active_campaign_id,connection_id,community_snapshot_json,tag_id) VALUES (?,?,?,?,?,?,?,?,?)')
                ->execute([$approvalId,$this->context->authorizationId(),$this->context->userId(),$clientId,$campaignId,$campaignId,
                    $campaign['whatsapp_connection_id'],json_encode($snapshot, JSON_THROW_ON_ERROR),$tagId]);
            app(AuditLogger::class)->recordStrict('mcp_campaign_contacts_sync_requested', $this->context->userId(), [
                'client_id' => $clientId,'campaign_id' => $campaignId,'resource_type' => 'campaign',
                'mcp_tool' => 'grupizo_campaign_contacts_sync','mcp_grant_id' => $this->context->authorizationId(),
                'mcp_approval_hash' => hash('sha256', $approvalId)]);
            LegacyDb::commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                LegacyDb::rollBack();
            } throw $error;
        }
        app(WorkerRuntime::class)->signal('mcp-write', $approvalId);
        return self::result(self::row($approvalId));
    }

    /** @return array<mixed> */
    public function status(int $clientId, string $approvalId): array
    {
        $this->context->requireClient($clientId, McpScopes::SYNC_CAMPAIGN_CONTACTS);
        $row = self::row($approvalId);
        if (!is_array($row) || (int)$row['client_id'] !== $clientId
            || (int)$row['user_id'] !== $this->context->userId()
            || (int)$row['authorization_id'] !== $this->context->authorizationId()) {
            throw new DomainException('Operação não autorizada.');
        }
        return self::result($row);
    }

    /** @return array<mixed> */
    public static function pending(int $limit = 10): array
    {
        return LegacyDb::connection()->query("SELECT approval_id FROM mcp_contact_sync_operations WHERE status='queued' ORDER BY created_at LIMIT " . max(1, min(100, $limit)))->fetchAll(PDO::FETCH_COLUMN);
    }

    /** @return array<mixed> */
    public static function processOne(string $id, ?Closure $members = null): array
    {
        if (PHP_SAPI !== 'cli') {
            throw new LogicException('Sincronização exige worker.');
        }
        $row = self::row($id);
        if (!is_array($row)) {
            throw new DomainException('Operação não encontrada.');
        }
        if ($row['status'] !== 'queued') {
            return self::result($row);
        }
        $context = new McpTokenContext(
            (int)$row['user_id'],
            (int)$row['authorization_id'],
            new McpAuthorizationRepository(LegacyDb::connection())
        );
        $tools = new self($context, $members);
        try {
            $context->requireClient((int)$row['client_id'], McpScopes::SYNC_CAMPAIGN_CONTACTS);
            $campaign = $tools->campaign((int)$row['client_id'], (int)$row['campaign_id']);
            $snapshot = json_decode($row['community_snapshot_json'], true, 128, JSON_THROW_ON_ERROR);
            if ($campaign['whatsapp_connection_id'] !== $row['connection_id']
                || $tools->snapshot((int)$row['campaign_id']) !== $snapshot) {
                self::reject($id);
                return self::result(self::row($id));
            }
            $tools->tag((int)$row['client_id'], $row['tag_id'] === null ? null : (int)$row['tag_id']);
        } catch (DomainException) {
            return self::result($row);
        }
        if (count($snapshot) > 100) {
            return $tools->processBatches($row, $snapshot);
        }
        $sources = [];
        foreach ($snapshot as $entry) {
            $reply = ($tools->members)((string)$row['connection_id'], (string)$entry['jid']);
            if (!is_array($reply) || ($reply['operation']['stale'] ?? false) === true
                || ($reply['communityId'] ?? '') !== $entry['jid']
                || !is_array($reply['members'] ?? null)) {
                return self::result($row);
            }
            $sources[] = ['community' => ['id' => (int)$entry['id'],'campaign_id' => (int)$row['campaign_id'],
                'community_name' => (string)$entry['name']], 'members' => $reply['members']];
        }
        $pdo = LegacyDb::connection();
        LegacyDb::begin();
        try {
            $lock = $pdo->prepare('SELECT status FROM mcp_contact_sync_operations WHERE approval_id=?'
                . (LegacyDb::supportsForUpdate() ? ' FOR UPDATE' : ''));
            $lock->execute([$id]);
            if ($lock->fetchColumn() !== 'queued') {
                LegacyDb::commit();
                return self::result(self::row($id));
            }
            $context->requireClient((int)$row['client_id'], McpScopes::SYNC_CAMPAIGN_CONTACTS);
            $campaign = $tools->campaign((int)$row['client_id'], (int)$row['campaign_id']);
            if ($campaign['whatsapp_connection_id'] !== $row['connection_id']
                || $tools->snapshot((int)$row['campaign_id']) !== $snapshot) {
                throw new DomainException('Campanha alterada durante a consulta.');
            }
            $campaign['user_id'] = (int)$row['user_id'];
            $result = app(ContactRepository::class)->synchronizeCampaign($campaign, $sources, $row['tag_id'] === null ? null : (int)$row['tag_id']);
            $pdo->prepare("UPDATE mcp_contact_sync_operations SET status='completed',active_campaign_id=NULL,result_json=?,updated_at=CURRENT_TIMESTAMP WHERE approval_id=?")
                ->execute([json_encode($result, JSON_THROW_ON_ERROR),$id]);
            app(AuditLogger::class)->recordStrict('mcp_campaign_contacts_synchronized', (int)$row['user_id'], [
                'client_id' => (int)$row['client_id'],'campaign_id' => (int)$row['campaign_id'],
                'resource_type' => 'campaign','mcp_tool' => 'grupizo_campaign_contacts_sync',
                'mcp_grant_id' => (int)$row['authorization_id'],...$result]);
            LegacyDb::commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                LegacyDb::rollBack();
            } throw $error;
        }
        return self::result(self::row($id));
    }

    /** @return array<mixed> */
    private function campaign(int $clientId, int $campaignId): array
    {
        $campaign = app(CampaignRepository::class)->forUser($campaignId, $this->context->userId());
        if (!is_array($campaign) || (int)$campaign['client_id'] !== $clientId
            || !is_string($campaign['whatsapp_connection_id'] ?? null) || $campaign['whatsapp_connection_id'] === '') {
            throw new DomainException('Campanha não autorizada ou sem conexão.');
        }
        $account = app(WhatsAppAccountRepository::class)->findOwnedByConnectionId((string)$campaign['whatsapp_connection_id'], $this->context->userId());
        if (!is_array($account) || (int)$account['client_id'] !== $clientId || $account['connection_status'] !== 'connected') {
            throw new DomainException('Número da campanha indisponível.');
        }
        return $campaign;
    }

    /** @return array<mixed> */
    private function snapshot(int $campaignId): array
    {
        $rows = app(CampaignRepository::class)->communityInstancesForUser($campaignId, $this->context->userId());
        $snapshot = [];
        foreach ($rows as $row) {
            if (in_array($row['status'], ['active','full'], true)
                && is_string($row['community_jid'] ?? null) && $row['community_jid'] !== '') {
                $snapshot[] = ['id' => (int)$row['id'],'jid' => $row['community_jid'],'name' => (string)$row['community_name']];
            }
        }
        if ($snapshot === [] || strlen(json_encode($snapshot, JSON_THROW_ON_ERROR)) > 1024 * 1024) {
            throw new DomainException('Campanha sem comunidades ou snapshot acima do limite seguro de 1 MiB.');
        }
        return $snapshot;
    }

    /**
     * Bounded reads and atomic checkpoints; a restart never repeats committed contact writes.
     * @param array<mixed> $row
     * @param array<mixed> $snapshot
     * @return array<mixed>
     */
    private function processBatches(array $row, array $snapshot): array
    {
        $pdo = LegacyDb::connection();
        $id = $row['approval_id'];
        $completed = [];
        $q = $pdo->prepare('SELECT community_id FROM mcp_contact_sync_batches WHERE approval_id=?');
        $q->execute([$id]);
        foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $value) {
            $completed[(int)$value] = true;
        }
        $remaining = array_values(array_filter($snapshot, static fn (array $source): bool => !isset($completed[$source['id']])));
        foreach (array_slice($remaining, 0, 5) as $entry) {
            $this->context->requireClient((int)$row['client_id'], McpScopes::SYNC_CAMPAIGN_CONTACTS);
            $reply = ($this->members)($row['connection_id'], $entry['jid']);
            if (!is_array($reply) || ($reply['operation']['stale'] ?? false) === true
                || ($reply['communityId'] ?? '') !== $entry['jid'] || !is_array($reply['members'] ?? null)
                || count($reply['members']) > 10000 || strlen(json_encode($reply['members'], JSON_THROW_ON_ERROR)) > 4 * 1024 * 1024) {
                return self::result(self::row($id));
            }
            LegacyDb::begin();
            try {
                $lock = $pdo->prepare('SELECT status FROM mcp_contact_sync_operations WHERE approval_id=?'.(LegacyDb::supportsForUpdate() ? ' FOR UPDATE' : ''));
                $lock->execute([$id]);
                if ($lock->fetchColumn() !== 'queued') {
                    LegacyDb::commit();
                    return self::result(self::row($id));
                }
                $lock = $pdo->prepare('SELECT id FROM mcp_authorizations WHERE id=?'.(LegacyDb::supportsForUpdate() ? ' FOR UPDATE' : ''));
                $lock->execute([$row['authorization_id']]);
                $this->context->requireClient((int)$row['client_id'], McpScopes::SYNC_CAMPAIGN_CONTACTS);
                $lock = $pdo->prepare('SELECT id FROM campaigns WHERE id=?'.(LegacyDb::supportsForUpdate() ? ' FOR UPDATE' : ''));
                $lock->execute([$row['campaign_id']]);
                $campaign = $this->campaign((int)$row['client_id'], (int)$row['campaign_id']);
                if ($campaign['whatsapp_connection_id'] !== $row['connection_id'] || $this->snapshot((int)$row['campaign_id']) !== $snapshot) {
                    self::reject($id);
                    LegacyDb::commit();
                    return self::result(self::row($id));
                }
                $q = $pdo->prepare('SELECT 1 FROM mcp_contact_sync_batches WHERE approval_id=? AND community_id=?');
                $q->execute([$id,$entry['id']]);
                if ($q->fetchColumn() !== false) {
                    LegacyDb::commit();
                    continue;
                }
                $this->tag((int)$row['client_id'], $row['tag_id'] === null ? null : (int)$row['tag_id']);
                $campaign['user_id'] = (int)$row['user_id'];
                $insert = match (LegacyDb::driver()) {
                    'pgsql' => 'INSERT INTO mcp_contact_sync_seen (approval_id,identity_hash) VALUES (?,?) ON CONFLICT DO NOTHING',
                    default => 'INSERT OR IGNORE INTO mcp_contact_sync_seen (approval_id,identity_hash) VALUES (?,?)',
                };
                $seen = $pdo->prepare($insert);
                $first = static function (string $identity) use ($seen, $id): bool {
                    $seen->execute([$id,hash_hmac('sha256', $identity, LegacyConfig::dataEncryptionKey())]);
                    return $seen->rowCount() === 1;
                };
                $result = app(ContactRepository::class)->synchronizeCampaign(
                    $campaign,
                    [['community' => ['id' => $entry['id'],
                    'campaign_id' => (int)$row['campaign_id'],'community_name' => $entry['name']], 'members' => $reply['members']]],
                    $row['tag_id'] === null ? null : (int)$row['tag_id'],
                    $first,
                    false
                );
                $pdo->prepare('INSERT INTO mcp_contact_sync_batches (approval_id,community_id,result_json) VALUES (?,?,?)')
                    ->execute([$id,$entry['id'],json_encode($result, JSON_THROW_ON_ERROR)]);
                $q = $pdo->prepare('SELECT result_json FROM mcp_contact_sync_batches WHERE approval_id=?');
                $q->execute([$id]);
                $stats = ['found' => 0,'new' => 0,'updated' => 0,'skipped' => 0];
                $count = 0;
                while ($json = $q->fetchColumn()) {
                    $count++;
                    $part = json_decode($json, true, 8, JSON_THROW_ON_ERROR);
                    foreach ($stats as $key => $value) {
                        $stats[$key] += $part[$key];
                    }
                }
                $stats['completed_communities'] = $count;
                $stats['total_communities'] = count($snapshot);
                $done = $count === count($snapshot);
                // The campaign-wide synchronization timestamp is truthful only after all sources commit.
                if ($done) {
                    app(ContactRepository::class)->synchronizeCampaign($campaign, [], $row['tag_id'] === null ? null : (int)$row['tag_id']);
                }
                $pdo->prepare('UPDATE mcp_contact_sync_operations SET result_json=?,status=?,active_campaign_id=?,updated_at=CURRENT_TIMESTAMP WHERE approval_id=?')
                    ->execute([json_encode($stats, JSON_THROW_ON_ERROR),$done ? 'completed' : 'queued',$done ? null : (int)$row['campaign_id'],$id]);
                app(AuditLogger::class)->recordStrict($done ? 'mcp_campaign_contacts_synchronized' : 'mcp_campaign_contacts_sync_batch', (int)$row['user_id'], [
                    'client_id' => (int)$row['client_id'],'resource_type' => 'campaign','resource_id' => (int)$row['campaign_id'],
                    'mcp_tool' => 'grupizo_campaign_contacts_sync','mcp_grant_id' => (int)$row['authorization_id'],...$stats]);
                if ($done) {
                    $pdo->prepare('DELETE FROM mcp_contact_sync_seen WHERE approval_id=?')->execute([$id]);
                }
                LegacyDb::commit();
            } catch (Throwable $error) {
                if ($pdo->inTransaction()) {
                    LegacyDb::rollBack();
                } throw $error;
            }
        }
        return self::result(self::row($id));
    }

    private function tag(int $clientId, ?int $tagId): void
    {
        if ($tagId === null) {
            return;
        }
        foreach (app(ContactRepository::class)->tagsForClient($clientId, $this->context->userId()) as $tag) {
            if ((int)$tag['id'] === $tagId) {
                return;
            }
        }
        throw new DomainException('Tag não autorizada.');
    }

    /**
     * @param array<mixed> $snapshot
     * @return array<mixed>
     */
    private static function params(int $campaignId, string $connection, array $snapshot, ?int $tag): array
    {
        return ['campaign_id' => $campaignId,'connection_id' => $connection,'communities' => $snapshot,'tag_id' => $tag];
    }
    /** @return array<mixed>|false */
    private static function row(string $id): array|false
    {
        if (preg_match('/^[a-f0-9]{48}$/D', $id) !== 1) {
            throw new InvalidArgumentException('Identidade inválida.');
        }
        $query = LegacyDb::connection()->prepare('SELECT * FROM mcp_contact_sync_operations WHERE approval_id=?');
        $query->execute([$id]);
        return $query->fetch();
    }
    /**
     * @param array<mixed> $params
     * @param array<mixed> $row
     */
    private function assertIntent(array $row, int $clientId, int $campaignId, ?int $tag, array $params): void
    {
        if ((int)$row['client_id'] !== $clientId || (int)$row['campaign_id'] !== $campaignId
            || (int)$row['user_id'] !== $this->context->userId()
            || (int)$row['authorization_id'] !== $this->context->authorizationId()
            || $row['tag_id'] !== $tag && (int)$row['tag_id'] !== $tag
            || $row['community_snapshot_json'] !== json_encode($params['communities'], JSON_THROW_ON_ERROR)
            || $row['connection_id'] !== $params['connection_id']) {
            throw new DomainException('Operação divergente.');
        }
    }
    private static function reject(string $id): void
    {
        LegacyDb::connection()->prepare("UPDATE mcp_contact_sync_operations SET status='rejected',active_campaign_id=NULL WHERE approval_id=? AND status='queued'")->execute([$id]);
    }
    /**
     * @param array<mixed> $row
     * @return array<mixed>
     */
    private static function result(array $row): array
    {
        return ['approval_id' => $row['approval_id'],'client_id' => (int)$row['client_id'],
            'campaign_id' => (int)$row['campaign_id'],'status' => $row['status'],
            'result' => $row['result_json'] === null ? null : json_decode($row['result_json'], true, 16, JSON_THROW_ON_ERROR)];
    }
}
