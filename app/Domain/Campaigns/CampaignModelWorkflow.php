<?php

declare(strict_types=1);

namespace App\Domain\Campaigns;

use App\Domain\Accounts\InstallationPolicy;
use App\Domain\Campaigns\Support\McpCampaignGate;
use App\Domain\Media\ManagedMedia;
use App\Domain\Security\AuditLogger;
use App\Domain\WhatsApp\WhatsAppAccountRepository;
use App\Domain\WhatsApp\WhatsAppConnector;
use App\Domain\Workers\WorkerRuntime;
use App\Support\LegacyDb;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use PDO;
use Throwable;

/** Shared model validation and domain adapter. Only CLI workers may run transport. */
final class CampaignModelWorkflow
{
    public function __construct(
        private ?Closure $cancel = null,
        private ?Closure $inspectJob = null,
        private ?Closure $create = null,
        private ?Closure $inspectOperation = null
    ) {
    }

    /**
     * @param array<mixed> $campaign
     * @return array<mixed>
     */
    public static function settings(array $campaign): array
    {
        $s = json_decode((string)($campaign['community_settings'] ?? '{}'), true) ?? [];
        return ['announce' => true,'locked' => ($s['locked'] ?? true) === true,
            'memberAddMode' => ($s['memberAddMode'] ?? '') === 'all_member_add' ? 'all_member_add' : 'admin_add',
            'joinApproval' => ($s['joinApproval'] ?? '') === 'off' ? 'off' : 'on',
            'generalChatEnabled' => ($s['generalChatEnabled'] ?? false) === true,
            'groupCreationMode' => ($s['groupCreationMode'] ?? '') === 'anyone' ? 'anyone' : 'admins'];
    }

    public static function assertAvailable(PDO $pdo, int $campaignId, ?string $own = null, ?string $configurationOperationId = null): void
    {
        app(CampaignCommunityConfigurationWorkflow::class)->assertCampaignAvailable($pdo, $campaignId, $configurationOperationId);
        // Lightweight SQLite fixtures for legacy repository methods have no workflow tables.
        if (LegacyDb::isSqlite() && !$pdo->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='campaign_model_transitions'")->fetchColumn()) {
            return;
        }
        $q = $pdo->prepare('SELECT operation_id FROM campaign_model_transitions WHERE active_campaign_id=?');
        $q->execute([$campaignId]);
        $id = $q->fetchColumn();
        if ($id !== false && $id !== $own) {
            throw new DomainException('Aguarde a confirmação da alteração anterior do modelo.');
        }
    }

    public static function hasBlockingJid(string $jid): bool
    {
        if (app(CampaignCommunityConfigurationWorkflow::class)->hasBlockingJid($jid)) {
            return true;
        }
        $pdo = LegacyDb::connection();
        if (LegacyDb::isSqlite() && !$pdo->query("SELECT 1 FROM sqlite_master WHERE name='campaign_model_transitions'")->fetchColumn()) {
            return false;
        }
        $q = $pdo->prepare('SELECT 1 FROM campaign_model_transitions t JOIN campaign_community_instances i ON i.campaign_id=t.active_campaign_id WHERE i.community_jid=?');
        $q->execute([$jid]);
        return $q->fetchColumn() !== false;
    }

