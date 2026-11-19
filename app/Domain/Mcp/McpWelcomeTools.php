<?php

declare(strict_types=1);

namespace App\Domain\Mcp;

use App\Domain\Campaigns\CampaignRepository;
use App\Domain\Campaigns\CampaignWhatsAppAccountRepository;
use App\Domain\Campaigns\WelcomeConfigurationGate;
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
use Throwable;

/** Saves exact approved welcome settings, then synchronizes them once via the existing connector. */
final class McpWelcomeTools
{
    public function __construct(private McpTokenContext $context)
    {
    }

    /** @return array<string,mixed> */
    public function get(int $clientId, int $campaignId): array
    {
        $this->context->requireClient($clientId, McpScopes::CONFIGURE_WELCOME);
        $current = $this->snapshot($clientId, $campaignId);
        return ['campaign_id' => $campaignId, 'revision' => self::hash($current),
            'private_message' => $current['private_message'], 'full_message' => $current['full_message'],
            'send_private' => $current['send_private'], 'send_on_full' => $current['send_on_full'],
            'disable_full_replies' => $current['disable_full_replies'],
            'has_private_image' => $current['private_image_path'] !== null,
            'has_full_image' => $current['full_image_path'] !== null];
    }

    /**
     * @param array<string,mixed> $settings
     * @return array<mixed>
     */
    public function prepare(
        int $clientId,
        int $campaignId,
        string $expectedRevision,
        array $settings,
        string $idempotencyKey
    ): array {
        $this->context->requireClient($clientId, McpScopes::CONFIGURE_WELCOME);
        $current = $this->snapshot($clientId, $campaignId);
        if (!hash_equals(self::hash($current), $expectedRevision)) {
            throw new DomainException('Boas-vindas mudaram. Consulte novamente.');
        }
        $desired = self::settings($settings, $current);
        $scope = self::scope($desired);
        $this->context->requireClient($clientId, $scope);
        return app(McpApprovals::class)->prepare(
            $this->context,
            $clientId,
            $scope,
            'grupizo_campaign_welcome_update',
            self::parameters($campaignId, $expectedRevision, $desired),
            ['action_key' => 'campaign_welcome_update', 'resource' => 'Campanha #' . $campaignId,
                'current_state' => self::describe($current), 'new_state' => self::describe($desired),
                'message' => $desired['private_message'] . "\n\n" . $desired['full_message']],
            $idempotencyKey,
            ['settings' => $settings]
        );
    }

