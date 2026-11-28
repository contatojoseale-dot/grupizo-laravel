<?php

declare(strict_types=1);

namespace App\Domain\Campaigns;

use App\Domain\Accounts\InstallationPolicy;
use App\Domain\Campaigns\Support\McpCampaignGate;
use App\Domain\Groups\GroupOperationGuard;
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

/** One shared panel/MCP transition. Transport belongs to CLI, never to submit/status. */
final class CampaignCommunityConfigurationWorkflow
{
    /**
     * @param array<mixed> $settings
     * @return array<mixed>
     */
    public function settings(array $settings): array
    {
        if (count($settings) !== 6 || ($settings['announce'] ?? null) !== true
            || !is_bool($settings['locked'] ?? null) || !is_bool($settings['generalChatEnabled'] ?? null)
            || !in_array($settings['memberAddMode'] ?? null, ['admin_add','all_member_add'], true)
            || !in_array($settings['joinApproval'] ?? null, ['on','off'], true)
            || !in_array($settings['groupCreationMode'] ?? null, ['admins','anyone'], true)) {
            throw new InvalidArgumentException('Configuração de comunidade inválida.');
        }
        return ['announce' => true,'locked' => $settings['locked'],'memberAddMode' => $settings['memberAddMode'],
            'joinApproval' => $settings['joinApproval'],'generalChatEnabled' => $settings['generalChatEnabled'],'groupCreationMode' => $settings['groupCreationMode']];
    }

