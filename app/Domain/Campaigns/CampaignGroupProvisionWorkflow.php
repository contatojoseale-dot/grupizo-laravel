<?php

declare(strict_types=1);

namespace App\Domain\Campaigns;

use App\Domain\Campaigns\Support\CampaignDb;
use App\Domain\Security\AuditLogger;
use App\Domain\WhatsApp\WhatsAppConnector;
use Closure;
use DomainException;
use LogicException;
use PDO;
use Throwable;

/** Shared panel/worker coordinator. Reservations and immutable intents commit together. */
final class CampaignGroupProvisionWorkflow
{
    public function __construct(
        private ?Closure $executeRemote = null,
        private ?Closure $inspectRemote = null,
        private ?Closure $provision = null,
        private ?Closure $secondaryStatus = null
    ) {
    }

    /**
     * Called only inside the existing repository reservation transaction.
     * @param array<mixed> $payload
     */
    public static function enqueue(
        PDO $pdo,
        int $campaignId,
        int $userId,
        string $key,
        string $kind,
        string $connectionId,
        ?int $instanceId,
        array $payload
    ): void {
        if (!$pdo->inTransaction() || !in_array($kind, ['initial','additional','import'], true)
            || preg_match('/^[a-f0-9]{32}$/D', $key) !== 1) {
            throw new LogicException('Invalid group reservation.');
        }
        $payload['creationKey'] = $key;
        $pdo->prepare('INSERT INTO campaign_group_provision_operations '
            . '(operation_key,campaign_id,user_id,instance_id,kind,connection_id,payload_json) VALUES (?,?,?,?,?,?,?)')
            ->execute([$key,$campaignId,$userId,$instanceId,$kind,$connectionId,json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);
        app(AuditLogger::class)->recordStrict(
            'campaign_group_provision_requested',
            $userId,
            ['resource_type' => 'campaign','resource_id' => $campaignId,'operation_kind' => $kind,'operation_hash' => hash('sha256', $key)]
        );
    }

    /** @return array<mixed>|false */
    public static function row(string $key): array|false
    {
        $q = CampaignDb::connection()->prepare('SELECT * FROM campaign_group_provision_operations WHERE operation_key=?');
        $q->execute([$key]);
        return $q->fetch();
    }

    /** @return array<mixed> */
    public static function pending(int $limit = 20): array
    {
        return CampaignDb::connection()->query("SELECT operation_key FROM campaign_group_provision_operations WHERE status<>'completed' ORDER BY CASE WHEN status IN ('queued','external_in_flight','external_confirmed') THEN 0 ELSE 1 END,updated_at,operation_key LIMIT "
            .max(1, min(100, $limit)))->fetchAll(PDO::FETCH_COLUMN);
    }

    public static function assertNoPending(PDO $pdo, int $campaignId): void
    {
        $q = $pdo->prepare("SELECT 1 FROM campaign_group_provision_operations WHERE campaign_id=? AND status<>'completed' LIMIT 1");
        $q->execute([$campaignId]);
        if ($q->fetchColumn() !== false) {
            throw new DomainException('Aguarde a confirmação do grupo antes de alterar esta campanha.');
        }
    }

    public static function hasBlockingJid(string $jid): bool
    {
        $q = CampaignDb::connection()->prepare("SELECT 1 FROM campaign_group_provision_operations o LEFT JOIN campaign_group_instances i ON i.id=o.instance_id "
            ."WHERE o.status<>'completed' AND (o.external_group_jid=? OR i.group_jid=?) LIMIT 1");
        $q->execute([$jid,$jid]);
        return $q->fetchColumn() !== false;
    }

    /** Signed connector gate checks the live primary, owner and reservation before each step. */
    public static function dispatchAllowed(string $connectionId, string $key): bool
    {
        // No original, McpGroupProvisionTools podia vetar aqui, mas só dentro do worker MCP; o painel nunca o carregava.
        $row = self::row($key);
        if (!is_array($row) || $row['status'] !== 'submitting' || $row['connection_id'] !== $connectionId) {
            return false;
        }
        $q = CampaignDb::connection()->prepare("SELECT c.status,c.creation_key FROM campaigns c JOIN whatsapp_accounts w ON w.id=c.whatsapp_account_id "
            ."JOIN clients cl ON cl.id=c.client_id WHERE c.id=? AND w.connection_id=? AND w.connection_status='connected' "
            ."AND EXISTS(SELECT 1 FROM effective_client_access e WHERE e.client_id=cl.id AND e.user_id=?)");
        $q->execute([$row['campaign_id'],$connectionId,$row['user_id']]);
        $campaign = $q->fetch();
        if (!is_array($campaign)) {
            return false;
        }
        if ($row['kind'] === 'initial') {
            return $campaign['status'] === 'creating'
                && hash_equals((string)$campaign['creation_key'], $key);
        }
        $reservation = CampaignDb::connection()->prepare("SELECT creation_key,status,campaign_id FROM campaign_group_instances WHERE id=?");
        $reservation->execute([$row['instance_id']]);
        $instance = $reservation->fetch();
        return is_array($instance) && $instance['status'] === 'creating'
            && (int)$instance['campaign_id'] === (int)$row['campaign_id']
            && hash_equals((string)$instance['creation_key'], $key);
    }

    /**
     * CLI-only initiator. Repeated POSTs can only resume unattempted durable connector steps.
     * @return array<mixed>
     */
    public function processOne(string $key): array
    {
        if (PHP_SAPI !== 'cli') {
            throw new LogicException('Group execution requires worker.');
        }
        $row = self::row($key);
        if (!is_array($row)) {
            throw new DomainException('Group operation not found.');
        }
        if ($row['status'] === 'completed') {
            return $row;
        }
        // No original, McpGroupProvisionTools podia vetar mutações, mas só dentro do worker MCP; aqui sempre são permitidas.
        $inspect = $this->inspectRemote ?? static fn (array $r): ?array => app(WhatsAppConnector::class)->groupProvisionStatus($r['connection_id'], $r['operation_key']);
        $execute = $this->executeRemote ?? static fn (array $r, array $p): ?array => app(WhatsAppConnector::class)->groupProvision(
            $r['connection_id'],
            $r['operation_key'],
            $r['kind'] === 'import' ? 'import' : (isset($p['communityId']) ? 'child' : 'create'),
            $p
        );
        $maySubmit = in_array($row['status'], ['queued','external_in_flight'], true)
            && self::transition($key, $row['status'], 'submitting');
        if ($maySubmit) {
            if (!self::dispatchAllowed($row['connection_id'], $key)) {
                self::transition($key, 'submitting', $row['status']);
                return self::row($key);
            }
            $payload = json_decode($row['payload_json'], true, 32, JSON_THROW_ON_ERROR);
            try {
                $receipt = $execute($row, $payload);
            } catch (Throwable) {
                $receipt = null;
            }
            if (is_array($receipt) && ($receipt['status'] ?? '') === 'completed') {
                self::confirm($row, $receipt);
            } else {
                self::transition($key, 'submitting', 'external_uncertain');
            }
        } elseif (in_array($row['status'], ['external_uncertain','submitting','external_in_flight'], true)) {
            try {
                $receipt = $inspect($row);
            } catch (Throwable) {
                return $row;
            }
            if (is_array($receipt) && ($receipt['status'] ?? '') === 'completed') {
                self::confirm($row, $receipt);
            } elseif (is_array($receipt) && ($receipt['status'] ?? '') === 'pending'
                && ($row['status'] === 'external_uncertain' || strtotime((string)$row['updated_at']) < time() - 30)) {
                self::transition($key, $row['status'], 'external_in_flight');
            } elseif ($row['status'] === 'external_uncertain') {
                self::transition($key, 'external_uncertain', 'external_uncertain');
            }
        }
        $row = self::row($key);
        if (in_array($row['status'], ['external_confirmed','provisioning','provisioning_uncertain'], true)) {
            $status = $this->secondaryStatus ?? static fn (array $r): array => app(CampaignWhatsAppAccountRepository::class)->secondaryProvisioningStatusForTarget(
                (int)$r['campaign_id'],
                $r['connection_id'],
                'group',
                $r['external_group_jid']
            );
            $current = $status($row);
            if (self::allConfirmed($current)) {
                $this->complete($row);
            } elseif ($row['status'] === 'external_confirmed' && self::transition($key, 'external_confirmed', 'provisioning')) {
                $provision = $this->provision ?? static fn (array $r): array => app(CampaignWhatsAppAccountRepository::class)->provisionActiveSecondariesForTarget(
                    (int)$r['campaign_id'],
                    $r['connection_id'],
                    'group',
                    $r['external_group_jid'],
                    $r['invite_url']
                );
                try {
                    $result = $provision($row);
                    if (self::allConfirmed($result)) {
                        $this->complete($row);
                    } else {
                        self::transition($key, 'provisioning', 'provisioning_uncertain');
                    }
                } catch (Throwable) {
                    self::transition($key, 'provisioning', 'provisioning_uncertain');
                }
            } elseif ($row['status'] === 'provisioning_uncertain') {
                self::transition($key, 'provisioning_uncertain', 'provisioning_uncertain');
            }
        }
        return self::row($key);
    }

    private static function transition(string $key, string $from, string $to): bool
    {
        $q = CampaignDb::connection()->prepare('UPDATE campaign_group_provision_operations SET status=?,updated_at=CURRENT_TIMESTAMP WHERE operation_key=? AND status=?');
        $q->execute([$to,$key,$from]);
        return $q->rowCount() === 1;
    }

    /**
     * @param array<mixed> $receipt
     * @param array<mixed> $row
     */
    private static function confirm(array $row, array $receipt): void
    {
        $payload = json_decode($row['payload_json'], true, 32, JSON_THROW_ON_ERROR);
        if (($receipt['operationKey'] ?? '') !== $row['operation_key'] || preg_match('/^[0-9-]{8,96}@g\.us$/D', (string)($receipt['groupId'] ?? '')) !== 1
            || preg_match('#^https://chat\.whatsapp\.com/[A-Za-z0-9_-]{8,64}$#D', (string)($receipt['inviteUrl'] ?? '')) !== 1
            || !is_int($receipt['memberCount'] ?? null) || $receipt['memberCount'] < 0
            || ($row['kind'] === 'import' && ($receipt['groupId'] ?? null) !== ($payload['groupId'] ?? null))) {
            throw new DomainException('Invalid group receipt.');
        }
        CampaignDb::connection()->prepare("UPDATE campaign_group_provision_operations SET status='external_confirmed',external_group_jid=?,invite_url=?,member_count=?,updated_at=CURRENT_TIMESTAMP WHERE operation_key=? AND status IN ('external_in_flight','external_uncertain','submitting')")
            ->execute([$receipt['groupId'],$receipt['inviteUrl'],$receipt['memberCount'],$row['operation_key']]);
    }

    /** @param array<mixed> $row */
    private function activate(array $row): void
    {
        $pdo = CampaignDb::connection();
        if ($row['kind'] === 'initial') {
            $source = $pdo->prepare('SELECT status,creation_key FROM campaigns WHERE id=?'.(CampaignDb::supportsForUpdate() ? ' FOR UPDATE' : ''));
            $source->execute([$row['campaign_id']]);
            $reservation = $source->fetch();
        } else {
            $source = $pdo->prepare('SELECT status,creation_key FROM campaign_group_instances WHERE id=? AND campaign_id=?'.(CampaignDb::supportsForUpdate() ? ' FOR UPDATE' : ''));
            $source->execute([$row['instance_id'],$row['campaign_id']]);
            $reservation = $source->fetch();
        }
        if (!is_array($reservation) || $reservation['status'] !== 'creating'
            || !hash_equals((string)$reservation['creation_key'], $row['operation_key'])) {
            throw new DomainException('Group reservation changed before activation.');
        }
        if ($row['kind'] === 'initial') {
            $payload = json_decode($row['payload_json'], true, 32, JSON_THROW_ON_ERROR);
            app(CampaignRepository::class)->activateInitialGroup((int)$row['campaign_id'], (int)$row['user_id'], [
                'group_id' => $row['external_group_jid'],'invite_url' => $row['invite_url'],
                'member_count' => (int)$row['member_count'],'community_id' => $payload['communityId'] ?? null]);
        } elseif ($row['kind'] === 'import') {
            $payload = json_decode($row['payload_json'], true, 32, JSON_THROW_ON_ERROR);
            app(CampaignRepository::class)->activateExistingGroup((int)$row['instance_id'], (int)$row['campaign_id'], (int)$row['user_id'], $row['invite_url'], (int)$row['member_count'], (int)$payload['capacity']);
        } else {
            app(CampaignRepository::class)->activateReservedGroup((int)$row['instance_id'], [
                'group_id' => $row['external_group_jid'],'invite_url' => $row['invite_url'],'member_count' => (int)$row['member_count']]);
        }
    }

    /** @param array<mixed> $result */
    private static function allConfirmed(array $result): bool
    {
        return isset($result['target_count'],$result['confirmed']) && (int)$result['target_count'] >= (int)0
            && (int)$result['confirmed'] === (int)$result['target_count'] && (int)($result['failed'] ?? 0) === 0 && (int)($result['unknown'] ?? 0) === 0;
    }

    /** @param array<mixed> $row */
    private function complete(array $row): void
    {
        $pdo = CampaignDb::connection();
        $pdo->beginTransaction();
        try {
            $lock = $pdo->prepare('SELECT status FROM campaign_group_provision_operations WHERE operation_key=?'.(CampaignDb::supportsForUpdate() ? ' FOR UPDATE' : ''));
            $lock->execute([$row['operation_key']]);
            if (!in_array($lock->fetchColumn(), ['external_confirmed','provisioning','provisioning_uncertain'], true)) {
                $pdo->commit();
                return;
            }
            $this->activate($row);
            $q = $pdo->prepare("UPDATE campaign_group_provision_operations SET status='completed',updated_at=CURRENT_TIMESTAMP WHERE operation_key=? AND status IN ('external_confirmed','provisioning','provisioning_uncertain')");
            $q->execute([$row['operation_key']]);
            if ($q->rowCount() === 1) {
                app(AuditLogger::class)->recordStrict(
                    'campaign_group_provision_completed',
                    (int)$row['user_id'],
                    ['resource_type' => 'campaign','resource_id' => (int)$row['campaign_id'],'operation_hash' => hash('sha256', $row['operation_key'])]
                );
            }
            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }throw $error;
        }
    }
}
