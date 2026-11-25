<?php

declare(strict_types=1);

namespace App\Domain\Mcp;

use App\Domain\Campaigns\CampaignGroupProvisionWorkflow;
use App\Domain\Campaigns\CampaignModelWorkflow;
use App\Domain\Campaigns\WelcomeConfigurationGate;
use App\Domain\Groups\GroupRepository;
use App\Domain\Media\ManagedMedia;
use App\Domain\Security\AuditLogger;
use App\Domain\WhatsApp\WhatsAppConnector;
use App\Domain\Workers\WorkerRuntime;
use App\Support\LegacyDb;
use Closure;
use DomainException;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use LogicException;
use PDO;
use RuntimeException;
use Throwable;
use finfo;

/** One-shot photo upload through the panel's managed storage and existing connector. */
final class McpGroupPhotoTools
{
    private Closure $entities;
    private Closure $updateGroup;
    private Closure $updateCommunity;
    private Closure $operationStatus;

    public function __construct(
        private McpTokenContext $context,
        ?Closure $entities = null,
        ?Closure $updateGroup = null,
        ?Closure $updateCommunity = null,
        ?Closure $operationStatus = null
    ) {
        $this->entities = $entities ?? static fn (string $connectionId): ?array =>
            app(WhatsAppConnector::class)->availableGroupEntities($connectionId);
        $upload = static fn (array $row): ?array => app(WhatsAppConnector::class)->updateEntityPhoto(
            (string) $row['connection_id'],
            (string) $row['entity_jid'],
            (string) $row['entity_type'],
            (string) $row['image_path'],
            (string) $row['image_sha256'],
            (string) $row['approval_id']
        );
        $this->updateGroup = $updateGroup ?? $upload;
        $this->updateCommunity = $updateCommunity ?? $upload;
        $this->operationStatus = $operationStatus ?? static fn (array $row): ?array =>
            app(WhatsAppConnector::class)->entityPhotoStatus((string) $row['connection_id'], (string) $row['approval_id']);
    }

    /**
     * Validates but never stores or uploads.
     * @return array<mixed>
     */
    public function prepare(int $clientId, int $catalogId, string $imageBase64, string $idempotencyKey): array
    {
        $this->context->requireClient($clientId, McpScopes::EDIT_GROUP_PHOTO);
        $group = $this->owned($clientId, $catalogId);
        $bytes = self::decodeImage($imageBase64);
        $expected = self::snapshot($group);
        $params = self::parameters($catalogId, $expected, hash('sha256', $bytes));
        $approval = app(McpApprovals::class)->prepare(
            $this->context,
            $clientId,
            McpScopes::EDIT_GROUP_PHOTO,
            'grupizo_group_photo_update',
            $params,
            ['action_key' => 'group_photo_update', 'resource' => $group['group_name'] . ' · #' . $catalogId,
                'current_state' => $expected['picture_url'] === null ? 'Sem foto' : 'Foto existente',
                'new_state' => 'Substituir foto'],
            $idempotencyKey,
            ['imageBase64' => $imageBase64]
        );
        return [...$approval, 'expected_state' => $expected, 'image_sha256' => $params['image_sha256']];
    }