    /** @param array<mixed> $value */
    public function hash(array $value): string
    {
        return hash('sha256', json_encode(app(WelcomeConfigurationGate::class)->canonical($value), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /**
     * Local revision also fences the shared welcome rules and the exact destination set.
     * @return array<mixed>
     */
    public function snapshot(int $campaign, int $user): array
    {
        $current = app(CampaignRepository::class)->forUser($campaign, $user);
        if (!is_array($current)) {
            throw new DomainException('Campanha não autorizada.');
        }
        $q = LegacyDb::connection()->prepare('SELECT plan_code FROM users WHERE id=?');
        $q->execute([$user]);
        if (!InstallationPolicy::allows('campaigns')) {
            throw new DomainException('Esta configuração exige Plus.');
        }
        $connection = rtrim((string)$current['whatsapp_connection_id']);
        if ($connection === '') {
            throw new DomainException('Conexão não configurada.');
        }
        $q = LegacyDb::connection()->prepare('SELECT connection_status,client_id FROM whatsapp_accounts WHERE connection_id=?');
        $q->execute([$connection]);
        $account = $q->fetch();
        if (!is_array($account) || (int)$account['client_id'] !== (int)$current['client_id']) {
            throw new DomainException('Conexão não pertence ao cliente autorizado.');
        }
        if ($account['connection_status'] !== 'connected') {
            throw new DomainException('Conexão desconectada.');
        }
        $instances = app(CampaignRepository::class)->communityInstancesForUser($campaign, $user);
        $targets = [];
        foreach ($instances as $instance) {
            if (!in_array($instance['status'], ['active','full'], true)) {
                throw new DomainException('Aguarde o provisionamento das comunidades.');
            }
            $jid = (string)($instance['community_jid'] ?? '');
            if ($jid === '') {
                throw new DomainException('Comunidade sem identidade confirmada.');
            }
            $targets[$jid] = ['instance_id' => (int)$instance['id'],'entity_jid' => $jid,'connection_id' => $connection];
        }
        ksort($targets);
        $pending = LegacyDb::connection()->prepare('SELECT operation_id FROM campaign_community_configurations WHERE active_campaign_id=?');
        $pending->execute([$campaign]);
        $active = $pending->fetchColumn();
        return ['campaign_id' => $campaign,'client_id' => (int)$current['client_id'],'connection_id' => $connection,
            'active_operation_id' => is_string($active) ? $active : null,
            'capacity' => (int)$current['group_capacity'],'settings' => CampaignModelWorkflow::settings($current),
            'targets' => array_values($targets),
            // Shared rules can include other campaigns. Only their revision crosses the MCP boundary.
            'welcome_rules_sha256' => app(WelcomeConfigurationGate::class)->fingerprint(app(CampaignRepository::class)->welcomeAutomationsForConnection($connection))];
    }

    /**
     * Fresh read-only observations are bound into the approval; never inferred from cached settings.
     * @param array<mixed> $settings
     * @return array<mixed>
     */
    public function prepare(int $campaign, int $user, int $capacity, array $settings, ?Closure $read = null): array
    {
        if ($capacity < 10 || $capacity > 10000) {
            throw new InvalidArgumentException('Capacidade inválida.');
        }
        $settings = $this->settings($settings);
        $snapshot = $this->snapshot($campaign, $user);
        $read ??= fn (array $target): ?array => app(WhatsAppConnector::class)->communityPermissionState($target['connection_id'], $target['entity_jid']);
        $targets = [];
        foreach ($snapshot['targets'] as $target) {
            $remote = $read($target);
            if (!is_array($remote) || ($remote['entityId'] ?? '') !== $target['entity_jid'] || ($remote['operation']['stale'] ?? false) === true) {
                throw new DomainException('Não foi possível observar as permissões atuais.');
            }
            $expected = $this->permissions($remote['state'] ?? []);
            $desired = $this->permissions($settings);
            if (($remote['writableSettings'] ?? null) === ['groupCreationMode']) {
                foreach (['locked','memberAddMode','joinApproval'] as $field) {
                    if ($settings[$field] !== $snapshot['settings'][$field]) {
                        throw new DomainException('Esta permissão exige um grupo explícito, não a comunidade-pai: '.$field);
                    }
                }
                $desired = [...$expected,'groupCreationMode' => $settings['groupCreationMode']];
            }
            $targets[] = [...$target,'expected' => $expected,'desired' => $desired];
        }
        return ['snapshot' => $snapshot,'revision' => $this->hash($snapshot),'capacity' => $capacity,'settings' => $settings,'targets' => $targets];
    }

    /**
     * Caller may consume OAuth approval in this transaction. Panel uses its authenticated CSRF consent.
     * @param array<mixed> $prepared
     * @return array<mixed>
     */
    public function submit(int $user, array $prepared, string $id, ?int $authorization = null, ?Closure $approve = null): array
    {
        $this->identity($id);
        $hash = $this->hash($prepared);
        $pdo = LegacyDb::connection();
        $owns = !$pdo->inTransaction();
        if ($owns) {
            LegacyDb::begin();
        }
        try {
            $campaign = (int)$prepared['snapshot']['campaign_id'];
            app(CampaignOperationalState::class)->requireOperational($pdo, $campaign);
            $prior = $this->row($id);
            if (is_array($prior)) {
                if ((int)$prior['user_id'] !== $user || ($prior['authorization_id'] === null ? null : (int)$prior['authorization_id']) !== $authorization
                    || !hash_equals($prior['params_sha256'], $hash)) {
                    throw new DomainException('Identidade repetida com parâmetros divergentes.');
                }
                if ($owns) {
                    LegacyDb::commit();
                }return $this->result($id);
            }
            $current = $this->snapshot($campaign, $user);
            if (!hash_equals($this->hash($current), (string)$prepared['revision']) || $this->hash($prepared['snapshot']) !== $this->hash($current)) {
                throw new DomainException('Configuração ou comunidades alteradas; prepare nova aprovação.');
            }
            $this->settings($prepared['settings']);
            if (!is_int($prepared['capacity']) || $prepared['capacity'] < 10 || $prepared['capacity'] > 10000) {
                throw new InvalidArgumentException('Capacidade inválida.');
            }
            $connection = $current['connection_id'];
            app(WelcomeConfigurationGate::class)->lockConnection($pdo, $connection);
            // A NEW authenticated approval can replace a fully observed partial transition.
            // No uncertain target or attempted welcome transport may be abandoned.
            $active = $pdo->prepare('SELECT * FROM campaign_community_configurations WHERE active_connection_id=?');
            $active->execute([$connection]);
            $previous = $active->fetch();
            if (is_array($previous)) {
                if ((int)$previous['campaign_id'] !== $campaign || !in_array($previous['status'], ['queued','applying','welcome_queued'], true)) {
                    throw new DomainException('Reconcilie os efeitos anteriores antes de solicitar outra configuração.');
                }
                foreach ($this->targets($previous['operation_id']) as $target) {
                    if (!in_array($target['status'], ['queued','conflict','completed'], true)) {
                        throw new DomainException('Uma comunidade ainda tem resultado externo não reconciliado.');
                    }
                }
            }
            if ($approve !== null) {
                $approve();
            }
            if (is_array($previous)) {
                $pdo->prepare("UPDATE campaign_community_configurations SET status='rejected',active_campaign_id=NULL,active_connection_id=NULL,updated_at=CURRENT_TIMESTAMP WHERE operation_id=?")
                    ->execute([$previous['operation_id']]);
                $this->audit($previous, 'community_configuration_superseded', ['replacement_operation_hash' => hash('sha256', $id)]);
            }
            app(CampaignWhatsAppAccountRepository::class)->assertWelcomeConfigurationAvailable($pdo, $connection);
            app(CampaignWhatsAppAccountRepository::class)->assertWelcomeProvisioningSettled($pdo, $connection);
            CampaignModelWorkflow::assertAvailable($pdo, $campaign);
            CampaignGroupProvisionWorkflow::assertNoPending($pdo, $campaign);

            $normalized = [];
            foreach ($prepared['targets'] as $target) {
                $normalized[] = ['instance_id' => $target['instance_id'],'entity_jid' => $target['entity_jid'],'connection_id' => $target['connection_id']];
                if (app(GroupOperationGuard::class)->hasBlockingCommunityPermissionJid($target['entity_jid']) || app(GroupOperationGuard::class)->hasBlockingPhotoJid($target['entity_jid'])
                    || $this->metadataPending($pdo, $target['entity_jid'])) {
                    throw new DomainException('Aguarde a confirmação da alteração individual.');
                }
                if ($this->permissions($target['desired']) !== $this->permissions($prepared['settings'])) {
                    throw new DomainException('Permissões divergentes.');
                }
                $this->permissions($target['expected']);
            }
            if ($this->hash($normalized) !== $this->hash($current['targets'])) {
                throw new DomainException('Destinos divergentes.');
            }
            $pdo->prepare('INSERT INTO campaign_community_configurations (operation_id,campaign_id,client_id,user_id,authorization_id,connection_id,active_campaign_id,active_connection_id,params_sha256,snapshot_json,desired_json) VALUES (?,?,?,?,?,?,?,?,?,?,?)')
                ->execute([$id,$campaign,$current['client_id'],$user,$authorization,$connection,$campaign,$connection,$hash,
                    json_encode($current, JSON_THROW_ON_ERROR),json_encode(['capacity' => $prepared['capacity'],'settings' => $prepared['settings']], JSON_THROW_ON_ERROR)]);
            foreach ($prepared['targets'] as $target) {
                $child = substr(hash('sha256', $id.'|'.$target['entity_jid']), 0, 48);
                $expected = $this->permissions($target['expected']);
                $desired = $this->permissions($target['desired']);
                // Connector contract hash is intentionally distinct from the whole approval hash.
                $payload = hash('sha256', json_encode(compact('expected', 'desired'), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                $pdo->prepare('INSERT INTO campaign_community_configuration_targets (operation_id,target_id,entity_jid,connection_id,expected_json,desired_json,params_sha256) VALUES (?,?,?,?,?,?,?)')
                    ->execute([$id,$child,$target['entity_jid'],$connection,json_encode($expected, JSON_THROW_ON_ERROR),json_encode($desired, JSON_THROW_ON_ERROR),$payload]);
            }
            $this->audit($this->row($id), 'community_configuration_requested');
            if ($owns) {
                LegacyDb::commit();
            }
        } catch (Throwable $error) {
            if ($owns && $pdo->inTransaction()) {
                LegacyDb::rollBack();
            }throw $error;
        }
        app(WorkerRuntime::class)->signal($authorization === null ? PanelCommunityQueue::NAME : 'mcp-write', $id);
        return $this->result($id);
    }

    /** @return array<mixed> */
    public function pending(int $limit = 10): array
    {
        return LegacyDb::connection()->query("SELECT operation_id FROM campaign_community_configurations WHERE status NOT IN ('completed','rejected') ORDER BY updated_at LIMIT ".max(1, min(100, $limit)))->fetchAll(PDO::FETCH_COLUMN);
    }

    /** Narrow recovery: abandon an unapplied transition whose first transport returned uncertain.
     * Only GET observations are allowed; no transport or local configuration is repeated.
     * @return array<mixed>
     */
    public function recoverySnapshot(string $id, int $user, ?Closure $read = null, ?Closure $receipt = null, bool $acceptPartial = false): array
    {
        $row = $this->row($id);
        if (!is_array($row) || (int)$row['user_id'] !== $user || $row['status'] !== 'applying'
            || $row['active_campaign_id'] === null || $row['welcome_rules_json'] !== null) {
            throw new DomainException('Esta operação não admite encerramento conservador.');
        }
        if (!$this->validIntent($row)) {
            throw new DomainException('Intenção original sem integridade verificável.');
        }
        $targets = $this->targets($id);
        $this->assertRecoverableTargets($targets);
        $read ??= fn (array $t): ?array => app(WhatsAppConnector::class)->communityPermissionState($t['connection_id'], $t['entity_jid']);
        $receipt ??= fn (array $t): ?array => app(WhatsAppConnector::class)->communityPermissionOperation($t['connection_id'], $t['target_id']);
        $observations = [];
        $missingReceipt = false;
        foreach ($targets as $index => $target) {
            $effective = $read($target);
            if (!is_array($effective) || ($effective['entityId'] ?? '') !== $target['entity_jid']
                || ($effective['operation']['stale'] ?? false) === true) {
                throw new DomainException('Estado remoto não observável.');
            }
            $state = $this->permissions($effective['state'] ?? []);
            $expected = $this->permissions(json_decode($target['expected_json'], true, 16, JSON_THROW_ON_ERROR));
            $desired = $this->permissions(json_decode($target['desired_json'], true, 16, JSON_THROW_ON_ERROR));
            $partialMatches = $acceptPartial && $index === 0;
            foreach ($state as $field => $value) {
                if ($value !== $expected[$field] && $value !== $desired[$field]) {
                    $partialMatches = false;
                }
            }
            if ($state !== $expected && !$partialMatches) {
                throw new DomainException('O estado remoto mudou; esta recuperação não pode liberar a reserva.');
            }
            if ($index === 0) {
                $remote = $receipt($target);
                $missingReceipt = $remote === null || (is_array($remote) && ($remote['status'] ?? '') === 'rejected' && ($remote['phase'] ?? '') === 'fenced');
                if (!$missingReceipt && (!is_array($remote) || ($remote['status'] ?? '') !== 'uncertain'
                    || ($remote['operationKey'] ?? '') !== $target['target_id'] || ($remote['entityId'] ?? '') !== $target['entity_jid']
                    || ($remote['entityType'] ?? '') !== 'community' || ($remote['payloadSha256'] ?? '') !== $target['params_sha256']
                    || ($remote['operation']['stale'] ?? false) === true)) {
                    throw new DomainException('Não há recibo terminal suficiente para encerrar esta tentativa.');
                }
                if (is_array($remote) && $missingReceipt && (($remote['operationKey'] ?? '') !== $target['target_id']
                    || ($remote['entityId'] ?? '') !== $target['entity_jid'] || ($remote['payloadSha256'] ?? '') !== $target['params_sha256'])) {
                    throw new DomainException('Barreira de identidade divergente.');
                }
            }
            $observations[] = ['target_id' => $target['target_id'],'state' => $state];
        }
        $current = $this->snapshot((int)$row['campaign_id'], $user);
        if (!$this->sameLocalSnapshot($current, json_decode($row['snapshot_json'], true, 32, JSON_THROW_ON_ERROR))) {
            throw new DomainException('Configuração local alterada; recuperação exige nova análise.');
        }
        return ['operation_id' => $id,'campaign_id' => (int)$row['campaign_id'],'snapshot' => $current,
            'targets_sha256' => $this->hash($targets),'observations' => $observations,...($missingReceipt ? ['fence_missing_receipt' => true] : []),
            ...($acceptPartial ? ['accept_partial_effects' => true] : [])];
    }

    /**
     * Explicitly reject any stage which could still be transporting or have applied local capacity.
     * @param array<mixed> $targets
     */
    public function assertRecoverableTargets(array $targets): void
    {
        if ($targets === [] || ($targets[0]['status'] ?? null) !== 'uncertain') {
            throw new DomainException('Primeira tentativa ainda não terminou.');
        }
        foreach (array_slice($targets, 1) as $target) {
            if (($target['status'] ?? null) !== 'queued') {
                throw new DomainException('Há outros efeitos iniciados; não encerre esta operação.');
            }
        }
    }

    /**
     * The human accepts the observed baseline, not a claim that the old attempt never happened.
     * @param array<mixed> $approved
     * @return array<mixed>
     */
    public function closeRecovery(int $user, array $approved, Closure $consume, ?Closure $read = null, ?Closure $receipt = null, ?Closure $fence = null): array
    {
        $id = (string)($approved['operation_id'] ?? '');
        // Fresh external observations happen before SQL locks, never inside a transaction.
        $fresh = $this->recoverySnapshot($id, $user, $read, $receipt, ($approved['accept_partial_effects'] ?? false) === true);
        if (!hash_equals($this->hash($approved), $this->hash($fresh))) {
            throw new DomainException('Estado alterado desde a aprovação.');
        }
        if (($fresh['fence_missing_receipt'] ?? false) === true) {
            if (PHP_SAPI !== 'cli') {
                throw new DomainException('A barreira de recuperação exige worker.');
            }
            $target = $this->targets($id)[0];
            $fence ??= fn (array $t): ?array => app(WhatsAppConnector::class)->fenceAbsentCommunityPermission($t['connection_id'], $t['target_id'], $t['entity_jid'], $t['params_sha256']);
            $sealed = $fence($target);
            if (!is_array($sealed) || ($sealed['status'] ?? '') !== 'rejected' || ($sealed['phase'] ?? '') !== 'fenced'
                || ($sealed['operationKey'] ?? '') !== $target['target_id'] || ($sealed['entityId'] ?? '') !== $target['entity_jid']
                || ($sealed['payloadSha256'] ?? '') !== $target['params_sha256']) {
                throw new DomainException('Não foi possível impedir a execução tardia da identidade original.');
            }
            $after = $this->recoverySnapshot($id, $user, $read, $receipt, ($approved['accept_partial_effects'] ?? false) === true);
            if (!hash_equals($this->hash($fresh), $this->hash($after))) {
                throw new DomainException('Estado mudou após a barreira de recuperação.');
            }
        }
        $pdo = LegacyDb::connection();
        LegacyDb::begin();
        try {
            app(CampaignOperationalState::class)->requireOperational($pdo, (int)$fresh['campaign_id']);
            app(WelcomeConfigurationGate::class)->lockConnection($pdo, $fresh['snapshot']['connection_id']);
            $query = $pdo->prepare('SELECT * FROM campaign_community_configurations WHERE operation_id=?'.(LegacyDb::supportsForUpdate() ? ' FOR UPDATE' : ''));
            $query->execute([$id]);
            $row = $query->fetch();
            if (!is_array($row) || $row['status'] !== 'applying' || $row['active_campaign_id'] === null
                || !hash_equals($fresh['targets_sha256'], $this->hash($this->targets($id)))
                || $this->hash($this->snapshot((int)$row['campaign_id'], $user)) !== $this->hash($fresh['snapshot'])) {
                throw new DomainException('Operação mudou; encerramento bloqueado.');
            }
            $consume();
            // Original uncertain receipt/children are retained verbatim for investigation.
            $pdo->prepare("UPDATE campaign_community_configurations SET status='rejected',active_campaign_id=NULL,active_connection_id=NULL,updated_at=CURRENT_TIMESTAMP WHERE operation_id=? AND status='applying'")->execute([$id]);
            $this->audit($row, 'community_configuration_recovery_closed', [
                'accepted_observations' => $fresh['observations'],'original_result' => 'uncertain',
                'policy' => 'preserve_observed_baseline_no_transport_no_local_apply']);
            LegacyDb::commit();
            return ['operation_id' => $id,'status' => 'recovery_closed','original_external_result' => 'uncertain','external_actions' => 0];
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                LegacyDb::rollBack();
            }throw $error;
        }
    }

    /**
     * Operator-only owner decision; not registered as an MCP tool. No WhatsApp mutations.
     * @return array<mixed>
     */
    public function acceptObservedPartial(string $id, int $user, string $decision, ?Closure $read = null, ?Closure $receipt = null): array
    {
        if (PHP_SAPI !== 'cli' || preg_match('/^[A-Za-z0-9._:-]{8,120}$/D', $decision) !== 1) {
            throw new DomainException('Decisão administrativa identificada obrigatória.');
        }
        $row = $this->row($id);
        if (!is_array($row)) {
            throw new DomainException('Operação não encontrada.');
        }
        $q = LegacyDb::connection()->prepare('SELECT user_id FROM clients WHERE id=?');
        $q->execute([$row['client_id']]);
        if ((int)$q->fetchColumn() !== $user) {
            throw new DomainException('Somente o proprietário pode aceitar efeitos parciais.');
        }
        if ($row['status'] === 'rejected') {
            $q = LegacyDb::connection()->prepare("SELECT context_json FROM security_audit_log WHERE event_name='community_configuration_partial_owner_decision' AND user_id=?");
            $q->execute([$user]);
            foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $json) {
                $context = json_decode($json, true);
                if (($context['decision_reference'] ?? null) === $decision && ($context['operation_hash'] ?? null) === hash('sha256', $id)) {
                    return ['operation_id' => $id,'status' => 'recovery_closed','original_external_result' => 'uncertain','external_actions' => 0];
                }
            }
            throw new DomainException('Não há decisão correspondente para repetir este encerramento.');
        }
        $snapshot = $this->recoverySnapshot($id, $user, $read, $receipt, true);
        if (($snapshot['fence_missing_receipt'] ?? false) === true) {
            throw new DomainException('Aceitação parcial exige recibo terminal observável.');
        }
        return $this->closeRecovery($user, $snapshot, function () use ($user, $row, $decision): void {
            app(AuditLogger::class)->recordStrict('community_configuration_partial_owner_decision', $user, [
                'client_id' => (int)$row['client_id'],'resource_type' => 'campaign','resource_id' => (int)$row['campaign_id'],
                'decision_reference' => $decision,'operation_hash' => hash('sha256', $row['operation_id']),'original_result' => 'uncertain']);
        }, $read, $receipt);
    }

    /** @return array<mixed>|false */
    public function pendingForUser(int $campaign, int $user): array|false
    {
        if (!is_array(app(CampaignRepository::class)->forUser($campaign, $user))) {
            return false;
        }
        $q = LegacyDb::connection()->prepare('SELECT operation_id FROM campaign_community_configurations WHERE active_campaign_id=?');
        $q->execute([$campaign]);
        $id = $q->fetchColumn();
        return is_string($id) ? $this->result($id) : false;
    }

    /**
     * GET-only reconciliation. Neither queued children nor welcome transport can be started here.
     * @return array<mixed>
     */
    public function observe(string $id, ?Closure $read = null, ?Closure $receipt = null, ?Closure $welcomeStatus = null): array
    {
        $row = $this->row($id);
        if (!is_array($row)) {
            throw new DomainException('Operação não encontrada.');
        }
        if (in_array($row['status'], ['completed','rejected'], true)) {
            return $this->result($id);
        }
        if (!$this->validIntent($row)) {
            return $this->result($id);
        }
        $read ??= fn (array $t): ?array => app(WhatsAppConnector::class)->communityPermissionState($t['connection_id'], $t['entity_jid']);
        $receipt ??= fn (array $t): ?array => app(WhatsAppConnector::class)->communityPermissionOperation($t['connection_id'], $t['target_id']);
        foreach ($this->targets($id) as $target) {
            if (!in_array($target['status'], ['dispatching','uncertain'], true)) {
                continue;
            }
            try {
                $remote = $receipt($target);
                $effective = $read($target);
            } catch (Throwable) {
                continue;
            }
            // New receipts prove that validation stopped before any transport.
            // Legacy uncertain receipts lack this proof and stay fenced.
            if (is_array($remote) && ($remote['status'] ?? '') === 'rejected'
                && ($remote['phase'] ?? '') === 'preflight'
                && ($remote['operationKey'] ?? '') === $target['target_id']
                && ($remote['entityId'] ?? '') === $target['entity_jid']
                && ($remote['payloadSha256'] ?? '') === $target['params_sha256']) {
                LegacyDb::connection()->prepare("UPDATE campaign_community_configuration_targets SET status='conflict',updated_at=CURRENT_TIMESTAMP WHERE target_id=? AND status IN ('dispatching','uncertain')")
                    ->execute([$target['target_id']]);
                continue;
            }
            if (!is_array($remote) || !is_array($effective) || !in_array($remote['status'] ?? '', ['completed','uncertain'], true)
                || ($remote['operationKey'] ?? '') !== $target['target_id'] || ($remote['entityType'] ?? '') !== 'community'
                || ($remote['entityId'] ?? '') !== $target['entity_jid'] || ($remote['payloadSha256'] ?? '') !== $target['params_sha256']
                || ($remote['operation']['stale'] ?? false) === true || ($effective['operation']['stale'] ?? false) === true
                || ($effective['entityId'] ?? '') !== $target['entity_jid']) {
                continue;
            }
            try {
                $matches = $this->permissions($effective['state'] ?? []) === $this->permissions(json_decode($target['desired_json'], true, 16, JSON_THROW_ON_ERROR));
            } catch (Throwable) {
                $matches = false;
            }
            if ($matches) {
                $this->completeTarget($row, $target);
            }
        }
        if (in_array($row['status'], ['welcome_dispatching','welcome_uncertain'], true)) {
            $welcomeStatus ??= fn (string $c): ?array => app(WhatsAppConnector::class)->welcomeAutomationsStatus($c);
            try {
                $remote = $welcomeStatus($row['connection_id']);
            } catch (Throwable) {
                $remote = null;
            }
            $rules = json_decode((string)$row['welcome_rules_json'], true, 32, JSON_THROW_ON_ERROR);
            if (is_array($remote) && $row['connector_revision'] !== null
                && (int)($remote['configurationRevision'] ?? 0) === (int)$row['connector_revision']
                && ($remote['configurationPending'] ?? true) === false && ($remote['configurationUncertain'] ?? true) === false
                && is_array($remote['automations'] ?? null) && $this->hash($remote['automations']) === $this->hash(app(WelcomeConfigurationGate::class)->normalize($rules))) {
                $this->finish($id);
            }
        }
        return $this->result($id);
    }

    /**
     * At most one new effect per pass; attempted stages are never transported again.
     * @return array<mixed>
     */
    public function processOne(string $id, ?Closure $read = null, ?Closure $apply = null, ?Closure $receipt = null, ?Closure $welcome = null, ?Closure $welcomeStatus = null): array
    {
        if (PHP_SAPI !== 'cli') {
            throw new LogicException('Execução exige worker.');
        }
        $this->observe($id, $read, $receipt, $welcomeStatus);
        $row = $this->row($id);
        if (in_array($row['status'], ['completed','rejected','welcome_dispatching','welcome_uncertain'], true)) {
            return $this->result($id);
        }
        if (!$this->authorized($row)) {
            return $this->result($id);
        }
        $pdo = LegacyDb::connection();
        if (in_array($row['status'], ['queued','applying'], true)
            && !$this->sameLocalSnapshot($this->snapshot((int)$row['campaign_id'], (int)$row['user_id']), json_decode($row['snapshot_json'], true, 32, JSON_THROW_ON_ERROR))) {
            throw new DomainException('Configuração divergente; nenhum novo efeito pode iniciar.');
        }
        foreach ($this->targets($id) as $target) {
            if ($target['status'] === 'completed') {
                continue;
            }
            if ($target['status'] !== 'queued') {
                return $this->result($id);
            }
            $reader = $read ?? fn (array $t): ?array => app(WhatsAppConnector::class)->communityPermissionState($t['connection_id'], $t['entity_jid']);
            try {
                $state = $reader($target);
            } catch (Throwable) {
                return $this->result($id);
            }
            if (!is_array($state) || ($state['entityId'] ?? '') !== $target['entity_jid'] || ($state['operation']['stale'] ?? false) === true) {
                return $this->result($id);
            }
            if ($this->permissions($state['state'] ?? []) !== $this->permissions(json_decode($target['expected_json'], true, 16, JSON_THROW_ON_ERROR))) {
                $pdo->prepare("UPDATE campaign_community_configuration_targets SET status='conflict',updated_at=CURRENT_TIMESTAMP WHERE target_id=? AND status='queued'")->execute([$target['target_id']]);
                return $this->result($id); // Partial effects remain reserved; no global rollback.
            }
            LegacyDb::begin();
            try {
                app(CampaignOperationalState::class)->requireOperational($pdo, (int)$row['campaign_id']);
                $currentParent = $this->row($id);
                if (!is_array($currentParent) || $currentParent['active_campaign_id'] === null
                    || !in_array($currentParent['status'], ['queued','applying'], true)) {
                    LegacyDb::rollBack();
                    return $this->result($id);
                }
                if (!$this->authorized($row)) {
                    LegacyDb::rollBack();
                    return $this->result($id);
                }
                $claim = $pdo->prepare("UPDATE campaign_community_configuration_targets SET status='dispatching',updated_at=CURRENT_TIMESTAMP WHERE target_id=? AND status='queued'");
                $claim->execute([$target['target_id']]);
                if ($claim->rowCount() !== 1) {
                    LegacyDb::rollBack();
                    return $this->result($id);
                }
                $pdo->prepare("UPDATE campaign_community_configurations SET status='applying',updated_at=CURRENT_TIMESTAMP WHERE operation_id=?")->execute([$id]);
                $this->audit($row, 'community_configuration_target_started', ['target_hash' => hash('sha256', $target['entity_jid'])]);
                LegacyDb::commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    LegacyDb::rollBack();
                }throw $e;
            }
            $apply ??= fn (array $t): ?array => app(WhatsAppConnector::class)->applyCommunityPermissions(
                $t['connection_id'],
                $t['entity_jid'],
                $t['target_id'],
                json_decode($t['expected_json'], true, 16, JSON_THROW_ON_ERROR),
                json_decode($t['desired_json'], true, 16, JSON_THROW_ON_ERROR)
            );
            try {
                if ($this->dispatchAllowed($target['connection_id'], $target['target_id'])) {
                    $apply($target);
                }
            } catch (Throwable $e) {
                Log::warning('Global community permissions uncertain: '.$e::class);
            }
            $pdo->prepare("UPDATE campaign_community_configuration_targets SET status='uncertain',updated_at=CURRENT_TIMESTAMP WHERE target_id=? AND status='dispatching'")->execute([$target['target_id']]);
            return $this->observe($id, $read, $receipt, $welcomeStatus);
        }
        // All community effects have observable receipts. Apply local capacity once under the same fence.
        if ($row['status'] !== 'welcome_queued') {
            LegacyDb::begin();
            try {
                app(CampaignOperationalState::class)->requireOperational($pdo, (int)$row['campaign_id']);
                $fresh = $this->row($id);
                if (!in_array($fresh['status'], ['queued','applying'], true)) {
                    LegacyDb::rollBack();
                    return $this->result($id);
                }
                $snapshot = json_decode($row['snapshot_json'], true, 32, JSON_THROW_ON_ERROR);
                if (!$this->sameLocalSnapshot($this->snapshot((int)$row['campaign_id'], (int)$row['user_id']), $snapshot)) {
                    throw new DomainException('Configuração local divergente; reconciliação necessária.');
                }
                $desired = json_decode($row['desired_json'], true, 16, JSON_THROW_ON_ERROR);
                if (!app(CampaignRepository::class)->updateCommunityConfiguration((int)$row['campaign_id'], (int)$row['user_id'], $desired['capacity'], $desired['settings'], null, $id)) {
                    throw new DomainException('Configuração não aplicada.');
                }
                $rules = app(CampaignRepository::class)->welcomeAutomationsForConnection($row['connection_id']);
                $pdo->prepare("UPDATE campaign_community_configurations SET status='welcome_queued',welcome_rules_json=?,updated_at=CURRENT_TIMESTAMP WHERE operation_id=?")
                    ->execute([json_encode($rules, JSON_THROW_ON_ERROR),$id]);
                $this->audit($row, 'community_configuration_local_applied');
                LegacyDb::commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    LegacyDb::rollBack();
                }throw $e;
            }
            return $this->result($id);
        }
        LegacyDb::begin();
        try {
            app(CampaignOperationalState::class)->requireOperational($pdo, (int)$row['campaign_id']);
            $claim = $pdo->prepare("UPDATE campaign_community_configurations SET status='welcome_dispatching',updated_at=CURRENT_TIMESTAMP WHERE operation_id=? AND status='welcome_queued'");
            $claim->execute([$id]);
            if ($claim->rowCount() !== 1 || !$this->authorized($row)) {
                LegacyDb::rollBack();
                return $this->result($id);
            }
            LegacyDb::commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                LegacyDb::rollBack();
            }throw $e;
        }
        $rules = json_decode($row['welcome_rules_json'], true, 32, JSON_THROW_ON_ERROR);
        $welcome ??= fn (string $c, array $rules, string $op): ?array => app(WhatsAppConnector::class)->configureWelcomeAutomations($c, $rules, null, $op);
        try {
            $welcome($row['connection_id'], $rules, $id);
        } catch (Throwable $e) {
            Log::warning('Global welcome configuration uncertain: '.$e::class);
        }
        $pdo->prepare("UPDATE campaign_community_configurations SET status='welcome_uncertain',updated_at=CURRENT_TIMESTAMP WHERE operation_id=? AND status='welcome_dispatching'")->execute([$id]);
        return $this->observe($id, $read, $receipt, $welcomeStatus);
    }

