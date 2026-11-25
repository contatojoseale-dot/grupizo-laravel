<?php

declare(strict_types=1);

namespace App\Domain\Mcp;

use App\Domain\Accounts\InstallationPolicy;
use App\Domain\Campaigns\CampaignGroupProvisionWorkflow;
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

/** MCP approval adapter for the panel's durable ordinary-group workflow. */
final class McpGroupProvisionTools
{
    public function __construct(private McpTokenContext $context, private ?Closure $availableGroups = null)
    {
    }

    /** @return array<mixed> */
    public function createPrepare(
        int $clientId,
        int $campaignId,
        string $name,
        string $description,
        string $accessMode,
        bool $adminOnly,
        int $capacity,
        string $idempotencyKey
    ): array {
        self::validateModel($name, $description, $accessMode, $capacity);
        $snapshot = $this->snapshot($clientId, $campaignId, McpScopes::CREATE_GROUPS);
        if (!in_array($snapshot['status'], ['draft', 'failed'], true) || $snapshot['community_jid'] !== '') {
            throw new DomainException('A criação do grupo de entrada exige campanha em rascunho, sem Comunidade.');
        }
        $model = ['name' => $name, 'description' => $description, 'access_mode' => $accessMode,
            'admin_only' => $adminOnly, 'capacity' => $capacity];
        $params = self::parameters($campaignId, 'create', null, $snapshot, $model);
        return [...app(McpApprovals::class)->prepare(
            $this->context,
            $clientId,
            McpScopes::CREATE_GROUPS,
            'grupizo_group_create',
            $params,
            ['action_key' => 'group_create', 'resource' => 'Campanha #' . $campaignId . ' · ' . $name
                . ' · conexão ' . $snapshot['connection_id'], 'new_state' => $name],
            $idempotencyKey
        ),
            'expected_state' => $snapshot, 'model' => $model];
    }

    /** @return array<mixed> */
    public function importPrepare(int $clientId, int $campaignId, string $groupJid, string $idempotencyKey): array
    {
        self::validateJid($groupJid);
        $snapshot = $this->snapshot($clientId, $campaignId, McpScopes::IMPORT_GROUPS);
        if ($snapshot['status'] !== 'active' || $snapshot['structure_type'] !== 'group'
            || $snapshot['community_jid'] !== '') {
            throw new DomainException('Campanha de grupos não está ativa.');
        }
        $this->requireAvailable($snapshot['connection_id'], $groupJid);
        $params = self::parameters($campaignId, 'import', $groupJid, $snapshot, null);
        return [...app(McpApprovals::class)->prepare(
            $this->context,
            $clientId,
            McpScopes::IMPORT_GROUPS,
            'grupizo_group_import',
            $params,
            ['action_key' => 'group_import', 'resource' => 'Campanha #' . $campaignId . ' · grupo '
                . $groupJid . ' · conexão ' . $snapshot['connection_id']],
            $idempotencyKey
        ),
            'expected_state' => $snapshot, 'group_jid' => $groupJid];
    }

    /**
     * @param array<mixed> $expectedState
     * @param array<mixed> $model
     * @return array<mixed>
     */
    public function create(int $clientId, int $campaignId, array $expectedState, array $model, string $approvalId): array
    {
        if (count($model) !== 5 || array_diff(array_keys($model), ['name','description','access_mode','admin_only','capacity']) !== []
            || !is_string($model['name'] ?? null) || !is_string($model['description'] ?? null)
            || !is_string($model['access_mode'] ?? null) || !is_int($model['capacity'] ?? null)) {
            throw new InvalidArgumentException('Modelo do grupo inválido.');
        }
        self::validateModel(
            (string)($model['name'] ?? ''),
            (string)($model['description'] ?? ''),
            (string)($model['access_mode'] ?? ''),
            (int)($model['capacity'] ?? 0)
        );
        if (!is_bool($model['admin_only'] ?? null)) {
            throw new InvalidArgumentException('Modelo do grupo inválido.');
        }
        $model = ['name' => $model['name'], 'description' => $model['description'],
            'access_mode' => $model['access_mode'], 'admin_only' => $model['admin_only'],
            'capacity' => $model['capacity']];
        return $this->request($clientId, $campaignId, 'create', null, $expectedState, $model, $approvalId);
    }