    /**
     * Consumes approval and stages a private image; only the CLI worker invokes WhatsApp.
     * @param array<mixed> $expectedState
     * @return array<mixed>
     */
    public function update(
        int $clientId,
        int $catalogId,
        array $expectedState,
        string $imageBase64,
        string $approvalId
    ): array {
        $this->context->requireClient($clientId, McpScopes::EDIT_GROUP_PHOTO);
        $expected = self::validateSnapshot($expectedState);
        $bytes = self::decodeImage($imageBase64);
        $params = self::parameters($catalogId, $expected, hash('sha256', $bytes));
        $prior = self::byApproval($approvalId);
        if (is_array($prior)) {
            $this->assertOwnedIntent($prior, $clientId, $catalogId, $params['image_sha256']);
            if (self::snapshotFromRow($prior) !== $expected) {
                throw new DomainException('Aprovação utilizada com outro estado do grupo.');
            }
            return self::result($prior);
        }
        $group = $this->owned($clientId, $catalogId);
        if (self::snapshot($group) !== $expected) {
            throw new DomainException('Grupo ou comunidade mudou após aprovação. Prepare novamente.');
        }
        $directory = $expected['entity_type'] === 'community'
            ? 'campaign-community-uploads' : 'campaign-group-uploads';
        $path = app(ManagedMedia::class)->stageImageBytes($bytes, $directory);
        $pdo = LegacyDb::connection();
        try {
            LegacyDb::begin();
            app(McpApprovals::class)->consume(
                $this->context,
                $approvalId,
                $clientId,
                McpScopes::EDIT_GROUP_PHOTO,
                'grupizo_group_photo_update',
                $params
            );
            $locked = $pdo->prepare('SELECT id FROM whatsapp_group_catalog WHERE id = :id'
                . (LegacyDb::supportsForUpdate() ? ' FOR UPDATE' : ''));
            $locked->execute(['id' => $catalogId]);
            if ($locked->fetchColumn() === false || self::snapshot($this->owned($clientId, $catalogId)) !== $expected
                || McpGroupMetadataTools::hasBlockingIntent($catalogId)) {
                throw new DomainException('Grupo ou comunidade possui alteração concorrente.');
            }
            $insert = $pdo->prepare('INSERT INTO mcp_group_photo_edits '
                . '(approval_id,authorization_id,user_id,client_id,catalog_id,active_catalog_id,connection_id,entity_jid,'
                . 'entity_type,expected_name,expected_description,expected_picture_url,image_sha256,image_path,active_entity_jid) '
                . 'VALUES (:approval_id,:authorization_id,:user_id,:client_id,:catalog_id,:active_catalog_id,:connection_id,'
                . ':entity_jid,:entity_type,:expected_name,:expected_description,:expected_picture_url,:image_sha256,:image_path,:active_entity_jid)');
            $insert->execute(['approval_id' => $approvalId, 'authorization_id' => $this->context->authorizationId(),
                'user_id' => $this->context->userId(), 'client_id' => $clientId, 'catalog_id' => $catalogId,
                'active_catalog_id' => $catalogId, 'connection_id' => $expected['connection_id'],
                'entity_jid' => $expected['entity_jid'], 'entity_type' => $expected['entity_type'],
                'expected_name' => $expected['name'], 'expected_description' => $expected['description'],
                'expected_picture_url' => $expected['picture_url'], 'image_sha256' => $params['image_sha256'],
                'image_path' => $path, 'active_entity_jid' => $expected['entity_jid']]);
            app(AuditLogger::class)->recordStrict('mcp_group_photo_requested', $this->context->userId(), [
                'client_id' => $clientId, 'resource_type' => $expected['entity_type'], 'resource_id' => $catalogId,
                'mcp_tool' => 'grupizo_group_photo_update', 'mcp_grant_id' => $this->context->authorizationId(),
                'mcp_approval_hash' => hash('sha256', $approvalId)]);
            LegacyDb::commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                LegacyDb::rollBack();
            }
            @unlink($path);
            throw $error;
        }
        app(WorkerRuntime::class)->signal('mcp-write', $approvalId);
        return self::result(self::byApproval($approvalId));
    }

    /**
     * GET-only status; an uncertain upload is never reissued.
     * @return array<mixed>
     */
    public function status(int $clientId, string $approvalId): array
    {
        $this->context->requireClient($clientId, McpScopes::EDIT_GROUP_PHOTO);
        $row = self::byApproval($approvalId);
        if (!is_array($row)) {
            throw new DomainException('Alteração de foto não encontrada.');
        }
        $this->assertOwnedIntent($row, $clientId, (int) $row['catalog_id'], (string) $row['image_sha256']);
        return $this->reconcile($row);
    }

    /**
     * Accept an unchanged visible baseline, not a claim about the old uncertain attempt.
     * @return array<mixed>
     */
    public function recoveryPrepare(int $clientId, string $operationId, string $idempotencyKey): array
    {
        $snapshot = $this->recoverySnapshot($clientId, $operationId);
        return [...app(McpApprovals::class)->prepare(
            $this->context,
            $clientId,
            McpScopes::EDIT_GROUP_PHOTO,
            'grupizo_group_photo_recover',
            ['operation_id' => $operationId,'snapshot' => $snapshot],
            ['resource' => 'Grupo #'.$snapshot['catalog_id'],'message' => 'Encerrar a tentativa incerta preservando a foto atual observada. Não faz upload. A tentativa original permanecerá incerta na auditoria; futuras alterações poderão prosseguir.'],
            $idempotencyKey
        ),
            'snapshot' => $snapshot];
    }

    /**
     * @param array<string,mixed> $snapshot
     * @return array<mixed>
     */
    public function recover(int $clientId, string $operationId, array $snapshot, string $approvalId): array
    {
        $this->context->requireClient($clientId, McpScopes::EDIT_GROUP_PHOTO);
        $params = ['operation_id' => $operationId,'snapshot' => $snapshot];
        $q = LegacyDb::connection()->prepare('SELECT status,params_sha256,authorization_id,user_id,client_id,tool_name FROM mcp_operation_approvals WHERE id=?');
        $q->execute([$approvalId]);
        $used = $q->fetch();
        $prior = self::byApproval($operationId);
        if (is_array($prior) && $prior['active_catalog_id'] === null && $prior['status'] === 'uncertain'
            && is_array($used) && $used['status'] === 'consumed' && (int)$used['authorization_id'] === $this->context->authorizationId()
            && (int)$used['user_id'] === $this->context->userId() && (int)$used['client_id'] === $clientId
            && $used['tool_name'] === 'grupizo_group_photo_recover'
            && hash_equals($used['params_sha256'], hash('sha256', json_encode($params, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)))) {
            return ['status' => 'recovery_closed','original_result' => 'uncertain','external_actions' => 0];
        }
        $fresh = $this->recoverySnapshot($clientId, $operationId);
        if (app(WelcomeConfigurationGate::class)->canonical($fresh) !== app(WelcomeConfigurationGate::class)->canonical($snapshot)) {
            throw new DomainException('A foto ou operação mudou desde a aprovação.');
        }
        $pdo = LegacyDb::connection();
        LegacyDb::begin();
        try {
            $q = $pdo->prepare('SELECT status,active_catalog_id,image_sha256 FROM mcp_group_photo_edits WHERE approval_id=?'.(LegacyDb::supportsForUpdate() ? ' FOR UPDATE' : ''));
            $q->execute([$operationId]);
            $row = $q->fetch();
            if (!is_array($row) || $row['status'] !== 'uncertain' || $row['active_catalog_id'] === null || $row['image_sha256'] !== $snapshot['image_sha256']) {
                throw new DomainException('Operação não disponível para recuperação.');
            }
            app(McpApprovals::class)->consume(
                $this->context,
                $approvalId,
                $clientId,
                McpScopes::EDIT_GROUP_PHOTO,
                'grupizo_group_photo_recover',
                ['operation_id' => $operationId,'snapshot' => $snapshot]
            );
            // Keep the original uncertain row and receipt, merely retire its operational reservation.
            $pdo->prepare('UPDATE mcp_group_photo_edits SET active_catalog_id=NULL,active_entity_jid=NULL,updated_at=CURRENT_TIMESTAMP WHERE approval_id=? AND status=?')->execute([$operationId,'uncertain']);
            app(AuditLogger::class)->recordStrict('mcp_group_photo_recovery_closed', $this->context->userId(), [
                'client_id' => $clientId,'resource_type' => 'group','resource_id' => $snapshot['catalog_id'],
                'mcp_approval_hash' => hash('sha256', $approvalId),'original_operation_hash' => hash('sha256', $operationId),
                'original_result' => 'uncertain','policy' => 'accept_unchanged_visible_baseline_no_upload']);
            LegacyDb::commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                LegacyDb::rollBack();
            }throw $e;
        }
        return ['status' => 'recovery_closed','original_result' => 'uncertain','external_actions' => 0];
    }

    /** @return array<mixed> */
    private function recoverySnapshot(int $clientId, string $id): array
    {
        $this->context->requireClient($clientId, McpScopes::EDIT_GROUP_PHOTO);
        $row = self::byApproval($id);
        if (!is_array($row) || (int)$row['client_id'] !== $clientId || (int)$row['user_id'] !== $this->context->userId()
            || $row['status'] !== 'uncertain' || $row['active_catalog_id'] === null || (bool)$row['external_acknowledged']) {
            throw new DomainException('Foto não admite recuperação conservadora.');
        }
        $remote = ($this->operationStatus)($row);
        $live = $this->live($row);
        if (!is_array($remote) || ($remote['status'] ?? '') !== 'uncertain'
            || ($remote['entityId'] ?? '') !== $row['entity_jid'] || ($remote['operationKey'] ?? '') !== $id
            || ($remote['imageSha256'] ?? '') !== $row['image_sha256'] || ($remote['operation']['stale'] ?? false) === true
            || !is_array($live) || $live['name'] !== $row['expected_name'] || $live['description'] !== $row['expected_description']
            || $live['picture_url'] !== $row['expected_picture_url']) {
            throw new DomainException('Recibo ou estado atual não permite encerrar a tentativa.');
        }
        return app(WelcomeConfigurationGate::class)->canonical(['catalog_id' => (int)$row['catalog_id'],'image_sha256' => $row['image_sha256'],
            'observed' => $live,'operation_id' => $id]);
    }

    /** @return list<string> */
    public static function pending(int $limit = 20): array
    {
        $query = LegacyDb::connection()->prepare("SELECT approval_id FROM mcp_group_photo_edits WHERE active_catalog_id IS NOT NULL AND status IN ('queued','dispatching','uncertain') ORDER BY created_at ASC LIMIT :limit");
        $query->bindValue('limit', max(1, min(100, $limit)), PDO::PARAM_INT);
        $query->execute();
        return array_map('strval', $query->fetchAll(PDO::FETCH_COLUMN));
    }

    /** Authenticated connector callback: recheck grant and kill switch at queue execution. */
    public static function dispatchAllowed(string $connection, string $approvalId): bool
    {
        $row = self::byApproval($approvalId);
        if (!is_array($row) || $row['status'] !== 'dispatching'
            || !hash_equals((string) $row['connection_id'], $connection)) {
            return false;
        }
        try {
            $context = new McpTokenContext(
                (int) $row['user_id'],
                (int) $row['authorization_id'],
                new McpAuthorizationRepository(LegacyDb::connection())
            );
            $context->requireClient((int) $row['client_id'], McpScopes::EDIT_GROUP_PHOTO);
            return true;
        } catch (DomainException) {
            return false;
        }
    }

    /**
     * Worker only: never retries a POST once dispatching was persisted.
     * @return array<mixed>
     */
    public static function processOne(
        string $approvalId,
        ?Closure $entities = null,
        ?Closure $updateGroup = null,
        ?Closure $updateCommunity = null,
        ?Closure $operationStatus = null
    ): array {
        if (PHP_SAPI !== 'cli') {
            throw new LogicException('Upload externo exige worker MCP.');
        }
        $row = self::byApproval($approvalId);
        if (!is_array($row)) {
            throw new DomainException('Alteração de foto não encontrada.');
        }
        $context = new McpTokenContext(
            (int) $row['user_id'],
            (int) $row['authorization_id'],
            new McpAuthorizationRepository(LegacyDb::connection())
        );
        $allowed = true;
        try {
            $context->requireClient((int) $row['client_id'], McpScopes::EDIT_GROUP_PHOTO);
        } catch (DomainException) {
            $allowed = false;
        }
        $tools = new self($context, $entities, $updateGroup, $updateCommunity, $operationStatus);
        if ($row['status'] === 'queued' && $allowed) {
            $group = app(GroupRepository::class)->findOwned((int) $row['catalog_id'], (int) $row['client_id'], (int) $row['user_id']);
            if (!is_array($group) || self::snapshot($group) !== self::snapshotFromRow($row)
                || McpGroupMetadataTools::hasBlockingIntent((int) $row['catalog_id'])) {
                self::setStatus($approvalId, 'rejected', true);
                return self::result(self::byApproval($approvalId));
            }
            $live = $tools->live($row);
            if (!is_array($live) || $live['name'] !== $row['expected_name']
                || $live['description'] !== $row['expected_description']
                || $live['picture_url'] !== $row['expected_picture_url']) {
                return self::result($row);
            }
            $claim = LegacyDb::connection()->prepare("UPDATE mcp_group_photo_edits SET status = 'dispatching', updated_at = CURRENT_TIMESTAMP WHERE approval_id = :id AND status = 'queued'");
            $directory = $row['entity_type'] === 'community' ? 'campaign-community-uploads' : 'campaign-group-uploads';
            $path = app(ManagedMedia::class)->resolveStoredPath((string) $row['image_path'], $directory);
            $hash = $path !== null ? hash_file('sha256', $path) : false;
            if (!is_string($hash) || !hash_equals((string) $row['image_sha256'], $hash)) {
                self::setStatus($approvalId, 'rejected', true);
                return self::result(self::byApproval($approvalId));
            }
            $claim->execute(['id' => $approvalId]);
            if ($claim->rowCount() !== 1) {
                return self::result(self::byApproval($approvalId));
            }
            $row = self::byApproval($approvalId);
            // Recheck the kill switch after claiming and immediately before the POST.
            try {
                $context->requireClient((int) $row['client_id'], McpScopes::EDIT_GROUP_PHOTO);
            } catch (DomainException) {
                self::setStatus($approvalId, 'queued', false);
                return self::result(self::byApproval($approvalId));
            }
            try {
                $response = $row['entity_type'] === 'community'
                    ? ($tools->updateCommunity)($row) : ($tools->updateGroup)($row);
                if (self::confirmed($row, $response)) {
                    LegacyDb::connection()->prepare('UPDATE mcp_group_photo_edits SET external_acknowledged = :ack, observed_picture_url = :url WHERE approval_id = :id')
                        ->execute(['url' => is_string($response['pictureUrl'] ?? null) ? $response['pictureUrl'] : null,
                            'ack' => 1, 'id' => $approvalId]);
                    return $tools->reconcile(self::byApproval($approvalId));
                }
            } catch (Throwable $error) {
                Log::warning('MCP photo upload uncertain: ' . $error::class);
            }
            self::setStatus($approvalId, 'uncertain', false);
            return self::result(self::byApproval($approvalId));
        }
        return $tools->reconcile($row);
    }

    /**
     * @param array<string,mixed> $row
     * @return array<mixed>
     */
    private function reconcile(array $row): array
    {
        if (in_array($row['status'], ['completed','rejected','queued'], true)) {
            return self::result($row);
        }
        if (!(bool) $row['external_acknowledged']) {
            try {
                $remote = ($this->operationStatus)($row);
            } catch (Throwable $error) {
                $remote = null;
            }
            if (is_array($remote) && ($remote['status'] ?? '') === 'rejected' && ($remote['phase'] ?? '') === 'preflight'
                && ($remote['entityId'] ?? '') === $row['entity_jid'] && ($remote['entityType'] ?? '') === $row['entity_type']
                && ($remote['operationKey'] ?? '') === $row['approval_id'] && ($remote['imageSha256'] ?? '') === $row['image_sha256']) {
                $pdo = LegacyDb::connection();
                LegacyDb::begin();
                try {
                    self::setStatus((string)$row['approval_id'], 'rejected', true);
                    app(AuditLogger::class)->recordStrict(
                        'mcp_group_photo_rejected_before_transport',
                        (int)$row['user_id'],
                        ['client_id' => (int)$row['client_id'],'resource_type' => 'group','resource_id' => (int)$row['catalog_id'],
                        'mcp_approval_hash' => hash('sha256', (string)$row['approval_id'])]
                    );
                    LegacyDb::commit();
                } catch (Throwable $error) {
                    if ($pdo->inTransaction()) {
                        LegacyDb::rollBack();
                    }throw $error;
                }
                return self::result(self::byApproval((string)$row['approval_id']));
            }
            if (self::confirmed($row, $remote)) {
                LegacyDb::connection()->prepare('UPDATE mcp_group_photo_edits SET external_acknowledged = :ack WHERE approval_id = :id')
                    ->execute(['ack' => 1, 'id' => $row['approval_id']]);
                $row['external_acknowledged'] = true;
            }
        }
        $live = $this->live($row);
        if (!is_array($live) || !is_string($live['picture_url']) || $live['picture_url'] === ''
            || $live['picture_url'] === $row['expected_picture_url']) {
            return self::result($row);
        }
        if (!(bool) $row['external_acknowledged']) {
            // A different administrator could have changed the photo. URL drift
            // alone cannot prove that our uncertain upload succeeded.
            LegacyDb::connection()->prepare('UPDATE mcp_group_photo_edits SET observed_picture_url = :url, status = :status, updated_at = CURRENT_TIMESTAMP WHERE approval_id = :id AND status IN (\'dispatching\',\'uncertain\')')
                ->execute(['url' => $live['picture_url'], 'status' => 'uncertain', 'id' => $row['approval_id']]);
            return self::result(self::byApproval((string) $row['approval_id']));
        }
        $pdo = LegacyDb::connection();
        LegacyDb::begin();
        try {
            $lock = $pdo->prepare('SELECT status FROM mcp_group_photo_edits WHERE approval_id = :id'
                . (LegacyDb::supportsForUpdate() ? ' FOR UPDATE' : ''));
            $lock->execute(['id' => $row['approval_id']]);
            if ($lock->fetchColumn() !== 'completed') {
                app(GroupRepository::class)->updatePhotoSnapshot(
                    (int) $row['catalog_id'],
                    (int) $row['client_id'],
                    (int) $row['user_id'],
                    $live['picture_url']
                );
                self::setStatus((string) $row['approval_id'], 'completed', true, $live['picture_url']);
                app(AuditLogger::class)->recordStrict('mcp_group_photo_updated', (int) $row['user_id'], [
                    'client_id' => (int) $row['client_id'], 'resource_type' => (string) $row['entity_type'],
                    'resource_id' => (int) $row['catalog_id'], 'mcp_tool' => 'grupizo_group_photo_update',
                    'mcp_grant_id' => (int) $row['authorization_id'],
                    'mcp_approval_hash' => hash('sha256', (string) $row['approval_id'])]);
            }
            LegacyDb::commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                LegacyDb::rollBack();
            }
            throw $error;
        }
        return self::result(self::byApproval((string) $row['approval_id']));
    }

    /**
     * @param array<string,mixed> $row
     * @return null|array<mixed>
     */
    private function live(array $row): ?array
    {
        try {
            $available = ($this->entities)((string) $row['connection_id']);
        } catch (Throwable $error) {
            Log::warning('MCP photo status unavailable: ' . $error::class);
            return null;
        }
        if (!is_array($available) || ($available['operation']['stale'] ?? false) === true
            || !is_array($available['groups'] ?? null) || !is_array($available['communities'] ?? null)) {
            return null;
        }
        $community = $row['entity_type'] === 'community';
        foreach ($available[$community ? 'communities' : 'groups'] as $entity) {
            if (!is_array($entity) || ($entity[$community ? 'communityId' : 'groupId'] ?? null) !== $row['entity_jid']) {
                continue;
            }
            if (!is_string($entity['name'] ?? null) || !is_string($entity['description'] ?? null)) {
                return null;
            }
            $url = $entity['pictureUrl'] ?? null;
            return ['name' => $entity['name'], 'description' => $entity['description'],
                'picture_url' => is_string($url) && str_starts_with($url, 'https://') ? $url : null];
        }
        return null;
    }

    /** @return array<string,mixed> */
    private function owned(int $clientId, int $catalogId): array
    {
        $group = app(GroupRepository::class)->findOwned($catalogId, $clientId, $this->context->userId());
        if (!is_array($group) || !in_array($group['entity_type'], ['group','community'], true)
            || $group['availability_status'] !== 'active' || $group['connection_status'] !== 'connected'
            || CampaignGroupProvisionWorkflow::hasBlockingJid((string)$group['group_jid'])
            || CampaignModelWorkflow::hasBlockingJid((string)$group['group_jid'])) {
            throw new DomainException('Grupo ou comunidade não autorizado ou indisponível.');
        }
        return $group;
    }

    private static function decodeImage(string $base64): string
    {
        if ($base64 === '' || strlen($base64) > 7_000_000 || preg_match('/^[A-Za-z0-9+\/=]+$/D', $base64) !== 1) {
            throw new InvalidArgumentException('Imagem base64 inválida ou maior que 5 MB.');
        }
        $bytes = base64_decode($base64, true);
        $details = is_string($bytes) && strlen($bytes) <= 5 * 1024 * 1024
            ? @getimagesizefromstring($bytes) : false;
        $mime = is_array($details) ? (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes) : false;
        if (!is_string($bytes) || !in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)
            || !is_array($details) || (int) $details[0] < 1 || (int) $details[1] < 1
            || (int) $details[0] > 8_000 || (int) $details[1] > 8_000
            || (int) $details[0] * (int) $details[1] > 36_000_000) {
            throw new InvalidArgumentException('Imagem JPG, PNG ou WEBP inválida.');
        }
        return $bytes;
    }

    /** @param array<mixed> $row */
    private static function confirmed(array $row, mixed $response): bool
    {
        return is_array($response) && ($response['status'] ?? null) === 'completed'
            && ($response['entityId'] ?? null) === $row['entity_jid']
            && ($response['entityType'] ?? null) === $row['entity_type']
            && ($response['operationKey'] ?? null) === $row['approval_id']
            && ($response['imageSha256'] ?? null) === $row['image_sha256']
            && ($response['operation']['stale'] ?? false) !== true;
    }

    /**
     * @param array<string,mixed> $group
     * @return array<mixed>
     */
    private static function snapshot(array $group): array
    {
        return ['connection_id' => (string) $group['connection_id'], 'entity_jid' => (string) $group['group_jid'],
            'entity_type' => (string) $group['entity_type'], 'name' => (string) $group['group_name'],
            'description' => (string) ($group['group_description'] ?? ''),
            'picture_url' => is_string($group['picture_url'] ?? null) ? $group['picture_url'] : null];
    }

    /**
     * @param array<string,mixed> $row
     * @return array<mixed>
     */
    private static function snapshotFromRow(array $row): array
    {
        return ['connection_id' => (string) $row['connection_id'], 'entity_jid' => (string) $row['entity_jid'],
            'entity_type' => (string) $row['entity_type'], 'name' => (string) $row['expected_name'],
            'description' => (string) $row['expected_description'],
            'picture_url' => is_string($row['expected_picture_url']) ? $row['expected_picture_url'] : null];
    }

    /**
     * @param array<string,mixed> $expected
     * @return array<mixed>
     */
    private static function parameters(int $catalogId, array $expected, string $imageHash): array
    {
        return ['catalog_id' => $catalogId, 'expected' => $expected, 'image_sha256' => $imageHash];
    }

    /**
     * @param array<string,mixed> $expected
     * @return array<mixed>
     */
    private static function validateSnapshot(array $expected): array
    {
        if (array_keys($expected) !== ['connection_id','entity_jid','entity_type','name','description','picture_url']
            || !is_string($expected['connection_id']) || !is_string($expected['entity_jid'])
            || !in_array($expected['entity_type'], ['group','community'], true)
            || !is_string($expected['name']) || !is_string($expected['description'])
            || !($expected['picture_url'] === null || is_string($expected['picture_url']))) {
            throw new InvalidArgumentException('Estado esperado do grupo inválido.');
        }
        return $expected;
    }

    /** @return array<string,mixed>|false */
    private static function byApproval(string $approvalId): array|false
    {
        if (preg_match('/^[a-f0-9]{48}$/D', $approvalId) !== 1) {
            throw new InvalidArgumentException('Aprovação inválida.');
        }
        $query = LegacyDb::connection()->prepare('SELECT * FROM mcp_group_photo_edits WHERE approval_id = :id');
        $query->execute(['id' => $approvalId]);
        return $query->fetch();
    }

    /** @param array<mixed> $row */
    private function assertOwnedIntent(array $row, int $clientId, int $catalogId, string $imageHash): void
    {
        if ((int) $row['authorization_id'] !== $this->context->authorizationId()
            || (int) $row['user_id'] !== $this->context->userId() || (int) $row['client_id'] !== $clientId
            || (int) $row['catalog_id'] !== $catalogId || !hash_equals((string) $row['image_sha256'], $imageHash)) {
            throw new DomainException('Alteração de foto não autorizada ou divergente.');
        }
    }

    private static function setStatus(string $approvalId, string $status, bool $release, ?string $observedUrl = null): void
    {
        LegacyDb::connection()->prepare('UPDATE mcp_group_photo_edits SET status = :status, active_catalog_id = :active_catalog_id, active_entity_jid = :active_jid, '
            . 'observed_picture_url = COALESCE(:url, observed_picture_url), updated_at = CURRENT_TIMESTAMP '
            . 'WHERE approval_id = :id AND status NOT IN (\'completed\',\'rejected\')')
            ->execute(['status' => $status, 'active_catalog_id' => $release ? null
                : (int) self::byApproval($approvalId)['catalog_id'],
                'active_jid' => $release ? null : self::byApproval($approvalId)['entity_jid'],
                'url' => $observedUrl, 'id' => $approvalId]);
    }

    /**
     * @return array<string,mixed>
     * @param array<mixed>|false $row
     */
    private static function result(array|false $row): array
    {
        if (!is_array($row)) {
            throw new RuntimeException('Intenção de foto indisponível.');
        }
        return ['approval_id' => (string) $row['approval_id'], 'catalog_id' => (int) $row['catalog_id'],
            'entity_type' => (string) $row['entity_type'], 'status' => (string) $row['status'],
            'observed_picture_url' => is_string($row['observed_picture_url']) ? $row['observed_picture_url'] : null];
    }

    public static function hasBlockingIntent(int $catalogId): bool
    {
        $query = LegacyDb::connection()->prepare('SELECT 1 FROM mcp_group_photo_edits WHERE active_catalog_id = :id LIMIT 1');
        $query->execute(['id' => $catalogId]);
        return $query->fetchColumn() !== false;
    }

    public static function hasBlockingJid(string $jid): bool
    {
        $query = LegacyDb::connection()->prepare('SELECT 1 FROM mcp_group_photo_edits WHERE entity_jid = :jid '
            . 'AND active_catalog_id IS NOT NULL LIMIT 1');
        $query->execute(['jid' => $jid]);
        return $query->fetchColumn() !== false;
    }
}