    public function dispatchAllowed(string $connection, string $targetId): bool
    {
        $q = LegacyDb::connection()->prepare('SELECT p.*,t.status AS target_status FROM campaign_community_configurations p JOIN campaign_community_configuration_targets t ON t.operation_id=p.operation_id WHERE t.target_id=? AND t.connection_id=?');
        $q->execute([$targetId,$connection]);
        $row = $q->fetch();
        return is_array($row) && $row['target_status'] === 'dispatching' && $row['status'] === 'applying'
            && $row['active_connection_id'] === $connection && $this->authorized($row);
    }

    /** @param array<mixed> $row */
    public function authorized(array $row): bool
    {
        if (!$this->validIntent($row)) {
            return false;
        }
        $current = app(CampaignRepository::class)->forUser((int)$row['campaign_id'], (int)$row['user_id']);
        if (!is_array($current) || (int)$current['client_id'] !== (int)$row['client_id'] || rtrim((string)$current['whatsapp_connection_id']) !== $row['connection_id']) {
            return false;
        }
        $q = LegacyDb::connection()->prepare('SELECT client_id,connection_status FROM whatsapp_accounts WHERE connection_id=?');
        $q->execute([$row['connection_id']]);
        $account = $q->fetch();
        if (!is_array($account) || (int)$account['client_id'] !== (int)$row['client_id'] || $account['connection_status'] !== 'connected') {
            return false;
        }
        $q = LegacyDb::connection()->prepare('SELECT plan_code FROM users WHERE id=?');
        $q->execute([$row['user_id']]);
        if (!InstallationPolicy::allows('campaigns')) {
            return false;
        }
        if ($row['authorization_id'] === null) {
            return true;
        } // Authenticated panel submission, already validated and audited.

        try {
            app(McpCampaignGate::class)->requireClient((int)$row['user_id'], (int)$row['authorization_id'], (int)$row['client_id'], McpCampaignGate::SCOPE_CONFIGURE_COMMUNITIES);
            return true;
        } catch (DomainException) {
            return false;
        }
    }