    /**
     * @param array<string,mixed> $settings
     * @return array<mixed>
     */
    public function update(
        int $clientId,
        int $campaignId,
        string $expectedRevision,
        array $settings,
        string $approvalId
    ): array {
        $this->context->requireClient($clientId, McpScopes::CONFIGURE_WELCOME);
        // Request hash deliberately excludes generated storage paths.
        $desiredInput = self::settings($settings, null);
        $scope = self::scope($desiredInput);
        $this->context->requireClient($clientId, $scope);
        $params = self::parameters($campaignId, $expectedRevision, $desiredInput);
        $prior = self::byApproval($approvalId);
        if (is_array($prior)) {
            if ((int)$prior['authorization_id'] !== $this->context->authorizationId()
                || (int)$prior['user_id'] !== $this->context->userId() || (int)$prior['client_id'] !== $clientId
                || (int)$prior['campaign_id'] !== $campaignId
                || !hash_equals((string)$prior['params_sha256'], self::hash($params))) {
                throw new DomainException('Parâmetros diferentes da aprovação utilizada.');
            }
            return self::result($prior);
        }
        $pdo = LegacyDb::connection();
        $paths = [];
        LegacyDb::begin();
        try {
            app(McpApprovals::class)->consume(
                $this->context,
                $approvalId,
                $clientId,
                $scope,
                'grupizo_campaign_welcome_update',
                $params
            );
            $lock = $pdo->prepare('SELECT wa.connection_id FROM whatsapp_accounts wa INNER JOIN campaigns c '
                . 'ON c.whatsapp_account_id=wa.id WHERE c.id=:id'
                . (LegacyDb::supportsForUpdate() ? ' FOR UPDATE' : ''));
            $lock->execute(['id' => $campaignId]);
            $connectionId = rtrim((string)$lock->fetchColumn());
            app(CampaignWhatsAppAccountRepository::class)->assertWelcomeConfigurationAvailable($pdo, $connectionId);
            app(CampaignWhatsAppAccountRepository::class)->assertWelcomeProvisioningSettled($pdo, $connectionId);
            $current = $this->snapshot($clientId, $campaignId);
            if (!hash_equals(self::hash($current), $expectedRevision)) {
                throw new DomainException('Boas-vindas ou destinos mudaram após aprovação.');
            }
            $desired = self::settings($settings, $current);
            foreach (['private','full'] as $channel) {
                $bytes = $desired[$channel . '_image_bytes'];
                $path = $current[$channel . '_image_path'];
                if (is_string($bytes)) {
                    $path = app(ManagedMedia::class)->stageImageBytes($bytes, 'campaign-message-uploads');
                    $paths[] = $path;
                }
                $desired[$channel . '_image_path'] = $path;
                unset($desired[$channel . '_image_bytes']);
            }
            if (!app(CampaignRepository::class)->updateWelcomeAutomation(
                $campaignId,
                $this->context->userId(),
                $desired['private_message'],
                $desired['full_message'],
                $desired['private_image_path'],
                $desired['full_image_path'],
                $desired['send_private'],
                $desired['send_on_full'],
                $desired['disable_full_replies']
            )) {
                throw new DomainException('Campanha não autorizada.');
            }
            $rules = app(CampaignRepository::class)->welcomeAutomationsForConnection($connectionId);
            $pdo->prepare('INSERT INTO mcp_welcome_updates (approval_id,authorization_id,user_id,client_id,'
                . 'campaign_id,connection_id,active_connection_id,scope,params_sha256,expected_revision,desired_json,connector_rules_json,previous_json) '
                . 'VALUES (:approval_id,:authorization_id,:user_id,:client_id,:campaign_id,:connection_id,'
                . ':active_connection_id,:scope,:params_sha256,:expected_revision,:desired_json,:connector_rules_json,:previous_json)')
                ->execute(['approval_id' => $approvalId, 'authorization_id' => $this->context->authorizationId(),
                    'user_id' => $this->context->userId(), 'client_id' => $clientId, 'campaign_id' => $campaignId,
                    'connection_id' => $connectionId, 'active_connection_id' => $connectionId, 'scope' => $scope,
                    'params_sha256' => self::hash($params), 'expected_revision' => $expectedRevision,
                    'desired_json' => json_encode($desired, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                    'connector_rules_json' => json_encode($rules, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                    'previous_json' => json_encode($current, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);
            app(AuditLogger::class)->recordStrict('mcp_welcome_configuration_saved', $this->context->userId(), [
                'client_id' => $clientId, 'resource_type' => 'campaign', 'resource_id' => $campaignId,
                'mcp_tool' => 'grupizo_campaign_welcome_update', 'mcp_grant_id' => $this->context->authorizationId(),
                'mcp_approval_hash' => hash('sha256', $approvalId), 'send_private' => $desired['send_private'],
                'send_on_full' => $desired['send_on_full']]);
            LegacyDb::commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                LegacyDb::rollBack();
            }
            foreach ($paths as $path) {
                $resolved = app(ManagedMedia::class)->resolveStoredPath($path, 'campaign-message-uploads');
                if ($resolved !== null) {
                    @unlink($resolved);
                }
            }
            throw $error;
        }
        app(WorkerRuntime::class)->signal('mcp-write', $approvalId);
        return self::result(self::byApproval($approvalId));
    }

    /**
     * DB-only status.
     * @return array<mixed>
     */
    public function status(int $clientId, string $approvalId): array
    {
        $this->context->requireClient($clientId, McpScopes::CONFIGURE_WELCOME);
        $row = self::byApproval($approvalId);
        if (!is_array($row) || (int)$row['user_id'] !== $this->context->userId()
            || (int)$row['authorization_id'] !== $this->context->authorizationId()
            || (int)$row['client_id'] !== $clientId) {
            throw new DomainException('Operação não autorizada.');
        }
        return self::result($row);
    }

    /** @return list<string> */
    public static function pending(int $limit = 10): array
    {
        $query = LegacyDb::connection()->prepare("SELECT approval_id FROM mcp_welcome_updates "
            . "WHERE status IN ('queued','dispatching','uncertain') ORDER BY updated_at ASC LIMIT :limit");
        $query->bindValue('limit', max(1, min($limit, 100)), PDO::PARAM_INT);
        $query->execute();
        return array_map('strval', $query->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * Only one external submission; after restart only GET can reconcile.
     * @return array<mixed>
     */
    public static function processOne(string $approvalId, ?Closure $configure = null, ?Closure $reader = null): array
    {
        if (PHP_SAPI !== 'cli') {
            throw new LogicException('Sincronização exige worker MCP.');
        }
        $row = self::byApproval($approvalId);
        if (!is_array($row)) {
            throw new DomainException('Operação não encontrada.');
        }
        if (in_array($row['status'], ['completed','rejected'], true)) {
            return self::result($row);
        }
        $configure ??= static fn (string $connection, array $rules): ?array => app(WhatsAppConnector::class)->configureWelcomeAutomations($connection, $rules, $approvalId);
        $reader ??= static fn (string $connection): ?array => app(WhatsAppConnector::class)->welcomeAutomationsStatus($connection);
        $pdo = LegacyDb::connection();
        $context = new McpTokenContext((int)$row['user_id'], (int)$row['authorization_id'], new McpAuthorizationRepository($pdo));
        $rules = json_decode((string)$row['connector_rules_json'], true, 32, JSON_THROW_ON_ERROR);
        if ($row['status'] === 'queued') {
            if (!self::grantCurrent($row)) {
                return self::rejectUnstarted($approvalId);
            }
            try {
                $context->requireClient((int)$row['client_id'], McpScopes::CONFIGURE_WELCOME);
                $context->requireClient((int)$row['client_id'], (string)$row['scope']);
            } catch (DomainException) {
                return self::result($row);
            }
            if (self::canonical(app(CampaignRepository::class)->welcomeAutomationsForConnection((string)$row['connection_id'])) !== self::canonical($rules)) {
                return self::result($row); // Stale desired state must never replace newer rules.
            }
            $claim = $pdo->prepare("UPDATE mcp_welcome_updates SET status='dispatching',updated_at=CURRENT_TIMESTAMP "
                . "WHERE approval_id=:id AND status='queued'");
            $claim->execute(['id' => $approvalId]);
            if ($claim->rowCount() === 1) {
                try {
                    $configure((string)$row['connection_id'], $rules);
                } catch (Throwable $error) {
                    Log::warning('MCP welcome configuration uncertain: ' . $error::class);
                }
            }
        }
        $row = self::byApproval($approvalId);
        if (!is_array($row)) {
            throw new DomainException('Operação não encontrada.');
        }
        if (in_array($row['status'], ['dispatching','uncertain'], true)) {
            $remote = null;
            try {
                $remote = $reader((string)$row['connection_id']);
            } catch (Throwable $error) {
                Log::warning('MCP welcome status unavailable: ' . $error::class);
            }
            if (is_array($remote) && is_array($remote['automations'] ?? null)
                && $row['connector_revision'] !== null
                && (int)($remote['configurationRevision'] ?? 0) === (int)$row['connector_revision']
                && ($remote['configurationPending'] ?? true) === false
                && ($remote['configurationUncertain'] ?? true) === false
                && self::canonical($remote['automations']) === self::canonical(self::normalizedRules($rules))) {
                LegacyDb::begin();
                try {
                    $complete = $pdo->prepare("UPDATE mcp_welcome_updates SET status='completed',active_connection_id=NULL,"
                        . "updated_at=CURRENT_TIMESTAMP WHERE approval_id=:id AND status IN ('dispatching','uncertain')");
                    $complete->execute(['id' => $approvalId]);
                    if ($complete->rowCount() === 1) {
                        app(AuditLogger::class)->recordStrict('mcp_welcome_configuration_synchronized', (int)$row['user_id'], [
                            'client_id' => (int)$row['client_id'], 'resource_type' => 'campaign',
                            'resource_id' => (int)$row['campaign_id'], 'mcp_grant_id' => (int)$row['authorization_id'],
                            'mcp_approval_hash' => hash('sha256', $approvalId)]);
                    }
                    LegacyDb::commit();
                } catch (Throwable $error) {
                    if ($pdo->inTransaction()) {
                        LegacyDb::rollBack();
                    } throw $error;
                }
            } else {
                $pdo->prepare("UPDATE mcp_welcome_updates SET status='uncertain',updated_at=CURRENT_TIMESTAMP "
                    . "WHERE approval_id=:id AND status='dispatching'")->execute(['id' => $approvalId]);
            }
        }
        return self::result(self::byApproval($approvalId));
    }

    /** @return array<string,mixed> */
    private function snapshot(int $clientId, int $campaignId): array
    {
        $campaign = app(CampaignRepository::class)->forUser($campaignId, $this->context->userId());
        if (!is_array($campaign) || (int)$campaign['client_id'] !== $clientId
            || $campaign['structure_type'] !== 'community' || $campaign['status'] !== 'active') {
            throw new DomainException('Boas-vindas exigem campanha de comunidades ativa e autorizada.');
        }
        app(CampaignWhatsAppAccountRepository::class)->assertWelcomeProvisioningSettled(LegacyDb::connection(), rtrim((string)$campaign['whatsapp_connection_id']));
        return ['connection_id' => rtrim((string)$campaign['whatsapp_connection_id']),
            'legacy_message' => (string)$campaign['message_text'],
            'raw_private_message' => $campaign['welcome_private_message'],
            'raw_full_message' => $campaign['welcome_full_message'],
            'private_message' => (string)($campaign['welcome_private_message'] ?? $campaign['message_text']),
            'full_message' => (string)($campaign['welcome_full_message'] ?? $campaign['message_text']),
            'private_image_path' => $campaign['welcome_private_image_path'], 'full_image_path' => $campaign['welcome_full_image_path'],
            'send_private' => (int)$campaign['welcome_private_enabled'] === 1,
            'send_on_full' => (int)$campaign['welcome_full_enabled'] === 1,
            'disable_full_replies' => (int)$campaign['welcome_full_disable_replies'] === 1,
            'capacity' => (int)$campaign['group_capacity'],
            'destinations' => app(CampaignWhatsAppAccountRepository::class)->currentProvisioningTargets($campaignId, $this->context->userId())];
    }

    /**
     * @param array<string,mixed> $input
     * @param null|array<mixed> $current
     * @return array<mixed>
     */
    private static function settings(array $input, ?array $current): array
    {
        $allowed = ['private_message','full_message','send_private','send_on_full','disable_full_replies',
            'private_image_base64','full_image_base64'];
        if (array_diff(array_keys($input), $allowed) !== []) {
            throw new InvalidArgumentException('Campo de boas-vindas não suportado.');
        }
        $result = [];
        foreach (['private_message','full_message'] as $field) {
            if (!is_string($input[$field] ?? null)) {
                throw new InvalidArgumentException('Informe as mensagens.');
            }
            $message = trim($input[$field]);
            if (mb_strlen($message) > 4000 || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', $message) === 1) {
                throw new InvalidArgumentException('Cada mensagem deve ter até 4.000 caracteres válidos.');
            }
            $result[$field] = $message;
        }
        foreach (['send_private','send_on_full','disable_full_replies'] as $field) {
            if (!is_bool($input[$field] ?? null)) {
                throw new InvalidArgumentException('Opção de boas-vindas inválida.');
            }
            $result[$field] = $input[$field];
        }
        foreach (['private','full'] as $channel) {
            $base64 = $input[$channel . '_image_base64'] ?? null;
            $bytes = null;
            if ($base64 !== null) {
                if (!is_string($base64) || strlen($base64) > 7_000_000) {
                    throw new InvalidArgumentException('Imagem inválida.');
                }
                $bytes = base64_decode($base64, true);
                $details = is_string($bytes) && strlen($bytes) <= 5 * 1024 * 1024 ? @getimagesizefromstring($bytes) : false;
                if (!is_array($details) || !in_array($details['mime'], ['image/jpeg','image/png','image/webp'], true)
                    || (int)$details[0] > 8000 || (int)$details[1] > 8000 || $details[0] * $details[1] > 36_000_000) {
                    throw new InvalidArgumentException('Envie JPG, PNG ou WEBP de até 5 MB e dimensões válidas.');
                }
            }
            $enabled = $channel === 'private' ? $result['send_private'] : $result['send_on_full'];
            if ($current !== null && $enabled && $result[$channel . '_message'] === ''
                && $bytes === null && $current[$channel . '_image_path'] === null) {
                throw new InvalidArgumentException('Boas-vindas ativas exigem texto ou imagem.');
            }
            $result[$channel . '_image_bytes'] = $bytes;
        }
        return $result;
    }

    /** @param array<string,mixed> $desired */
    private static function scope(array $desired): string
    {
        return $desired['send_private'] || $desired['send_on_full'] ? McpScopes::ACTIVATE_WELCOME : McpScopes::CONFIGURE_WELCOME;
    }

    /**
     * @param array<string,mixed> $desired
     * @return array<mixed>
     */
    private static function parameters(int $campaignId, string $revision, array $desired): array
    {
        foreach (['private','full'] as $channel) {
            $bytes = $desired[$channel . '_image_bytes'];
            $desired[$channel . '_image_sha256'] = is_string($bytes) ? hash('sha256', $bytes) : null;
            unset($desired[$channel . '_image_bytes']);
        }
        return ['campaign_id' => $campaignId, 'expected_revision' => $revision, 'settings' => $desired];
    }

    /** @param array<string,mixed> $state */
    private static function describe(array $state): string
    {
        return 'Privado: ' . ($state['send_private'] ? 'ativo' : 'inativo')
            . ' · capacidade: ' . ($state['send_on_full'] ? 'ativa' : 'inativa')
            . ' · bloquear respostas: ' . ($state['disable_full_replies'] ? 'sim' : 'não');
    }

    /**
     * @param list<array<string,mixed>> $rules
     * @return array<mixed>
     */
    public static function normalizedRules(array $rules): array
    {
        return app(WelcomeConfigurationGate::class)->normalize($rules);
    }

    /**
     * Test current grant independent of rollout flags: a paused flag is not revocation.
     * @param array<mixed> $row
     */
    private static function grantCurrent(array $row): bool
    {
        $pdo = LegacyDb::connection();
        $q = $pdo->prepare('SELECT a.scopes_json FROM mcp_authorizations a INNER JOIN users u ON u.id=a.user_id '
            .'INNER JOIN mcp_authorization_clients ac ON ac.authorization_id=a.id '
            .'INNER JOIN effective_client_access eca ON eca.client_id=ac.client_id AND eca.user_id=a.user_id '
            .'WHERE a.id=? AND a.user_id=? AND ac.client_id=? AND a.revoked_at IS NULL '
            .'AND u.session_version=a.user_session_version AND u.email_verified_at IS NOT NULL');
        $q->execute([(int)$row['authorization_id'],(int)$row['user_id'],(int)$row['client_id']]);
        $json = $q->fetchColumn();
        $scopes = is_string($json) ? json_decode($json, true, 8, JSON_THROW_ON_ERROR) : [];
        return is_array($scopes) && in_array(McpScopes::CONFIGURE_WELCOME, $scopes, true) && in_array($row['scope'], $scopes, true);
    }

    /**
     * CAS against the worker claim. Restore only before any transport revision was allocated.
     * @return array<mixed>
     */
    private static function rejectUnstarted(string $approvalId): array
    {
        $pdo = LegacyDb::connection();
        $row = self::byApproval($approvalId);
        LegacyDb::begin();
        try {
            app(WelcomeConfigurationGate::class)->lockConnection($pdo, $row['connection_id']);
            $q = $pdo->prepare('SELECT * FROM mcp_welcome_updates WHERE approval_id=?'.(LegacyDb::supportsForUpdate() ? ' FOR UPDATE' : ''));
            $q->execute([$approvalId]);
            $row = $q->fetch();
            if ($row['status'] === 'queued' && $row['connector_revision'] === null && is_string($row['previous_json']) && !self::grantCurrent($row)) {
                $previous = json_decode($row['previous_json'], true, 32, JSON_THROW_ON_ERROR);
                app(CampaignRepository::class)->restoreUnstartedWelcome($row, $previous);
                $pdo->prepare("UPDATE mcp_welcome_updates SET status='rejected',active_connection_id=NULL,updated_at=CURRENT_TIMESTAMP WHERE approval_id=? AND status='queued'")
                    ->execute([$approvalId]);
                app(AuditLogger::class)->recordStrict('mcp_welcome_unstarted_restored', (int)$row['user_id'], ['resource_type' => 'campaign',
                    'resource_id' => (int)$row['campaign_id'],'client_id' => (int)$row['client_id'],'mcp_approval_hash' => hash('sha256', $approvalId)]);
            }
            LegacyDb::commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                LegacyDb::rollBack();
            } throw $error;
        }
        return self::result(self::byApproval($approvalId));
    }

    /** @param array<mixed> $params */
    private static function hash(array $params): string
    {
        return hash('sha256', json_encode($params, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    /**
     * JSONB can reorder object keys; preserve list order and strict value types.
     * @param array<mixed> $value
     * @return array<mixed>
     */
    private static function canonical(array $value): array
    {
        if (!array_is_list($value)) {
            ksort($value);
        }
        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = self::canonical($item);
            }
        }
        return $value;
    }

    /** @return array<string,mixed>|false */
    private static function byApproval(string $approvalId): array|false
    {
        $query = LegacyDb::connection()->prepare('SELECT * FROM mcp_welcome_updates WHERE approval_id=:id');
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
            throw new DomainException('Operação não encontrada.');
        }
        return ['approval_id' => $row['approval_id'], 'campaign_id' => (int)$row['campaign_id'],
            'configuration_saved' => $row['status'] !== 'rejected', 'connector_synchronized' => $row['status'] === 'completed', 'status' => $row['status']];
    }
}