    /**
     * Pure local validation; no configuration writes or connector calls.
     * @param array<mixed> $input
     * @return array<mixed>
     */
    public static function snapshot(int $campaignId, int $userId, array $input): array
    {
        $campaign = app(CampaignRepository::class)->forUser($campaignId, $userId);
        if (!is_array($campaign)) {
            throw new DomainException('Campanha não autorizada.');
        }
        $q = LegacyDb::connection()->prepare('SELECT plan_code FROM users WHERE id=?');
        $q->execute([$userId]);
        if (!InstallationPolicy::allows('campaigns')) {
            throw new DomainException('O modelo de comunidade exige o plano Plus.');
        }
        $mode = $input['mode'] ?? 'now';
        if (!in_array($mode, ['now','scheduled','draft','cancel'], true)) {
            throw new DomainException('Modo do modelo inválido.');
        }
        $name = trim(preg_replace('/\s+#\d+\s*$/u', '', trim((string)($input['name'] ?? ''))) ?? '');
        $description = trim((string)($input['description'] ?? ''));
        if (mb_strlen($name) < 2 || mb_strlen($name) > 120 || preg_match('/[\p{C}]/u', $name)
            || mb_strlen($description) > 1000 || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', $description)) {
            throw new DomainException('Nome ou descrição do modelo inválido.');
        }
        $capacity = $input['capacity'] ?? (int)$campaign['group_capacity'];
        $settings = $input['settings'] ?? self::settings($campaign);
        if (is_array($settings)) {
            foreach (['locked','memberAddMode','joinApproval'] as $field) {
                if (array_key_exists($field, $settings) && $settings[$field] !== self::settings($campaign)[$field]) {
                    throw new DomainException('O modelo não pode alterar uma permissão de grupo na comunidade-pai: '.$field);
                }
            }
        }
        if (!is_int($capacity) || $capacity < 10 || $capacity > 10000 || !is_array($settings)
            || ($settings['announce'] ?? null) !== true || !is_bool($settings['locked'] ?? null) || !is_bool($settings['generalChatEnabled'] ?? null)
            || !in_array($settings['memberAddMode'] ?? null, ['admin_add','all_member_add'], true)
            || !in_array($settings['joinApproval'] ?? null, ['on','off'], true)
            || !in_array($settings['groupCreationMode'] ?? null, ['admins','anyone'], true)) {
            throw new DomainException('Configuração do modelo inválida.');
        }
        $settings = array_intersect_key($settings, self::settings($campaign));
        ksort($settings);
        $scheduled = $mode === 'scheduled' ? app(CampaignScheduleDate::class)->parseBroadcastSchedule((string)($input['scheduled_at'] ?? ''))->setTimezone(new DateTimeZone('UTC'))->format(DATE_ATOM) : 'immediate';
        $draftId = $input['draft_id'] ?? null;
        $scheduleId = $input['schedule_id'] ?? null;
        if ($mode === 'cancel' && $scheduleId === null) {
            throw new DomainException('Agendamento de origem obrigatório.');
        }
        if ($draftId !== null && $scheduleId !== null) {
            throw new DomainException('Origem do modelo ambígua.');
        }
        $source = null;
        if ($draftId !== null) {
            if (!is_int($draftId) || $draftId < 1) {
                throw new DomainException('Rascunho inválido.');
            }$source = app(CampaignRepository::class)->communityTemplateDraftForUser($draftId, $campaignId, $userId);
        }
        if ($scheduleId !== null) {
            if (!is_int($scheduleId) || $scheduleId < 1) {
                throw new DomainException('Agendamento inválido.');
            }$source = app(CampaignRepository::class)->scheduledCommunityTemplateUpdateForUser($scheduleId, $campaignId, $userId);
        }
        if (($draftId !== null || $scheduleId !== null) && !is_array($source)) {
            throw new DomainException('Modelo de origem indisponível.');
        }
        $image = $input['image_path'] ?? ($source['model_image_path'] ?? null);
        $hash = null;
        if ($image !== null && $image !== '') {
            $image = app(ManagedMedia::class)->resolveStoredPath($image, 'campaign-community-uploads');
            $info = is_string($image) ? @getimagesize($image) : false;
            if (!is_string($image) || !is_array($info) || filesize($image) > 5 * 1024 * 1024 || !in_array($info['mime'], ['image/jpeg','image/png','image/webp'], true)) {
                throw new DomainException('Imagem do modelo inválida.');
            }
            $hash = hash_file('sha256', $image);
        } else {
            $image = null;
        }
        $instances = array_values(array_filter(
            app(CampaignRepository::class)->communityInstancesForUser($campaignId, $userId),
            static fn (array $r): bool => in_array($r['status'], ['active','full'], true) && !empty($r['community_jid'])
        ));
        usort($instances, static fn ($a, $b) => $a['id'] <=> $b['id']);
        $targets = array_map(static fn ($r) => ['id' => (int)$r['id'],'communityId' => $r['community_jid'],'sequence' => (int)$r['community_sequence']], $instances);
        $instanceId = $input['instance_id'] ?? null;
        if ($instanceId !== null) {
            if (!is_int($instanceId) || $mode !== 'now' || $draftId !== null || $scheduleId !== null) {
                throw new DomainException('Edição individual inválida.');
            }
            $targets = array_values(array_filter($targets, static fn ($r) => $r['id'] === $instanceId));
            if (count($targets) !== 1) {
                throw new DomainException('Comunidade não autorizada.');
            }
        }
        $connection = (string)($campaign['whatsapp_connection_id'] ?? '');
        if ($targets !== [] && !in_array($mode, ['draft','cancel'], true)) {
            $a = app(WhatsAppAccountRepository::class)->findOwnedByConnectionId($connection, $userId);
            if (!is_array($a) || ($a['connection_status'] ?? null) !== 'connected') {
                throw new DomainException('Conexão do modelo indisponível.');
            }
        }
        if ($mode === 'scheduled' && $targets === []) {
            throw new DomainException('Nenhuma comunidade disponível para agendamento.');
        }
        if ($mode === 'draft' && $targets === []) {
            throw new DomainException('Nenhuma comunidade disponível para o rascunho do modelo.');
        }
        return ['request_hash' => hash('sha256', json_encode($input, JSON_THROW_ON_ERROR)), 'client_id' => (int)$campaign['client_id'],'revision' => (int)($campaign['community_template_revision'] ?? 0),
            'previous_settings' => self::settings($campaign),'previous_capacity' => (int)$campaign['group_capacity'],
            'name' => $name,'description' => $description,'image_path' => $image,'image_hash' => $hash,'capacity' => $capacity,
            'settings' => $settings,'mode' => $mode,'scheduled_at' => $scheduled,'draft_id' => $draftId,'schedule_id' => $scheduleId,
            'source_revision' => $source === null ? null : hash('sha256', json_encode($source, JSON_THROW_ON_ERROR)),
            'instance_id' => $instanceId,'targets' => $targets,'connection_id' => $connection,'transport_required' => $targets !== [] && !in_array($mode, ['draft','cancel'], true)];
    }