    /**
     * @param array<mixed> $expectedState
     * @return array<mixed>
     */
    public function import(int $clientId, int $campaignId, string $groupJid, array $expectedState, string $approvalId): array
    {
        self::validateJid($groupJid);
        return $this->request($clientId, $campaignId, 'import', $groupJid, $expectedState, null, $approvalId);
    }

    /** @return array<mixed> */
    public function status(int $clientId, string $approvalId): array
    {
        $row = self::byApproval($approvalId);
        if (!is_array($row)) {
            throw new DomainException('Operação de grupo não encontrada.');
        }
        $this->context->requireClient($clientId, self::scope($row['kind']));
        if ((int)$row['client_id'] !== $clientId || (int)$row['user_id'] !== $this->context->userId()
            || (int)$row['authorization_id'] !== $this->context->authorizationId()) {
            throw new DomainException('Operação de grupo não autorizada.');
        }
        return self::result($row);
    }

    /**
     * @param array<mixed> $expectedState
     * @param null|array<mixed> $model
     * @return array<mixed>
     */
    private function request(
        int $clientId,
        int $campaignId,
        string $kind,
        ?string $groupJid,
        array $expectedState,
        ?array $model,
        string $approvalId
    ): array {
        $scope = self::scope($kind);
        $this->context->requireClient($clientId, $scope);
        $snapshot = self::validatedSnapshot($expectedState);
        $params = self::parameters($campaignId, $kind, $groupJid, $snapshot, $model);
        $hash = hash('sha256', json_encode($params, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        $prior = self::byApproval($approvalId);
        if (is_array($prior)) {
            if ((int)$prior['authorization_id'] !== $this->context->authorizationId()
                || (int)$prior['user_id'] !== $this->context->userId() || (int)$prior['client_id'] !== $clientId
                || (int)$prior['campaign_id'] !== $campaignId || !hash_equals((string)$prior['params_sha256'], $hash)) {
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
                $kind === 'create' ? 'grupizo_group_create' : 'grupizo_group_import',
                $params
            );
            if ($this->snapshot($clientId, $campaignId, $scope) !== $snapshot) {
                throw new DomainException('A campanha mudou após a aprovação. Prepare novamente.');
            }
            $key = self::operationKey($approvalId);
            $pdo->prepare('INSERT INTO mcp_group_provision_requests '
                . '(approval_id,authorization_id,user_id,client_id,campaign_id,active_campaign_id,kind,group_jid,operation_key,snapshot_json,params_json,params_sha256) '
                . 'VALUES (?,?,?,?,?,?,?,?,?,?,?,?)')->execute([$approvalId,$this->context->authorizationId(),
                    $this->context->userId(),$clientId,$campaignId,$campaignId,$kind,$groupJid,$key,
                    json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                    json_encode($params, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),$hash]);
            app(AuditLogger::class)->recordStrict('mcp_group_provision_requested', $this->context->userId(), [
                'client_id' => $clientId,'resource_type' => 'campaign','resource_id' => $campaignId,
                'mcp_tool' => $kind === 'create' ? 'grupizo_group_create' : 'grupizo_group_import',
                'mcp_grant_id' => $this->context->authorizationId(),
                'mcp_approval_hash' => hash('sha256', $approvalId)]);
            LegacyDb::commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                LegacyDb::rollBack();
            } throw $error;
        }
        app(WorkerRuntime::class)->signal('mcp-write', $approvalId);
        return self::result(self::byApproval($approvalId));
    }

    /** @return array<mixed> */
    public static function pending(int $limit = 20): array
    {
        $q = LegacyDb::connection()->query("SELECT approval_id FROM mcp_group_provision_requests WHERE status IN ('queued','running','pending_confirmation') ORDER BY created_at,approval_id LIMIT " . max(1, min(100, $limit)));
        return array_map('strval', $q->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * Only reserves/observes. The shared group worker owns every external step.
     * @return array<mixed>
     */
    public static function processOne(string $approvalId, ?Closure $availableGroups = null): array
    {
        if (PHP_SAPI !== 'cli') {
            throw new LogicException('Grupo externo exige worker.');
        }
        $row = self::byApproval($approvalId);
        if (!is_array($row)) {
            throw new DomainException('Operação de grupo não encontrada.');
        }
        if (in_array($row['status'], ['completed','rejected'], true)) {
            return self::result($row);
        }
        $key = (string)$row['operation_key'];
        $operation = CampaignGroupProvisionWorkflow::row($key);
        $allowed = self::allowsMutationForKey($key);
        if (!$allowed && !is_array($operation)) {
            return self::result($row);
        }
        if (!is_array($operation)) {
            $context = new McpTokenContext(
                (int)$row['user_id'],
                (int)$row['authorization_id'],
                new McpAuthorizationRepository(LegacyDb::connection())
            );
            $tools = new self($context, $availableGroups);
            $snapshot = json_decode((string)$row['snapshot_json'], true, 32, JSON_THROW_ON_ERROR);
            if ($tools->snapshot((int)$row['client_id'], (int)$row['campaign_id'], self::scope($row['kind'])) !== $snapshot) {
                // Another worker can reserve this exact operation after our first read.
                // Reservation changes the campaign snapshot; it is not a competing edit.
                $operation = CampaignGroupProvisionWorkflow::row($key);
                if (!is_array($operation)) {
                    self::setStatus($approvalId, 'rejected');
                    return self::result(self::byApproval($approvalId));
                }
            }
            if (!is_array($operation)) {
                if ($row['kind'] === 'import') {
                    $tools->requireAvailable((string)$snapshot['connection_id'], (string)$row['group_jid']);
                    app(CampaignRepository::class)->reserveExistingGroup(
                        (int)$row['campaign_id'],
                        (int)$row['user_id'],
                        (string)$row['group_jid'],
                        $key
                    );
                } else {
                    $params = json_decode((string)$row['params_json'], true, 32, JSON_THROW_ON_ERROR);
                    $model = $params['model'];
                    app(CampaignRepository::class)->beginInitialGroupCreation((int)$row['campaign_id'], (int)$row['user_id'], [
                        'group_name' => $model['name'],'group_description' => $model['description'],
                        'access_mode' => $model['access_mode'],'admin_only' => $model['admin_only'],
                        'group_capacity' => $model['capacity'],'group_image_path' => $snapshot['group_image_path']], $key);
                }
                $operation = CampaignGroupProvisionWorkflow::row($key);
            }
        }
        if (!is_array($operation) || (int)$operation['user_id'] !== (int)$row['user_id']
            || (int)$operation['campaign_id'] !== (int)$row['campaign_id']) {
            throw new DomainException('Reserva de grupo não corresponde à aprovação.');
        }
        if ($operation['status'] === 'completed') {
            $pdo = LegacyDb::connection();
            LegacyDb::begin();
            try {
                $q = $pdo->prepare("UPDATE mcp_group_provision_requests SET status='completed',active_campaign_id=NULL,updated_at=CURRENT_TIMESTAMP WHERE approval_id=? AND status<>'completed'");
                $q->execute([$approvalId]);
                if ($q->rowCount() === 1) {
                    app(AuditLogger::class)->recordStrict('mcp_group_provision_completed', (int)$row['user_id'], [
                        'client_id' => (int)$row['client_id'],'resource_type' => 'campaign','resource_id' => (int)$row['campaign_id'],
                        'mcp_tool' => $row['kind'] === 'create' ? 'grupizo_group_create' : 'grupizo_group_import',
                        'mcp_grant_id' => (int)$row['authorization_id'],'mcp_approval_hash' => hash('sha256', $approvalId)]);
                }
                LegacyDb::commit();
            } catch (Throwable $error) {
                if ($pdo->inTransaction()) {
                    LegacyDb::rollBack();
                }throw $error;
            }
        } else {
            self::setStatus($approvalId, in_array($operation['status'], ['external_uncertain','provisioning_uncertain'], true)
                ? 'pending_confirmation' : 'running');
        }
        return self::result(self::byApproval($approvalId));
    }

    /** Called by both the PHP worker and signed connector guard. No mutation occurs here. */
    public static function allowsMutationForKey(string $key): bool
    {
        $q = LegacyDb::connection()->prepare('SELECT authorization_id,user_id,client_id,kind,status FROM mcp_group_provision_requests WHERE operation_key=?');
        $q->execute([$key]);
        $row = $q->fetch();
        if (!is_array($row)) {
            return true;
        } // Panel reservation; never an MCP grant.
        if (!in_array($row['status'], ['queued','running','pending_confirmation'], true)) {
            return false;
        }
        try {
            (new McpTokenContext(
                (int)$row['user_id'],
                (int)$row['authorization_id'],
                new McpAuthorizationRepository(LegacyDb::connection())
            ))
                ->requireClient((int)$row['client_id'], self::scope((string)$row['kind']));
            return true;
        } catch (DomainException) {
            return false;
        }
    }

    /** @return array<mixed> */
    private function snapshot(int $clientId, int $campaignId, string $scope): array
    {
        $this->context->requireClient($clientId, $scope);
        $campaign = app(CampaignRepository::class)->forUser($campaignId, $this->context->userId());
        if (!is_array($campaign) || (int)$campaign['client_id'] !== $clientId) {
            throw new DomainException('Campanha não autorizada.');
        }
        $plan = LegacyDb::connection()->prepare('SELECT plan_code FROM users WHERE id=?');
        $plan->execute([$this->context->userId()]);
        if (!InstallationPolicy::allows('mcp')) {
            throw new DomainException('Grupos exigem plano Plus.');
        }
        $connection = rtrim((string)$campaign['whatsapp_connection_id']);
        $account = app(WhatsAppAccountRepository::class)->findOwnedByConnectionId($connection, $this->context->userId());
        if (!is_array($account) || (int)$account['client_id'] !== $clientId || $account['connection_status'] !== 'connected') {
            throw new DomainException('Conexão da campanha indisponível.');
        }
        return ['status' => (string)$campaign['status'],'structure_type' => (string)$campaign['structure_type'],
            'community_jid' => (string)($campaign['community_jid'] ?? ''),'connection_id' => $connection,
            'whatsapp_account_id' => (int)$campaign['whatsapp_account_id'],
            'group_name' => (string)($campaign['group_name'] ?? ''),'group_description' => (string)($campaign['group_description'] ?? ''),
            'group_image_path' => is_string($campaign['group_image_path'] ?? null) ? $campaign['group_image_path'] : null,
            'group_capacity' => (int)($campaign['group_capacity'] ?? 0),
            'group_access_mode' => (string)($campaign['group_access_mode'] ?? ''),
            'group_admin_only' => (bool)($campaign['group_admin_only'] ?? false)];
    }

    private function requireAvailable(string $connection, string $jid): void
    {
        $groups = $this->availableGroups !== null ? ($this->availableGroups)($connection) : app(WhatsAppConnector::class)->availableGroups($connection);
        if (!is_array($groups)) {
            throw new DomainException('Catálogo do WhatsApp indisponível.');
        }
        foreach ($groups as $group) {
            if (is_array($group) && ($group['groupId'] ?? null) === $jid) {
                return;
            }
        }
        throw new DomainException('Grupo não disponível nesta conexão.');
    }

    private static function validateModel(string $name, string $description, string $accessMode, int $capacity): void
    {
        if (mb_strlen($name) < 2 || mb_strlen($name) > 120 || preg_match('/[\p{C}]/u', $name) === 1
            || mb_strlen($description) > 1000 || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', $description) === 1
            || !in_array($accessMode, ['private','open'], true) || $capacity < 10 || $capacity > 1000) {
            throw new InvalidArgumentException('Nome, descrição ou configuração de grupo inválidos.');
        }
    }

    private static function validateJid(string $jid): void
    {
        if (preg_match('/^[0-9-]{8,96}@g\.us$/D', $jid) !== 1) {
            throw new InvalidArgumentException('Grupo inválido.');
        }
    }
    private static function scope(string $kind): string
    {
        return $kind === 'import' ? McpScopes::IMPORT_GROUPS : McpScopes::CREATE_GROUPS;
    }
    private static function operationKey(string $approvalId): string
    {
        return substr(hash('sha256', 'mcp-group:'.$approvalId), 0, 32);
    }
    /**
     * @param null|array<mixed> $model
     * @param array<mixed> $snapshot
     * @return array<mixed>
     */
    private static function parameters(int $campaignId, string $kind, ?string $jid, array $snapshot, ?array $model): array
    {
        return ['campaignId' => $campaignId,'kind' => $kind,'groupJid' => $jid,'expectedState' => $snapshot,'model' => $model];
    }
    /**
     * @param array<mixed> $snapshot
     * @return array<mixed>
     */
    private static function validatedSnapshot(array $snapshot): array
    {
        $keys = ['status','structure_type','community_jid','connection_id','whatsapp_account_id','group_name',
            'group_description','group_image_path','group_capacity','group_access_mode','group_admin_only'];
        if (array_keys($snapshot) !== $keys || !is_int($snapshot['whatsapp_account_id']) || !is_int($snapshot['group_capacity'])
            || !is_bool($snapshot['group_admin_only']) || !is_string($snapshot['status']) || !is_string($snapshot['connection_id'])
            || !is_string($snapshot['community_jid']) || !is_string($snapshot['group_name'])
            || !is_string($snapshot['group_description']) || !is_string($snapshot['structure_type'])
            || !is_string($snapshot['group_access_mode'])
            || !($snapshot['group_image_path'] === null || is_string($snapshot['group_image_path']))) {
            throw new InvalidArgumentException('Estado esperado inválido.');
        }
        return $snapshot;
    }
    /** @return array<mixed>|false */
    private static function byApproval(string $id): array|false
    {
        if (preg_match('/^[a-f0-9]{48}$/D', $id) !== 1) {
            throw new InvalidArgumentException('Aprovação inválida.');
        }
        $q = LegacyDb::connection()->prepare('SELECT * FROM mcp_group_provision_requests WHERE approval_id=?');
        $q->execute([$id]);
        return $q->fetch();
    }
    private static function setStatus(string $id, string $status): void
    {
        LegacyDb::connection()->prepare("UPDATE mcp_group_provision_requests SET status=?,active_campaign_id=CASE WHEN ?='rejected' THEN NULL ELSE active_campaign_id END,updated_at=CURRENT_TIMESTAMP WHERE approval_id=? AND status NOT IN ('completed','rejected')")
            ->execute([$status,$status,$id]);
    }
    /**
     * @param array<mixed>|false $row
     * @return array<mixed>
     */
    private static function result(array|false $row): array
    {
        if (!is_array($row)) {
            throw new RuntimeException('Intenção de grupo indisponível.');
        }
        $operation = CampaignGroupProvisionWorkflow::row((string)$row['operation_key']);
        return ['approval_id' => (string)$row['approval_id'],'campaign_id' => (int)$row['campaign_id'],
            'operation_kind' => (string)$row['kind'],'status' => (string)$row['status'],
            'progress' => is_array($operation) ? (string)$operation['status'] : 'not_reserved',
            'group_jid' => is_array($operation) && $operation['status'] === 'completed' ? $operation['external_group_jid'] : null];
    }
}