    public function assertConnectionAvailable(PDO $pdo, string $connection, ?string $own = null): void
    {
        if (!$this->tableExists($pdo)) {
            return;
        }
        $q = $pdo->prepare('SELECT operation_id FROM campaign_community_configurations WHERE active_connection_id=?');
        $q->execute([$connection]);
        $id = $q->fetchColumn();
        if ($id !== false && $id !== $own) {
            throw new DomainException('Há configuração global de comunidades pendente nesta conexão.');
        }
    }

    public function assertCampaignAvailable(PDO $pdo, int $campaign, ?string $own = null): void
    {
        if (!$this->tableExists($pdo)) {
            return;
        }
        $q = $pdo->prepare('SELECT operation_id FROM campaign_community_configurations WHERE active_campaign_id=?');
        $q->execute([$campaign]);
        $id = $q->fetchColumn();
        if ($id !== false && $id !== $own) {
            throw new DomainException('Há configuração global de comunidades pendente nesta campanha.');
        }
    }

    public function hasBlockingJid(string $jid): bool
    {
        $pdo = LegacyDb::connection();
        if (!$this->tableExists($pdo)) {
            return false;
        }
        $q = $pdo->prepare('SELECT 1 FROM campaign_community_configuration_targets t JOIN campaign_community_configurations p ON p.operation_id=t.operation_id WHERE t.entity_jid=? AND p.active_campaign_id IS NOT NULL');
        $q->execute([$jid]);
        return $q->fetchColumn() !== false;
    }