    /**
     * @param null|array<mixed> $authorization
     * @param null|array<mixed> $expected
     * @param array<mixed> $input
     * @return array<mixed>
     */
    public static function submit(int $campaignId, int $userId, array $input, string $operationId, ?array $expected = null, ?array $authorization = null): array
    {
        $pdo = LegacyDb::connection();
        $own = !$pdo->inTransaction();
        if ($own) {
            LegacyDb::begin();
        }
        try {
            $q = $pdo->prepare('SELECT id FROM campaigns WHERE id=?'.(LegacyDb::supportsForUpdate() ? ' FOR UPDATE' : ''));
            $q->execute([$campaignId]);
            $replay = $pdo->prepare('SELECT snapshot_json FROM campaign_model_transitions WHERE operation_id=? AND campaign_id=? AND user_id=?');
            $replay->execute([$operationId,$campaignId,$userId]);
            $stored = $replay->fetchColumn();
            if ($stored !== false) {
                $saved = json_decode($stored, true);
                if (($saved['request_hash'] ?? null) !== hash('sha256', json_encode($input, JSON_THROW_ON_ERROR)) || ($saved['authorization'] ?? null) != $authorization) {
                    throw new DomainException('Parâmetros divergentes na repetição.');
                }
                if ($authorization === null) {
                    (new self())->protocol()->completeLocalOnly($operationId);
                }
                if ($own) {
                    LegacyDb::commit();
                }
                return self::publicStatus($operationId, $campaignId, $userId);
            }
            $snapshot = self::snapshot($campaignId, $userId, $input);
            if ($expected !== null && $snapshot !== $expected) {
                throw new DomainException('O modelo mudou. Revise e aprove novamente.');
            }
            $snapshot['authorization'] = $authorization;
            $q = $pdo->prepare('SELECT snapshot_json FROM campaign_model_transitions WHERE operation_id=? AND campaign_id=? AND user_id=?');
            $q->execute([$operationId,$campaignId,$userId]);
            $existing = $q->fetchColumn();
            if ($existing !== false) {
                if (json_decode($existing, true) != $snapshot) {
                    throw new DomainException('Parâmetros divergentes na repetição.');
                }if ($own) {
                    LegacyDb::commit();
                }return self::publicStatus($operationId, $campaignId, $userId);
            }
            self::assertAvailable($pdo, $campaignId);
            foreach ($snapshot['targets'] as $target) {
                // Share the catalog lock with metadata/photo intent creation.
                $catalog = $pdo->prepare('SELECT id FROM whatsapp_group_catalog WHERE group_jid=? ORDER BY id'.(LegacyDb::supportsForUpdate() ? ' FOR UPDATE' : ''));
                $catalog->execute([$target['communityId']]);
                foreach ($catalog->fetchAll(PDO::FETCH_COLUMN) as $catalogId) {
                    $pending = $pdo->prepare("SELECT 1 FROM mcp_group_metadata_edits WHERE catalog_id=? AND status IN ('pending','dispatching','uncertain')");
                    $pending->execute([$catalogId]);
                    if ($pending->fetchColumn() !== false) {
                        throw new DomainException('Aguarde a edição individual da comunidade.');
                    }
                }
                $pending = $pdo->prepare('SELECT 1 FROM mcp_group_photo_edits WHERE entity_jid=? AND active_catalog_id IS NOT NULL');
                $pending->execute([$target['communityId']]);
                if ($pending->fetchColumn() !== false) {
                    throw new DomainException('Aguarde a confirmação da foto da comunidade.');
                }
            }
            app(CampaignWhatsAppAccountRepository::class)->assertCampaignWelcomeAvailable($pdo, $campaignId);
            CampaignGroupProvisionWorkflow::assertNoPending($pdo, $campaignId);
            $q = $pdo->prepare("SELECT id,connector_job_id,status FROM campaign_community_model_updates WHERE campaign_id=? AND status IN ('scheduled','retrying','sending','unconfirmed') ORDER BY id");
            $q->execute([$campaignId]);
            $previous = [];
            foreach ($q->fetchAll() as $job) {
                if ($snapshot['instance_id'] !== null) {
                    throw new DomainException('Resolva o modelo agendado antes de editar uma comunidade individualmente.');
                }
                if ($snapshot['mode'] === 'cancel' && (int)$job['id'] !== $snapshot['schedule_id']) {
                    continue;
                }
                if ($snapshot['mode'] === 'draft' && $snapshot['schedule_id'] === null) {
                    continue;
                }
                if (!in_array($job['status'], ['scheduled','retrying'], true) || empty($job['connector_job_id'])) {
                    throw new DomainException('Uma atualização anterior exige reconciliação antes da substituição.');
                }
                $previous[] = ['connection_id' => $snapshot['connection_id'],'job_id' => $job['connector_job_id'],'record_id' => (int)$job['id']];
            }
            CampaignModelTransition::reserve($pdo, $operationId, $campaignId, $userId, $snapshot, $previous);
            app(AuditLogger::class)->recordStrict('campaign_model_transition_requested', $userId, ['campaign_id' => $campaignId,'operation_hash' => hash('sha256', $operationId),'targets' => count($snapshot['targets'])]);
            $completedLocally = $authorization === null && (new self())->protocol()->completeLocalOnly($operationId);
            if ($own) {
                LegacyDb::commit();
            }
        } catch (Throwable $e) {
            if ($own && $pdo->inTransaction()) {
                LegacyDb::rollBack();
            }throw $e;
        }
        if (!$completedLocally) {
            app(WorkerRuntime::class)->signal($authorization === null ? PanelCommunityQueue::NAME : 'mcp-write', $operationId);
        }
        return self::publicStatus($operationId, $campaignId, $userId);
    }

