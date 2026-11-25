<?php

declare(strict_types=1);

namespace App\Domain\Mcp;

use App\Domain\Accounts\InstallationPolicy;
use App\Domain\Campaigns\CampaignCommunityCreationWorkflow;
use App\Domain\Campaigns\CampaignCommunityImportWorkflow;
use App\Domain\Campaigns\CampaignRepository;
use App\Domain\Security\AuditLogger;
use App\Domain\WhatsApp\WhatsAppAccountRepository;
use App\Domain\WhatsApp\WhatsAppConnector;
use App\Domain\Workers\WorkerRuntime;
use App\Support\LegacyDb;
use Closure;
use DomainException;
use InvalidArgumentException;
use LogicException;
use PDO;
use RuntimeException;
use Throwable;

/** MCP adapter for the panel's durable, multi-stage Community workflows. */
final class McpCommunityProvisionTools
{
    public function __construct(private McpTokenContext $context, private ?Closure $availableCommunities = null)
    {
    }

    /** @return array<string,mixed> */
    public function createPrepare(int $clientId, int $campaignId, string $idempotencyKey): array
    {
        $snapshot = $this->snapshot($clientId, $campaignId, McpScopes::CREATE_COMMUNITIES);
        $kind = in_array($snapshot['status'], ['draft', 'failed'], true) ? 'initial' : 'additional';
        if ($kind === 'additional' && ($snapshot['status'] !== 'active' || $snapshot['community_jid'] === '')) {
            throw new DomainException('Campanha indisponível para adicionar Comunidade.');
        }
        $params = self::parameters($campaignId, $kind, null, $snapshot);
        return [...app(McpApprovals::class)->prepare(
            $this->context,
            $clientId,
            McpScopes::CREATE_COMMUNITIES,
            'grupizo_community_create',
            $params,
            ['action_key' => 'community_create',
                'resource' => 'Campanha #' . $campaignId . ' · ' . $snapshot['community_name']
                    . ' · conexão ' . $snapshot['connection_id']],
            $idempotencyKey
        ),
            'expected_state' => $snapshot, 'operation_kind' => $kind];
    }

    /**
     * GET-only availability check; no reservation or WhatsApp update.
     * @return array<mixed>
     */
    public function importPrepare(int $clientId, int $campaignId, string $communityJid, string $idempotencyKey): array
    {
        if (preg_match('/^[0-9-]{8,96}@g\.us$/D', $communityJid) !== 1) {
            throw new InvalidArgumentException('Identificador da Comunidade inválido.');
        }
        $snapshot = $this->snapshot($clientId, $campaignId, McpScopes::IMPORT_COMMUNITIES);
        if ($snapshot['status'] !== 'active' || $snapshot['community_jid'] === '') {
            throw new DomainException('Importação exige campanha de Comunidade ativa.');
        }
        $this->requireAvailable($snapshot['connection_id'], $communityJid);
        $params = self::parameters($campaignId, 'import', $communityJid, $snapshot);
        return [...app(McpApprovals::class)->prepare(
            $this->context,
            $clientId,
            McpScopes::IMPORT_COMMUNITIES,
            'grupizo_community_import',
            $params,
            ['action_key' => 'community_import',
                'resource' => 'Campanha #' . $campaignId . ' · Comunidade ' . $communityJid
                    . ' · conexão ' . $snapshot['connection_id']],
            $idempotencyKey
        ),
            'expected_state' => $snapshot, 'community_jid' => $communityJid];
    }

    /**
     * Consumes approval and persists intent; the CLI worker performs the panel workflow.
     * @param array<mixed> $expectedState
     * @return array<mixed>
     */
    public function create(int $clientId, int $campaignId, array $expectedState, string $kind, string $approvalId): array
    {
        if (!in_array($kind, ['initial', 'additional'], true)) {
            throw new InvalidArgumentException('Tipo de criação inválido.');
        }
        return $this->request($clientId, $campaignId, $expectedState, $kind, null, $approvalId);
    }