    private function tableExists(PDO $pdo): bool
    {
        if (LegacyDb::isSqlite()) {
            return $pdo->query("SELECT 1 FROM sqlite_master WHERE name='campaign_community_configurations'")->fetchColumn() !== false;
        }
        $sql = "SELECT 1 FROM information_schema.tables WHERE table_schema=current_schema() AND table_name='campaign_community_configurations'";
        return $pdo->query($sql)->fetchColumn() !== false;
    }

    /**
     * @param array<mixed> $value
     * @return array<mixed>
     */
    private function permissions(array $value): array
    {
        if (!is_bool($value['announce'] ?? null)) {
            throw new InvalidArgumentException('Permissões inválidas.');
        }
        $announce = $value['announce'];
        $value['announce'] = true;
        $value['generalChatEnabled'] = false;
        $value = $this->settings(array_intersect_key($value, array_flip(['announce','locked','memberAddMode','joinApproval','generalChatEnabled','groupCreationMode'])));
        return ['announce' => $announce,'locked' => $value['locked'],'memberAddMode' => $value['memberAddMode'],
            'joinApproval' => $value['joinApproval'],'groupCreationMode' => $value['groupCreationMode']];
    }
    /**
     * @param array<mixed> $a
     * @param array<mixed> $b
     */
    private function sameLocalSnapshot(array $a, array $b): bool
    {
        // The reservation itself changes this marker, not the approved business configuration.
        unset($a['active_operation_id'],$b['active_operation_id']);
        return $this->hash($a) === $this->hash($b);
    }
    /** @param array<mixed> $row */
    private function validIntent(array $row): bool
    {
        try {
            $snapshot = json_decode($row['snapshot_json'], true, 32, JSON_THROW_ON_ERROR);
            $desired = json_decode($row['desired_json'], true, 16, JSON_THROW_ON_ERROR);
            $children = [];
            foreach ($this->targets($row['operation_id']) as $child) {
                $children[$child['entity_jid']] = $child;
            }
            if (count($children) !== count($snapshot['targets'])) {
                return false;
            }
            $targets = [];
            foreach ($snapshot['targets'] as $target) {
                $child = $children[$target['entity_jid']] ?? null;
                if (!is_array($child) || $child['connection_id'] !== $target['connection_id']) {
                    return false;
                }
                $expected = $this->permissions(json_decode($child['expected_json'], true, 16, JSON_THROW_ON_ERROR));
                $wanted = $this->permissions(json_decode($child['desired_json'], true, 16, JSON_THROW_ON_ERROR));
                if (!hash_equals($child['params_sha256'], hash('sha256', json_encode(['expected' => $expected,'desired' => $wanted], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)))) {
                    return false;
                }
                if ($wanted !== $this->permissions($desired['settings'])) {
                    return false;
                }
                $targets[] = [...$target,'expected' => $expected,'desired' => $wanted];
            }
            $prepared = ['snapshot' => $snapshot,'revision' => $this->hash($snapshot),'capacity' => $desired['capacity'],'settings' => $desired['settings'],'targets' => $targets];
            if (!hash_equals($row['params_sha256'], $this->hash($prepared))) {
                return false;
            }
            if ($row['authorization_id'] !== null) {
                $q = LegacyDb::connection()->prepare('SELECT params_sha256 FROM mcp_operation_approvals WHERE id=? AND authorization_id=? AND user_id=? AND client_id=? AND scope=? AND tool_name=?');
                $q->execute([$row['operation_id'],$row['authorization_id'],$row['user_id'],$row['client_id'],McpCampaignGate::SCOPE_CONFIGURE_COMMUNITIES,'grupizo_campaign_community_configuration_update']);
                $approved = $q->fetchColumn();
                if (!is_string($approved) || !hash_equals($approved, hash('sha256', json_encode(app(WelcomeConfigurationGate::class)->canonical($prepared), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)))) {
                    return false;
                }
            }
            return true;
        } catch (Throwable) {
            return false;
        }
    }
    private function metadataPending(PDO $pdo, string $jid): bool
    {
        $q = $pdo->prepare("SELECT 1 FROM mcp_group_metadata_edits e JOIN whatsapp_group_catalog g ON g.id=e.catalog_id WHERE g.group_jid=? AND e.status NOT IN ('completed','rejected')");
        $q->execute([$jid]);
        return $q->fetchColumn() !== false;
    }
    /** @return array<mixed>|false */
    public function row(string $id): array|false
    {
        $this->identity($id);
        $q = LegacyDb::connection()->prepare('SELECT * FROM campaign_community_configurations WHERE operation_id=?');
        $q->execute([$id]);
        return $q->fetch();
    }
    private function identity(string $id): void
    {
        if (preg_match('/^[a-f0-9]{48}$/D', $id) !== 1) {
            throw new InvalidArgumentException('Identidade inválida.');
        }
    }
    /** @return array<mixed> */
    private function targets(string $id): array
    {
        $q = LegacyDb::connection()->prepare('SELECT * FROM campaign_community_configuration_targets WHERE operation_id=? ORDER BY entity_jid');
        $q->execute([$id]);
        return $q->fetchAll();
    }
    /** @return array<mixed> */
    public function result(string $id): array
    {
        $row = $this->row($id);
        if (!is_array($row)) {
            throw new DomainException('Operação não encontrada.');
        }return ['operation_id' => $id,'campaign_id' => (int)$row['campaign_id'],'status' => $row['status'],'communities' => array_map(fn (array $t): array => ['community_id' => $t['entity_jid'],'status' => $t['status']], $this->targets($id))];
    }
    /**
     * @param array<mixed> $row
     * @param array<mixed> $target
     */
    private function completeTarget(array $row, array $target): void
    {
        $pdo = LegacyDb::connection();
        LegacyDb::begin();
        try {
            $parent = $pdo->prepare('SELECT status,active_campaign_id FROM campaign_community_configurations WHERE operation_id=?'.(LegacyDb::supportsForUpdate() ? ' FOR UPDATE' : ''));
            $parent->execute([$row['operation_id']]);
            $fresh = $parent->fetch();
            if (!is_array($fresh) || $fresh['active_campaign_id'] === null || in_array($fresh['status'], ['completed','rejected'], true)) {
                LegacyDb::rollBack();
                return;
            }
            $q = $pdo->prepare("UPDATE campaign_community_configuration_targets SET status='completed',updated_at=CURRENT_TIMESTAMP WHERE target_id=? AND status IN ('dispatching','uncertain')");
            $q->execute([$target['target_id']]);
            if ($q->rowCount() === 1) {
                $this->audit($row, 'community_configuration_target_observed', ['target_hash' => hash('sha256', $target['entity_jid'])]);
            }LegacyDb::commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                LegacyDb::rollBack();
            }throw $e;
        }
    }
    private function finish(string $id): void
    {
        $pdo = LegacyDb::connection();
        LegacyDb::begin();
        try {
            $row = $this->row($id);
            $q = $pdo->prepare("UPDATE campaign_community_configurations SET status='completed',active_campaign_id=NULL,active_connection_id=NULL,updated_at=CURRENT_TIMESTAMP WHERE operation_id=? AND status IN ('welcome_dispatching','welcome_uncertain')");
            $q->execute([$id]);
            if ($q->rowCount() === 1) {
                $this->audit($row, 'community_configuration_completed');
            }LegacyDb::commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                LegacyDb::rollBack();
            }throw $e;
        }
    }
    /**
     * @param array<mixed> $extra
     * @param array<mixed> $row
     */
    private function audit(array $row, string $event, array $extra = []): void
    {
        app(AuditLogger::class)->recordStrict($event, (int)$row['user_id'], [...$extra,'client_id' => (int)$row['client_id'],'resource_type' => 'campaign','resource_id' => (int)$row['campaign_id'],
            'mcp_grant_id' => $row['authorization_id'] === null ? null : (int)$row['authorization_id'],
            'mcp_tool' => $row['authorization_id'] === null ? null : 'grupizo_campaign_community_configuration_update',
            'source' => $row['authorization_id'] === null ? 'panel' : 'mcp','operation_hash' => hash('sha256', $row['operation_id']),'params_sha256' => $row['params_sha256']]);
    }
}