    /** @return array<mixed> */
    public static function pending(): array
    {
        return LegacyDb::connection()->query("SELECT operation_id FROM campaign_model_transitions WHERE stage<>'completed' OR new_job_id IS NOT NULL ORDER BY updated_at,operation_id LIMIT 20")->fetchAll(PDO::FETCH_COLUMN);
    }

    public static function hasPendingForUser(int $campaignId, int $userId): bool
    {
        if (!is_array(app(CampaignRepository::class)->forUser($campaignId, $userId))) {
            return false;
        }
        $q = LegacyDb::connection()->prepare('SELECT 1 FROM campaign_model_transitions WHERE active_campaign_id=?');
        $q->execute([$campaignId]);
        return $q->fetchColumn() !== false;
    }

    public static function latestApplicationWasRejected(int $campaignId, int $userId): bool
    {
        $query = LegacyDb::connection()->prepare(
            'SELECT stage, last_error FROM campaign_model_transitions WHERE campaign_id=? AND user_id=? '
            . 'ORDER BY created_at DESC, operation_id DESC LIMIT 1'
        );
        $query->execute([$campaignId, $userId]);
        $latest = $query->fetch(PDO::FETCH_ASSOC);

        return is_array($latest) && $latest['stage'] === 'failed'
            && $latest['last_error'] === WhatsAppConnector::MODEL_REJECTED_BEFORE_RESERVATION;
    }