    /**
     * @param array<string,mixed> $expectedState
     * @return array<mixed>
     */
    public function import(
        int $clientId,
        int $campaignId,
        string $communityJid,
        array $expectedState,
        string $approvalId
    ): array {
        if (preg_match('/^[0-9-]{8,96}@g\.us$/D', $communityJid) !== 1) {
            throw new InvalidArgumentException('Identificador da Comunidade inválido.');
        }
        return $this->request($clientId, $campaignId, $expectedState, 'import', $communityJid, $approvalId);
    }

    /**
     * DB-only status; never calls execute() on either workflow.
     * @return array<mixed>
     */
    public function status(int $clientId, string $approvalId): array
    {
        $row = self::byApproval($approvalId);
        if (!is_array($row)) {
            throw new DomainException('Provisionamento não encontrado.');
        }
        $scope = self::scope((string) $row['kind']);
        $this->context->requireClient($clientId, $scope);
        if ((int) $row['client_id'] !== $clientId || (int) $row['user_id'] !== $this->context->userId()
            || (int) $row['authorization_id'] !== $this->context->authorizationId()) {
            throw new DomainException('Provisionamento não autorizado.');
        }
        return self::result($row);
    }

    /**
     * @param array<string,mixed> $expectedState
     * @return array<mixed>
     */
    private function request(
        int $clientId,
        int $campaignId,
        array $expectedState,
        string $kind,
        ?string $communityJid,
        string $approvalId
    ): array {
        $scope = self::scope($kind);
        $this->context->requireClient($clientId, $scope);
        $expected = self::validateSnapshot($expectedState);
        $params = self::parameters($campaignId, $kind, $communityJid, $expected);
        $hash = hash('sha256', json_encode($params, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        $prior = self::byApproval($approvalId);
        if (is_array($prior)) {
            if ((int) $prior['authorization_id'] !== $this->context->authorizationId()
                || (int) $prior['user_id'] !== $this->context->userId()
                || (int) $prior['client_id'] !== $clientId || (int) $prior['campaign_id'] !== $campaignId
                || !hash_equals((string) $prior['params_sha256'], $hash)) {
                throw new DomainException('Operação diferente da aprovação utilizada.');
            }
            return self::result($prior);
        }
        $pdo = LegacyDb::connection();
        LegacyDb::begin();
        try {
            app(McpApprovals::class)->consume(
                $this->context,
                $approvalId,
                $clientId,
                $scope,
                $kind === 'import' ? 'grupizo_community_import' : 'grupizo_community_create',
                $params
            );
            $current = $this->snapshot($clientId, $campaignId, $scope);
            if ($current !== $expected) {
                throw new DomainException('Modelo ou conexão mudou após aprovação. Prepare novamente.');
            }
            $insert = $pdo->prepare('INSERT INTO mcp_community_provision_requests '
                . '(approval_id,authorization_id,user_id,client_id,campaign_id,active_campaign_id,kind,community_jid,snapshot_json,params_sha256) '
                . 'VALUES (:approval_id,:authorization_id,:user_id,:client_id,:campaign_id,:active_campaign_id,:kind,:community_jid,:snapshot_json,:params_sha256)');
            $insert->execute(['approval_id' => $approvalId, 'authorization_id' => $this->context->authorizationId(),
                'user_id' => $this->context->userId(), 'client_id' => $clientId, 'campaign_id' => $campaignId,
                'active_campaign_id' => $campaignId, 'kind' => $kind, 'community_jid' => $communityJid,
                'snapshot_json' => json_encode($expected, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'params_sha256' => $hash]);
            app(AuditLogger::class)->recordStrict('mcp_community_provision_requested', $this->context->userId(), [
                'client_id' => $clientId, 'resource_type' => 'campaign', 'resource_id' => $campaignId,
                'mcp_tool' => $kind === 'import' ? 'grupizo_community_import' : 'grupizo_community_create',
                'mcp_grant_id' => $this->context->authorizationId(),
                'mcp_approval_hash' => hash('sha256', $approvalId), 'operation_kind' => $kind]);
            LegacyDb::commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                LegacyDb::rollBack();
            }
            throw $error;
        }
        app(WorkerRuntime::class)->signal('mcp-write', $approvalId);
        return self::result(self::byApproval($approvalId));
    }

    /** @return list<string> */
    public static function pending(int $limit = 20): array
    {
        $query = LegacyDb::connection()->prepare("SELECT approval_id FROM mcp_community_provision_requests "
            . "WHERE status IN ('queued','running','pending_confirmation') ORDER BY created_at ASC LIMIT :limit");
        $query->bindValue('limit', max(1, min($limit, 100)), PDO::PARAM_INT);
        $query->execute();
        return array_map('strval', $query->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * Worker is the only initiator of external steps.
     * @return array<mixed>
     */
    public static function processOne(
        string $approvalId,
        ?CampaignCommunityCreationWorkflow $creationWorkflow = null,
        ?CampaignCommunityImportWorkflow $importWorkflow = null,
        ?Closure $availableCommunities = null
    ): array {
        if (PHP_SAPI !== 'cli') {
            throw new LogicException('Provisionamento externo exige worker MCP.');
        }
        $row = self::byApproval($approvalId);
        if (!is_array($row)) {
            throw new DomainException('Provisionamento não encontrado.');
        }
        if (in_array($row['status'], ['completed', 'rejected'], true)) {
            return self::result($row);
        }
        $scope = self::scope((string) $row['kind']);
        $repo = new McpAuthorizationRepository(LegacyDb::connection());
        $context = new McpTokenContext((int) $row['user_id'], (int) $row['authorization_id'], $repo);
        try {
            $context->requireClient((int) $row['client_id'], $scope);
        } catch (DomainException) {
            // A disabled flag or revoked grant stops new work, but an external
            // call already in flight may still be inspected without mutation.
            $reserved = is_string($row['reservation_json']) ? json_decode($row['reservation_json'], true) : null;
            if ($row['kind'] === 'import' && is_array($reserved)) {
                ($importWorkflow ?? CampaignCommunityImportWorkflow::production())->reconcileExternalOnly(
                    $reserved,
                    (int) $row['campaign_id'],
                    (int) $row['user_id']
                );
            } elseif ($row['workflow_operation_id'] !== null) {
                ($creationWorkflow ?? CampaignCommunityCreationWorkflow::production())->reconcileExternalOnly(
                    (int) $row['workflow_operation_id'],
                    (int) $row['campaign_id'],
                    (int) $row['user_id']
                );
            }
            return self::result(self::byApproval($approvalId));
        }

        // The existing workflow stage ledger decides whether an uncertain external
        // operation may be inspected; this adapter must never reserve twice.
        $reserved = is_string($row['reservation_json']) ? json_decode($row['reservation_json'], true) : null;
        if (!is_array($reserved)) {
            $snapshot = json_decode((string) $row['snapshot_json'], true, 32, JSON_THROW_ON_ERROR);
            $tools = new self($context, $availableCommunities);
            $current = $tools->snapshot((int) $row['client_id'], (int) $row['campaign_id'], $scope);
            $initialReserved = $row['kind'] === 'initial' && $current['status'] === 'creating'
                && $snapshot['status'] !== 'creating'
                && array_replace($current, ['status' => $snapshot['status']]) === $snapshot
                && self::creationKeyIs((int) $row['campaign_id'], $approvalId);
            if ($current !== $snapshot && !$initialReserved) {
                self::setStatus($approvalId, 'rejected', true);
                return self::result(self::byApproval($approvalId));
            }
            if ($row['kind'] === 'import') {
                $tools->requireAvailable((string) $snapshot['connection_id'], (string) $row['community_jid']);
                $reserved = app(CampaignRepository::class)->reserveExistingCommunity(
                    (int) $row['campaign_id'],
                    (int) $row['user_id'],
                    (string) $row['community_jid']
                );
            } elseif ($row['kind'] === 'initial') {
                $reserved = app(CampaignRepository::class)->beginCommunityCreation(
                    (int) $row['campaign_id'],
                    (int) $row['user_id'],
                    (string) $snapshot['community_name'],
                    (string) $snapshot['community_description'],
                    substr(hash('sha256', $approvalId), 0, 32)
                );
            } else {
                $reserved = app(CampaignRepository::class)->reserveNextCommunity((int) $row['campaign_id'], (int) $row['user_id']);
            }
            $save = LegacyDb::connection()->prepare("UPDATE mcp_community_provision_requests SET reservation_json = :reservation, "
                . "status = 'running', updated_at = CURRENT_TIMESTAMP WHERE approval_id = :id AND reservation_json IS NULL");
            $save->execute(['reservation' => json_encode($reserved, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'id' => $approvalId]);
            if ($save->rowCount() !== 1) {
                return self::result(self::byApproval($approvalId));
            }
        }
        if ($row['kind'] === 'import') {
            $outcome = ($importWorkflow ?? CampaignCommunityImportWorkflow::production())->execute(
                $reserved,
                (int) $row['campaign_id'],
                (int) $row['user_id']
            );
        } else {
            $workflow = $creationWorkflow ?? CampaignCommunityCreationWorkflow::production();
            $operationId = (int) ($row['workflow_operation_id'] ?? 0);
            if ($operationId < 1) {
                $snapshot = json_decode((string) $row['snapshot_json'], true, 32, JSON_THROW_ON_ERROR);
                $payload = is_array($reserved['creation_payload'] ?? null) ? $reserved['creation_payload']
                    : self::creationPayload($snapshot, $reserved, (string) $row['kind']);
                $operationId = $workflow->begin(
                    (int) $row['campaign_id'],
                    (int) $row['user_id'],
                    (string) $row['kind'],
                    $reserved,
                    $payload
                );
                LegacyDb::connection()->prepare('UPDATE mcp_community_provision_requests SET workflow_operation_id = :operation_id, '
                    . 'updated_at = CURRENT_TIMESTAMP WHERE approval_id = :id AND workflow_operation_id IS NULL')
                    ->execute(['operation_id' => $operationId, 'id' => $approvalId]);
            }
            $outcome = $workflow->execute($operationId, (int) $row['campaign_id'], (int) $row['user_id']);
        }
        if ($outcome['status'] === 'completed') {
            $pdo = LegacyDb::connection();
            LegacyDb::begin();
            try {
                $lock = $pdo->prepare('SELECT status FROM mcp_community_provision_requests WHERE approval_id = :id'
                    . (LegacyDb::supportsForUpdate() ? ' FOR UPDATE' : ''));
                $lock->execute(['id' => $approvalId]);
                if ($lock->fetchColumn() !== 'completed') {
                    self::setStatus($approvalId, 'completed', true);
                    app(AuditLogger::class)->recordStrict('mcp_community_provision_completed', (int) $row['user_id'], [
                        'client_id' => (int) $row['client_id'], 'resource_type' => 'campaign',
                        'resource_id' => (int) $row['campaign_id'],
                        'mcp_tool' => $row['kind'] === 'import' ? 'grupizo_community_import' : 'grupizo_community_create',
                        'mcp_grant_id' => (int) $row['authorization_id'],
                        'mcp_approval_hash' => hash('sha256', $approvalId)]);
                }
                LegacyDb::commit();
            } catch (Throwable $error) {
                if ($pdo->inTransaction()) {
                    LegacyDb::rollBack();
                }
                throw $error;
            }
        } else {
            self::setStatus($approvalId, 'pending_confirmation', false);
        }
        return self::result(self::byApproval($approvalId));
    }

    /** @return array<string,mixed> */
    private function snapshot(int $clientId, int $campaignId, string $scope): array
    {
        $this->context->requireClient($clientId, $scope);
        $campaign = app(CampaignRepository::class)->forUser($campaignId, $this->context->userId());
        if (!is_array($campaign) || (int) $campaign['client_id'] !== $clientId
            || ((string) $campaign['structure_type'] !== 'community'
                && !in_array((string) $campaign['status'], ['draft', 'failed'], true))
            || trim((string) $campaign['community_name']) === '') {
            throw new DomainException('Modelo de Comunidade ou campanha não autorizado.');
        }
        $plan = LegacyDb::connection()->prepare('SELECT plan_code FROM users WHERE id = :id');
        $plan->execute(['id' => $this->context->userId()]);
        if (!InstallationPolicy::allows('mcp')) {
            throw new DomainException('A criação e importação de Comunidades exigem o plano Plus.');
        }
        $account = app(WhatsAppAccountRepository::class)->findOwnedByConnectionId(
            rtrim((string) $campaign['whatsapp_connection_id']),
            $this->context->userId()
        );
        if (!is_array($account) || (int) $account['client_id'] !== $clientId
            || (string) $account['connection_status'] !== 'connected') {
            throw new DomainException('Conexão da campanha indisponível.');
        }
        return ['status' => (string) $campaign['status'], 'community_jid' => (string) ($campaign['community_jid'] ?? ''),
            'connection_id' => rtrim((string) $campaign['whatsapp_connection_id']),
            'whatsapp_account_id' => (int) $campaign['whatsapp_account_id'],
            'community_name' => trim((string) $campaign['community_name']),
            'community_description' => trim((string) ($campaign['community_description'] ?? '')),
            'community_image_path' => is_string($campaign['community_image_path'] ?? null)
                ? $campaign['community_image_path'] : null,
            'community_settings' => is_string($campaign['community_settings'] ?? null)
                ? $campaign['community_settings'] : '',
            'community_template_revision' => (int) ($campaign['community_template_revision'] ?? 0)];
    }

    /**
     * @param array<string,mixed> $snapshot
     * @param array<mixed> $reserved
     * @return array<mixed>
     */
    private static function creationPayload(array $snapshot, array $reserved, string $kind): array
    {
        $settings = json_decode((string) $snapshot['community_settings'], true);
        $settings = is_array($settings) ? $settings : [];
        return ['communityName' => $kind === 'initial'
                ? $snapshot['community_name'] . ' #1' : (string) $reserved['community_name'],
            'communityDescription' => (string) $snapshot['community_description'],
            'picturePath' => $snapshot['community_image_path'],
            'generalChatEnabled' => ($settings['generalChatEnabled'] ?? false) === true,
            'settings' => ['announce' => true, 'locked' => ($settings['locked'] ?? true) === true,
                'memberAddMode' => ($settings['memberAddMode'] ?? '') === 'all_member_add' ? 'all_member_add' : 'admin_add',
                'joinApproval' => ($settings['joinApproval'] ?? '') === 'off' ? 'off' : 'on',
                'generalChatEnabled' => ($settings['generalChatEnabled'] ?? false) === true,
                'groupCreationMode' => ($settings['groupCreationMode'] ?? '') === 'anyone' ? 'anyone' : 'admins']];
    }

    private function requireAvailable(string $connectionId, string $communityJid): void
    {
        $available = $this->availableCommunities !== null
            ? ($this->availableCommunities)($connectionId)
            : app(WhatsAppConnector::class)->availableCommunities($connectionId);
        if (!is_array($available)) {
            throw new DomainException('Catálogo do WhatsApp indisponível.');
        }
        foreach ($available as $item) {
            if (is_array($item) && ($item['communityId'] ?? null) === $communityJid) {
                return;
            }
        }
        throw new DomainException('Comunidade não disponível na conexão autorizada.');
    }

    private static function creationKeyIs(int $campaignId, string $approvalId): bool
    {
        $query = LegacyDb::connection()->prepare('SELECT creation_key FROM campaigns WHERE id = :id');
        $query->execute(['id' => $campaignId]);
        $key = $query->fetchColumn();
        return is_string($key) && hash_equals($key, substr(hash('sha256', $approvalId), 0, 32));
    }

    /**
     * @param array<string,mixed> $snapshot
     * @return array<mixed>
     */
    private static function parameters(int $campaignId, string $kind, ?string $jid, array $snapshot): array
    {
        return ['campaignId' => $campaignId, 'kind' => $kind, 'communityJid' => $jid, 'expectedState' => $snapshot];
    }

    /**
     * @param array<string,mixed> $snapshot
     * @return array<mixed>
     */
    private static function validateSnapshot(array $snapshot): array
    {
        $required = ['status', 'community_jid', 'connection_id', 'whatsapp_account_id', 'community_name',
            'community_description', 'community_image_path', 'community_settings', 'community_template_revision'];
        if (array_keys($snapshot) !== $required || !is_int($snapshot['whatsapp_account_id'])
            || !is_int($snapshot['community_template_revision']) || $snapshot['whatsapp_account_id'] < 1
            || !is_string($snapshot['status']) || !is_string($snapshot['community_jid'])
            || !is_string($snapshot['connection_id']) || !is_string($snapshot['community_name'])
            || !is_string($snapshot['community_description']) || !is_string($snapshot['community_settings'])
            || !($snapshot['community_image_path'] === null || is_string($snapshot['community_image_path']))) {
            throw new InvalidArgumentException('Estado esperado da campanha inválido.');
        }
        return $snapshot;
    }

    private static function scope(string $kind): string
    {
        return $kind === 'import' ? McpScopes::IMPORT_COMMUNITIES : McpScopes::CREATE_COMMUNITIES;
    }

    private static function setStatus(string $approvalId, string $status, bool $release): void
    {
        LegacyDb::connection()->prepare('UPDATE mcp_community_provision_requests SET status = :status, '
            . "active_campaign_id = :active_campaign_id, updated_at = CURRENT_TIMESTAMP WHERE approval_id = :id "
            . "AND status NOT IN ('completed','rejected')")
            ->execute(['status' => $status, 'active_campaign_id' => $release ? null : self::byApproval($approvalId)['campaign_id'],
                'id' => $approvalId]);
    }

    /** @return array<string,mixed>|false */
    private static function byApproval(string $approvalId): array|false
    {
        if (preg_match('/^[a-f0-9]{48}$/D', $approvalId) !== 1) {
            throw new InvalidArgumentException('Aprovação inválida.');
        }
        $query = LegacyDb::connection()->prepare('SELECT * FROM mcp_community_provision_requests WHERE approval_id = :id');
        $query->execute(['id' => $approvalId]);
        return $query->fetch();
    }

    /**
     * @param array<string,mixed>|false $row
     * @return array<mixed>
     */
    private static function result(array|false $row): array
    {
        if (!is_array($row)) {
            throw new RuntimeException('Intenção de Comunidade indisponível.');
        }
        $progress = null;
        if ($row['workflow_operation_id'] !== null) {
            $query = LegacyDb::connection()->prepare('SELECT progress FROM campaign_community_creation_operations WHERE id = :id AND campaign_id = :campaign_id');
            $query->execute(['id' => $row['workflow_operation_id'], 'campaign_id' => $row['campaign_id']]);
            $stage = $query->fetchColumn();
            $progress = is_string($stage) ? $stage : null;
        } elseif ($row['kind'] === 'import' && is_string($row['reservation_json'])) {
            $reserved = json_decode($row['reservation_json'], true);
            if (is_array($reserved) && is_int($reserved['instance_id'] ?? null)) {
                $query = LegacyDb::connection()->prepare('SELECT import_progress FROM campaign_community_instances WHERE id = :id AND campaign_id = :campaign_id');
                $query->execute(['id' => $reserved['instance_id'], 'campaign_id' => $row['campaign_id']]);
                $stage = $query->fetchColumn();
                $progress = is_string($stage) ? $stage : null;
            }
        }
        return ['approval_id' => (string) $row['approval_id'], 'campaign_id' => (int) $row['campaign_id'],
            'operation_kind' => (string) $row['kind'], 'status' => (string) $row['status'],
            'workflow_operation_id' => $row['workflow_operation_id'] === null ? null : (int) $row['workflow_operation_id'],
            'progress' => $progress,
            ...($progress === 'retired_uncertain' ? ['original_result' => 'uncertain','automatic_retry_allowed' => false,'administratively_closed' => true] : [])];
    }
}