    /** @return array<mixed> */
    public function processOne(string $operationId): array
    {
        $row = $this->protocol()->processOne($operationId);
        if ($row['stage'] === 'completed' && $row['new_job_id'] !== null) {
            $s = json_decode($row['snapshot_json'], true);
            $inspect = $this->inspectJob ?? static fn ($j) => app(WhatsAppConnector::class)->communityModelUpdateStatus($j['connection_id'], $j['job_id']);
            $receipt = $inspect(['connection_id' => $s['connection_id'],'job_id' => $row['new_job_id']]);
            if (is_array($receipt) && ($receipt['id'] ?? null) === $row['new_job_id']
                && (!array_key_exists('scheduledAt', $receipt) || CampaignModelTransition::validSchedule($receipt['scheduledAt']))) {
                $stored = json_decode($row['receipt_json'] ?? '{}', true, 64, JSON_THROW_ON_ERROR);
                if (!array_key_exists('scheduledAt', $receipt) && isset($stored['scheduledAt'])) {
                    $receipt['scheduledAt'] = $stored['scheduledAt'];
                }
                if (($s['instance_id'] ?? null) !== null) {
                    $this->applyInstanceReceipt($row, $s, $receipt);
                } else {
                    app(CampaignRepository::class)->synchronizeCommunityTemplateUpdateFromConnectorJob($s['connection_id'], $receipt);
                }
                LegacyDb::connection()->prepare('UPDATE campaign_model_transitions SET receipt_json=? WHERE operation_id=?')->execute([json_encode($receipt, JSON_THROW_ON_ERROR),$operationId]);
            }
        }
        LegacyDb::connection()->prepare('UPDATE campaign_model_transitions SET updated_at=CURRENT_TIMESTAMP WHERE operation_id=?')->execute([$operationId]);
        return self::publicStatus($operationId, (int)$row['campaign_id'], (int)$row['user_id']);
    }

    /** @param array<mixed> $row */
    public static function authorized(array $row): bool
    {
        $s = json_decode($row['snapshot_json'], true);
        $c = app(CampaignRepository::class)->forUser((int)$row['campaign_id'], (int)$row['user_id']);
        if (!is_array($c) || (int)$c['client_id'] !== $s['client_id']) {
            return false;
        }
        if (($s['authorization'] ?? null) === null) {
            return true;
        }
        if (!(bool) config('grupizo.mcp.write_campaign_model_enabled', false) || !(bool) config('grupizo.mcp.write_approvals_enabled', false)) {
            return false;
        }

        try {
            app(McpCampaignGate::class)->requireClient((int)$row['user_id'], (int)$s['authorization']['grant_id'], (int)$s['client_id'], McpCampaignGate::SCOPE_CAMPAIGN_MODEL_EDIT, [McpCampaignGate::SCOPE_CAMPAIGN_MODEL_EDIT]);
            return true;
        } catch (DomainException) {
            return false;
        }
    }

    public function protocol(): CampaignModelTransition
    {
        return new CampaignModelTransition(
            LegacyDb::connection(),
            $this->cancel ?? static fn ($job) => app(WhatsAppConnector::class)->cancelCommunityModelUpdate($job['connection_id'], $job['job_id']),
            $this->inspectJob ?? static fn ($job) => app(WhatsAppConnector::class)->communityModelUpdateStatus($job['connection_id'], $job['job_id']),
            $this->create ?? static function ($row) {
                $s = json_decode($row['snapshot_json'], true);
                if ($s['image_path'] !== null && !hash_equals($s['image_hash'], (string)hash_file('sha256', $s['image_path']))) {
                    throw new DomainException('Imagem alterada após aprovação.');
                }
                $connector = app(WhatsAppConnector::class);
                $connector->scheduleCommunityModelUpdate($s['connection_id'], array_map(static fn ($r) => ['communityId' => $r['communityId'],'communityName' => $s['name'].' #'.$r['sequence']], $s['targets']), $s['description'], $s['image_path'], $s['scheduled_at'], $row['operation_id'], $s['image_hash']);

                return ($connector->lastError()['status_code'] ?? null) === 422
                    && ($connector->lastError()['code'] ?? null) === WhatsAppConnector::MODEL_REJECTED_BEFORE_RESERVATION;
            },
            $this->inspectOperation ?? static function ($row) {
                $s = json_decode($row['snapshot_json'], true);
                $connector = app(WhatsAppConnector::class);
                if (!is_string($s['connection_id'] ?? null) || $s['connection_id'] === '') {
                    return null;
                }
                $receipt = $connector->communityModelOperationStatus($s['connection_id'], $row['operation_id']);

                return $connector->modelOperationIsMissing() ? false : $receipt;
            },
            self::authorized(...),
            self::apply(...)
        );
    }

    /** @param array<mixed> $row */
    public static function apply(PDO $pdo, array $row): void
    {
        $s = json_decode($row['snapshot_json'], true);
        $id = (int)$row['campaign_id'];
        $uid = (int)$row['user_id'];
        $q = $pdo->prepare('SELECT * FROM campaigns WHERE id=?'.(LegacyDb::supportsForUpdate() ? ' FOR UPDATE' : ''));
        $q->execute([$id]);
        $campaign = $q->fetch();
        if (!is_array($campaign) || (int)$campaign['community_template_revision'] !== $s['revision'] || self::settings($campaign) != $s['previous_settings'] || (int)$campaign['group_capacity'] !== $s['previous_capacity']) {
            throw new DomainException('Revisão do modelo divergente; reconciliação necessária.');
        }
        if (($s['instance_id'] ?? null) !== null) {
            app(AuditLogger::class)->recordStrict('campaign_instance_model_registered', $uid, ['campaign_id' => $id,'instance_id' => $s['instance_id'],'operation_hash' => hash('sha256', $row['operation_id'])]);
            return;
        }
        foreach (json_decode($row['previous_jobs_json'], true) as $old) {
            $pdo->prepare("UPDATE campaign_community_model_updates SET status='cancelled',completed_at=CURRENT_TIMESTAMP WHERE id=? AND campaign_id=? AND connector_job_id=?")->execute([$old['record_id'],$id,$old['job_id']]);
        }
        $record = $s['schedule_id'] ?? $s['draft_id'];
        if ($s['targets'] !== [] && $s['mode'] !== 'cancel') {
            $receipt = json_decode($row['receipt_json'] ?? '{}', true);
            $date = $s['mode'] === 'draft' ? null : app(CampaignScheduleDate::class)->campaignScheduleStorageDate(new DateTimeImmutable($receipt['scheduledAt'] ?? $s['scheduled_at']));
            $values = [$s['name'],$s['description'],$s['image_path'],$s['settings']['generalChatEnabled'] ? 1 : 0,$s['revision'],count($s['targets']),$date,$s['mode'] === 'draft' ? 'draft' : 'scheduled',$row['new_job_id']];
            if ($record !== null) {
                $q = $pdo->prepare('UPDATE campaign_community_model_updates SET model_name=?,model_description=?,model_image_path=?,general_chat_enabled=?,base_template_revision=?,target_count=?,scheduled_for=?,status=?,connector_job_id=?,completed_at=NULL WHERE id=? AND campaign_id=?');
                $q->execute([...$values,$record,$id]);
                if ($q->rowCount() !== 1) {
                    throw new DomainException('Modelo de origem não encontrado.');
                }
            } else {
                $pdo->prepare('INSERT INTO campaign_community_model_updates (model_name,model_description,model_image_path,general_chat_enabled,base_template_revision,target_count,scheduled_for,status,connector_job_id,campaign_id) VALUES (?,?,?,?,?,?,?,?,?,?)')->execute([...$values,$id]);
            }
        }
        if (!in_array($s['mode'], ['draft','cancel'], true)) {
            if (!app(CampaignRepository::class)->updateCommunityConfiguration($id, $uid, $s['capacity'], $s['settings'], $row['operation_id'])) {
                throw new DomainException('Configuração local não confirmada.');
            }
            if ($s['targets'] === [] && !app(CampaignRepository::class)->updateCommunityTemplate($id, $uid, $s['name'], $s['description'], $s['image_path'], $row['operation_id'])) {
                throw new DomainException('Modelo local não confirmado.');
            }
        }
        app(AuditLogger::class)->recordStrict('campaign_model_transition_registered', $uid, ['campaign_id' => $id,'operation_hash' => hash('sha256', $row['operation_id']),'mode' => $s['mode'],'targets' => count($s['targets'])]);
    }

    /**
     * @param array<mixed> $receipt
     * @param array<mixed> $row
     * @param array<mixed> $snapshot
     */
    private function applyInstanceReceipt(array $row, array $snapshot, array $receipt): void
    {
        $target = $snapshot['targets'][0];
        $confirmed = array_filter($receipt['results'] ?? [], static fn ($r) => is_array($r) && ($r['communityId'] ?? null) === $target['communityId'] && ($r['status'] ?? null) === 'confirmed');
        if (($receipt['status'] ?? null) !== 'completed' || count($confirmed) !== 1) {
            return;
        }
        $pdo = LegacyDb::connection();
        LegacyDb::begin();
        try {
            $q = $pdo->prepare('SELECT active_campaign_id FROM campaign_model_transitions WHERE operation_id=?'.(LegacyDb::supportsForUpdate() ? ' FOR UPDATE' : ''));
            $q->execute([$row['operation_id']]);
            if ($q->fetchColumn() !== null) {
                if (!app(CampaignRepository::class)->updateCommunityInstance(
                    $snapshot['instance_id'],
                    (int)$row['campaign_id'],
                    (int)$row['user_id'],
                    $snapshot['name'].' #'.$target['sequence'],
                    $snapshot['description'],
                    $snapshot['image_path']
                )) {
                    throw new DomainException('Comunidade exige reconciliação local.');
                }
                $pdo->prepare('UPDATE campaign_model_transitions SET active_campaign_id=NULL WHERE operation_id=?')->execute([$row['operation_id']]);
                app(AuditLogger::class)->recordStrict('campaign_instance_model_confirmed', (int)$row['user_id'], ['campaign_id' => (int)$row['campaign_id'],'instance_id' => $snapshot['instance_id'],'operation_hash' => hash('sha256', $row['operation_id'])]);
            }
            LegacyDb::commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                LegacyDb::rollBack();
            }throw $error;
        }
    }

    /** @return array<mixed> */
    public static function publicStatus(string $operationId, int $campaignId, int $userId): array
    {
        if (!is_array(app(CampaignRepository::class)->forUser($campaignId, $userId))) {
            throw new DomainException('Campanha não autorizada.');
        }
        $q = LegacyDb::connection()->prepare('SELECT stage,new_job_id,receipt_json FROM campaign_model_transitions WHERE operation_id=? AND campaign_id=? AND user_id=?');
        $q->execute([$operationId,$campaignId,$userId]);
        $r = $q->fetch();
        if (!is_array($r)) {
            throw new DomainException('Operação não encontrada.');
        }
        $receipt = json_decode($r['receipt_json'] ?? '{}', true);
        return ['operation_id' => $operationId,'campaign_id' => $campaignId,'stage' => $r['stage'],'job_id' => $r['new_job_id'],
            'external_status' => $r['new_job_id'] !== null ? ($receipt['status'] ?? 'unconfirmed') : null,
            'results' => array_map(static fn ($t) => ['community_id' => $t['communityId'] ?? null,'status' => $t['status'] ?? 'unconfirmed'], array_filter($receipt['results'] ?? [], 'is_array'))];
    }

    /** Guard is consulted before every external model step; missing local association denies. */
    public static function dispatchAllowed(string $connection, string $job, ?string $operation): bool
    {
        if (LegacyDb::isSqlite() && !LegacyDb::connection()->query("SELECT 1 FROM sqlite_master WHERE name='campaign_model_transitions'")->fetchColumn()) {
            return true;
        }
        $q = LegacyDb::connection()->query("SELECT * FROM campaign_model_transitions WHERE active_campaign_id IS NOT NULL");
        foreach ($q->fetchAll() as $r) {
            foreach (json_decode($r['previous_jobs_json'], true) as $old) {
                if ($old['connection_id'] === $connection && $old['job_id'] === $job) {
                    return false;
                }
            }
        }
        if (!is_string($operation) || preg_match('/^[a-f0-9]{48}$/D', $operation) !== 1) {
            return true;
        }
        $q = LegacyDb::connection()->prepare('SELECT * FROM campaign_model_transitions WHERE operation_id=?');
        $q->execute([$operation]);
        $r = $q->fetch();
        if (!is_array($r)) {
            return false;
        }
        $s = json_decode($r['snapshot_json'], true);
        return $r['stage'] === 'completed' && $r['new_job_id'] === $job && $s['connection_id'] === $connection && self::authorized($r);
    }
}
