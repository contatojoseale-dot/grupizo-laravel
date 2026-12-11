<?php

declare(strict_types=1);

namespace App\Domain\Campaigns\Panel;

use App\Domain\Accounts\InstallationPolicy;
use App\Domain\Campaigns\CampaignCommunityConfigurationWorkflow;
use App\Domain\Campaigns\CampaignCommunityCreationWorkflow;
use App\Domain\Campaigns\CampaignCommunityImportWorkflow;
use App\Domain\Campaigns\CampaignModelWorkflow;
use App\Domain\Campaigns\CampaignRepository;
use App\Domain\Campaigns\CampaignStructureName;
use App\Domain\Mcp\McpGroupPhotoTools;
use App\Domain\Security\AuditLogger;
use App\Domain\WhatsApp\WhatsAppConnector;
use DomainException;
use Illuminate\Support\Facades\Log;
use LogicException;
use Throwable;

/**
 * Comunidades da campanha: modelo, pausa de entradas, edição de uma Comunidade, remoção, criação (primeira e
 * seguintes), retomadas, importação de Comunidades existentes e configuração (antes
 * includes/campaign/actions/communities.php).
 *
 * Criações e importações que falham no meio mantêm a reserva: o resultado no WhatsApp pode ter acontecido, e uma
 * nova tentativa com outra chave criaria uma segunda Comunidade.
 */
final class CommunityActions implements CampaignPanelAction
{
    /** Pausa entre importações em lote, para não esbarrar no limite do WhatsApp. */
    private const IMPORT_PAUSE_MICROSECONDS = 1_500_000;
    /** O lote para antes de a requisição chegar perto do limite de 100 s do túnel. */
    private const IMPORT_TIME_BUDGET_SECONDS = 60;

    public function __construct(
        private readonly CampaignRepository $campaigns,
        private readonly CampaignPanelMedia $media,
        private readonly CampaignPanelConnections $connections,
        private readonly CampaignCommunityConfigurationWorkflow $configurations,
        private readonly WhatsAppConnector $connector,
        private readonly AuditLogger $audit,
    ) {
    }

    public function actions(): array
    {
        return [
            'save_community_template', 'set_community_entry_pause', 'save_community_instance', 'remove_community_from_campaign',
            'create_community', 'create_next_community', 'resume_community_creation', 'resume_community_imports',
            'add_existing_community', 'save_community_configuration',
        ];
    }

    public function handle(string $action, CampaignPanelInput $input): CampaignActionResult
    {
        return match ($action) {
            'save_community_template' => $this->saveTemplate($input),
            'set_community_entry_pause' => $this->setEntryPause($input),
            'save_community_instance' => $this->saveInstance($input),
            'remove_community_from_campaign' => $this->remove($input),
            'create_community' => $this->createFirst($input),
            'create_next_community' => $this->createNext($input),
            'resume_community_creation' => $this->resumeCreation($input),
            'resume_community_imports' => $this->resumeImports($input),
            'add_existing_community' => $this->addExisting($input),
            default => $this->saveConfiguration($input),
        };
    }

    private function saveTemplate(CampaignPanelInput $input): CampaignActionResult
    {
        $stored = $input->campaign;
        $settings = CampaignModelWorkflow::settings($stored);
        // Campos ausentes mantêm o valor salvo, como no original.
        $settings['locked'] = $this->optionalText($input, 'community_locked', $settings['locked'] ? '1' : '') === '1';
        $settings['generalChatEnabled'] = $this->optionalText($input, 'community_general_chat', $settings['generalChatEnabled'] ? '1' : '') === '1';
        $settings['memberAddMode'] = $this->optionalText($input, 'community_member_add_mode', (string) $settings['memberAddMode']);
        $settings['joinApproval'] = $this->optionalText($input, 'community_join_approval', (string) $settings['joinApproval']);
        $settings['groupCreationMode'] = $this->optionalText($input, 'community_group_creation_mode', (string) $settings['groupCreationMode']);
        $mode = $this->optionalText($input, 'model_update_mode', 'now');
        $hasCommunity = !empty($stored['community_jid']);
        if ($hasCommunity && $mode !== 'draft' && $input->text('apply_model_to_all') !== 'accepted') {
            throw new DomainException(__('campaigns.detail.feedback.confirme_a_aplicacao_do_modelo_em_todas_as_comunidades_antes'));
        }
        $draft = $input->trimmed('community_model_draft_id');
        $schedule = $input->trimmed('community_model_schedule_id');
        if ($input->flag('schedule_edit_intent') && $schedule === '') {
            throw new DomainException('Agendamento de origem não informado.');
        }
        $operationId = $input->operationId('save_community_template');
        $operation = CampaignModelWorkflow::submit($input->campaignId, $input->userId, [
            'name' => $input->text('community_name'),
            'description' => $input->text('community_description'),
            'capacity' => filter_var($this->optionalText($input, 'community_capacity', (string) $stored['group_capacity']), FILTER_VALIDATE_INT),
            'settings' => $settings,
            'mode' => $mode,
            'scheduled_at' => $input->text('model_update_scheduled_at'),
            'draft_id' => $draft === '' ? null : filter_var($draft, FILTER_VALIDATE_INT),
            'schedule_id' => $schedule === '' ? null : filter_var($schedule, FILTER_VALIDATE_INT),
            'image_path' => $this->media->communityImage($input->file('community_image')),
        ], $operationId);

        if (!$hasCommunity && $operation['stage'] === 'completed' && $operation['job_id'] === null) {
            return CampaignActionResult::success(__('campaigns.detail.feedback.modelo_de_comunidade_salvo_voce_ja_pode_criar_a_primeira_com'));
        }

        $result = CampaignActionResult::success('Alteração do modelo registrada para processamento. A confirmação do WhatsApp será acompanhada no histórico.');

        return $mode === 'now' && $hasCommunity ? $result->withProgress('model', $operationId, 'model') : $result;
    }

    private function setEntryPause(CampaignPanelInput $input): CampaignActionResult
    {
        $paused = $input->text('entries_paused');
        if (!in_array($paused, ['0', '1'], true)) {
            throw new LogicException(__('common.errors.invalid_request'));
        }
        $instanceId = (int) $input->text('community_instance_id');
        $this->campaigns->setCommunityEntriesPaused($instanceId, $input->campaignId, $input->userId, $paused === '1');
        $this->audit->record('campaign_community_entries_changed', $input->userId, [
            'campaign_id' => $input->campaignId,
            'community_instance_id' => $instanceId,
            'paused' => $paused === '1',
        ]);

        return CampaignActionResult::success(__('campaigns.entry_pause.saved'));
    }

    private function saveInstance(CampaignPanelInput $input): CampaignActionResult
    {
        $instanceId = filter_var($input->text('community_instance_id'), FILTER_VALIDATE_INT);
        $name = CampaignStructureName::base($input->text('community_name'));
        $description = $input->trimmed('community_description');
        if (!is_int($instanceId)) {
            throw new LogicException(__('campaigns.detail.feedback.comunidade_invalida'));
        }
        if (mb_strlen($name) < 2 || mb_strlen($name) > 120 || preg_match('/[\p{C}]/u', $name) === 1) {
            throw new LogicException(__('campaigns.detail.feedback.informe_um_nome_de_comunidade_entre_2_e_120_caracteres'));
        }
        if (mb_strlen($description) > 1000 || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', $description) === 1) {
            throw new LogicException(__('campaigns.detail.feedback.a_descricao_da_comunidade_deve_ter_ate_1_000_caracteres'));
        }
        $instance = $this->campaigns->communityInstanceForUser($instanceId, $input->campaignId, $input->userId);
        if (!is_array($instance) || !is_string($instance['community_jid'] ?? null) || $instance['community_jid'] === '') {
            throw new LogicException(__('campaigns.detail.feedback.esta_comunidade_nao_esta_disponivel_para_edicao'));
        }
        if (McpGroupPhotoTools::hasBlockingJid($instance['community_jid']) || CampaignModelWorkflow::hasBlockingJid($instance['community_jid'])) {
            throw new LogicException(__('groups.errors.metadata_edit_pending'));
        }
        $operationId = $input->operationId('save_community_instance');
        CampaignModelWorkflow::submit($input->campaignId, $input->userId, [
            'instance_id' => $instanceId, 'name' => $name, 'description' => $description,
            'image_path' => $this->media->communityImage($input->file('community_image')), 'mode' => 'now',
        ], $operationId);

        return CampaignActionResult::pending(__('campaigns.detail.feedback.model_transition_pending'))
            ->withProgress('model', $operationId, 'model');
    }

    private function remove(CampaignPanelInput $input): CampaignActionResult
    {
        $instanceId = $input->positiveInt('community_instance_id');
        $replacementId = $input->optionalPositiveInt('replacement_community_instance_id');
        if ($instanceId === null) {
            throw new LogicException(__('campaigns.detail.feedback.comunidade_invalida'));
        }
        if ($replacementId === false) {
            throw new LogicException(__('campaigns.detail.feedback.primary_replacement_invalid'));
        }
        $instance = $this->campaigns->communityInstanceForUser($instanceId, $input->campaignId, $input->userId);
        if (!is_array($instance)) {
            throw new LogicException(__('campaigns.detail.feedback.esta_comunidade_nao_esta_mais_vinculada_a_esta_campanha'));
        }
        if ((string) ($instance['status'] ?? '') === 'creating') {
            throw new LogicException(__('campaigns.detail.feedback.aguarde_a_criacao_desta_comunidade_ser_concluida_antes_de_re'));
        }
        if ($replacementId === $instanceId) {
            throw new LogicException(__('campaigns.detail.feedback.primary_replacement_invalid'));
        }
        if (!$this->campaigns->removeCommunityFromCampaign($instanceId, $input->campaignId, $input->userId, $replacementId)) {
            $current = $this->campaigns->forUser($input->campaignId, $input->userId);
            $isPrimary = is_array($current) && (string) ($current['community_jid'] ?? '') !== ''
                && (string) $current['community_jid'] === (string) ($instance['community_jid'] ?? '');
            throw new LogicException($isPrimary
                ? __('campaigns.detail.feedback.primary_replacement_blocked')
                : __('campaigns.detail.feedback.nao_foi_possivel_remover_esta_comunidade_da_campanha_tente_n'));
        }
        $this->audit->record('campaign_community_unlinked', $input->userId, [
            'campaign_id' => $input->campaignId,
            'community_instance_id' => $instanceId,
            'community_sequence' => (int) $instance['community_sequence'],
            'replacement_community_instance_id' => $replacementId,
        ]);

        return CampaignActionResult::success(__('campaigns.detail.feedback.comunidade_removida_desta_campanha_ela_continua_disponivel_n'));
    }

    private function createFirst(CampaignPanelInput $input): CampaignActionResult
    {
        $this->assertCreationAllowed();
        $template = $input->campaign;
        $name = trim((string) ($template['community_name'] ?? ''));
        $description = trim((string) ($template['community_description'] ?? ''));
        if (mb_strlen($name) < 2) {
            throw new LogicException(__('campaigns.detail.feedback.configure_e_salve_o_modelo_da_comunidade_antes_de_cria_la'));
        }
        $reserved = $this->campaigns->beginCommunityCreation($input->campaignId, $input->userId, $name, $description);
        $settings = $this->settingsFor($template);
        $payload = $reserved['creation_payload'] ?? [
            'communityName' => CampaignStructureName::numbered($name, 1),
            'communityDescription' => $description,
            'picturePath' => is_string($template['community_image_path'] ?? null) ? $template['community_image_path'] : null,
            'generalChatEnabled' => $settings['generalChatEnabled'],
            'settings' => $settings,
        ];
        $this->runCreation($input, 'initial', $reserved, $payload);

        return CampaignActionResult::success(__('campaigns.detail.feedback.comunidade_criada_no_whatsapp_a_partir_do_modelo_agora_confi'));
    }

    private function createNext(CampaignPanelInput $input): CampaignActionResult
    {
        $this->assertCreationAllowed();
        $reserved = $this->campaigns->reserveNextCommunity($input->campaignId, $input->userId);
        $campaign = $this->campaigns->forUser($input->campaignId, $input->userId);
        if (!is_array($campaign)) {
            throw new LogicException(__('campaigns.errors.not_found'));
        }
        $payload = $reserved['creation_payload'] ?? [
            'communityName' => $reserved['community_name'],
            'communityDescription' => $reserved['community_description'],
            'picturePath' => $reserved['community_image_path'],
            'generalChatEnabled' => (bool) ($reserved['general_chat_enabled'] ?? false),
            'settings' => $this->settingsFor($campaign),
        ];
        $this->runCreation($input, 'additional', $reserved, $payload);

        return CampaignActionResult::success(__('campaigns.detail.feedback.additional_community_created', ['sequence' => (int) $reserved['sequence']]));
    }

    private function resumeCreation(CampaignPanelInput $input): CampaignActionResult
    {
        $operationId = filter_var($input->text('operation_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!is_int($operationId)) {
            throw new LogicException(__('common.errors.invalid_request'));
        }
        $result = CampaignCommunityCreationWorkflow::production()->execute($operationId, $input->campaignId, $input->userId);

        return $result['status'] === 'completed'
            ? CampaignActionResult::success(__('campaigns.detail.feedback.community_creation_reconciled'))
            : CampaignActionResult::redirectOnly()->withFlash('error', __('campaigns.detail.feedback.community_creation_pending_reconciliation'));
    }

    private function resumeImports(CampaignPanelInput $input): CampaignActionResult
    {
        $resumed = 0;
        $stillPending = 0;
        $startedAt = microtime(true);
        foreach (CampaignCommunityImportWorkflow::pendingForCampaign($input->campaignId, $input->userId) as $index => $pending) {
            if ($stillPending > 0 || microtime(true) - $startedAt > self::IMPORT_TIME_BUDGET_SECONDS) {
                $stillPending++;
                continue;
            }
            if ($index > 0) {
                usleep(self::IMPORT_PAUSE_MICROSECONDS);
            }
            try {
                $reserved = $this->campaigns->reserveExistingCommunity($input->campaignId, $input->userId, (string) $pending['community_jid']);
                $result = CampaignCommunityImportWorkflow::production()->execute($reserved, $input->campaignId, $input->userId);
                $result['status'] === 'completed' ? $resumed++ : $stillPending++;
            } catch (Throwable $exception) {
                Log::warning('Retomada de importação pendente falhou.', ['exception' => $exception::class]);
                $stillPending++;
            }
        }
        $result = CampaignActionResult::redirectOnly();
        if ($resumed > 0) {
            $result = $result->withFlash('success', trans_choice('campaigns.detail.feedback.community_imports_resumed', $resumed));
        }

        return $stillPending > 0
            ? $result->withFlash('pending', trans_choice('campaigns.detail.feedback.community_imports_still_pending', $stillPending))
            : $result;
    }

    private function addExisting(CampaignPanelInput $input): CampaignActionResult
    {
        [$communityIds, $invalidSelection] = $this->selectedCommunities($input);
        if (!InstallationPolicy::allows('campaigns')) {
            throw new LogicException(__('campaigns.detail.feedback.adicionar_comunidades_existentes_esta_disponivel_somente_no'));
        }
        if ($invalidSelection || $communityIds === [] || count($communityIds) > 100) {
            throw new LogicException(__('campaigns.detail.feedback.selecione_entre_1_e_100_comunidades_validas_do_whatsapp'));
        }
        $connectionId = $this->connections->forCampaign($input->campaign, $input->userId);
        $available = $this->connector->availableCommunities($connectionId);
        if (!is_array($available)) {
            throw new LogicException(__('campaigns.detail.feedback.nao_foi_possivel_consultar_as_comunidades_deste_whatsapp_ago'));
        }
        $availableIds = array_filter(array_map(
            static fn (mixed $community): string => is_array($community) && is_string($community['communityId'] ?? null) ? $community['communityId'] : '',
            $available,
        ), static fn (string $id): bool => $id !== '');
        if (array_diff($communityIds, $availableIds) !== []) {
            throw new LogicException(__('campaigns.detail.feedback.uma_ou_mais_comunidades_selecionadas_nao_estao_mais_disponiv'));
        }

        [$imported, $failures, $skipped] = $this->importBatch($input, $communityIds);
        $deferred = $skipped > 0 ? trans_choice('campaigns.detail.feedback.communities_import_deferred', $skipped) : '';
        if ($imported === []) {
            throw new LogicException(($failures[0] ?? __('campaigns.detail.feedback.nenhuma_comunidade_selecionada_pode_ser_importada')) . ($deferred !== '' ? ' ' . $deferred : ''));
        }
        $sequences = array_map(static fn (array $community): int => (int) $community['sequence'], $imported);
        $result = CampaignActionResult::success(count($imported) === 1
            ? __('campaigns.detail.feedback.community_imported', ['sequence' => $sequences[0]])
            : __('campaigns.detail.feedback.communities_imported_range', ['count' => count($imported), 'first' => min($sequences), 'last' => max($sequences)]));
        if ($failures !== []) {
            $result = $result->withFlash('error', trans_choice('campaigns.detail.feedback.communities_failed', count($failures)));
        }

        return $deferred !== '' ? $result->withFlash('pending', $deferred) : $result;
    }

    private function saveConfiguration(CampaignPanelInput $input): CampaignActionResult
    {
        $capacity = filter_var($input->text('community_capacity'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 10, 'max_range' => 10000]]);
        $settings = [
            // O canal de avisos nativo limita novas publicações aos administradores. O WhatsApp ainda pode mostrar
            // respostas organizadas abaixo de um aviso; o protocolo de Comunidades não expõe controle para isso.
            'announce' => true,
            'locked' => $input->flag('community_locked'),
            'memberAddMode' => $this->optionalText($input, 'community_member_add_mode', 'admin_add'),
            'joinApproval' => $this->optionalText($input, 'community_join_approval', 'on'),
            'generalChatEnabled' => $input->flag('community_general_chat'),
            'groupCreationMode' => $this->optionalText($input, 'community_group_creation_mode', 'admins'),
        ];
        if (
            !InstallationPolicy::allows('campaigns') || !is_int($capacity)
            || !in_array($settings['memberAddMode'], ['admin_add', 'all_member_add'], true)
            || !in_array($settings['joinApproval'], ['on', 'off'], true)
            || !in_array($settings['groupCreationMode'], ['admins', 'anyone'], true)
        ) {
            throw new LogicException(__('campaigns.detail.feedback.revise_as_configuracoes_da_comunidade'));
        }
        $operationId = $input->operationId('save_community_configuration');
        $this->configurations->submit($input->userId, $this->configurations->prepare($input->campaignId, $input->userId, $capacity, $settings), $operationId);

        return CampaignActionResult::pending(__('campaigns.detail.feedback.community_configuration_pending'))
            ->withProgress('configuration', $operationId, 'configuration');
    }

    private function assertCreationAllowed(): void
    {
        if (!InstallationPolicy::allows('campaigns')) {
            throw new LogicException(__('campaigns.detail.feedback.a_criacao_de_comunidades_esta_disponivel_somente_no_plano_pl'));
        }
    }

    /**
     * @param array<mixed> $reserved
     * @param array<mixed> $payload
     */
    private function runCreation(CampaignPanelInput $input, string $kind, array $reserved, array $payload): void
    {
        $workflow = CampaignCommunityCreationWorkflow::production();
        $operationId = $workflow->begin($input->campaignId, $input->userId, $kind, $reserved, $payload);
        if ($workflow->execute($operationId, $input->campaignId, $input->userId)['status'] !== 'completed') {
            throw new LogicException(__('campaigns.detail.feedback.community_creation_pending_reconciliation'));
        }
    }

    /**
     * Importa uma Comunidade por vez e para na primeira falha (em geral limite do WhatsApp) ou ao estourar o tempo;
     * as que não foram tocadas ficam livres para uma nova seleção.
     *
     * @param list<string> $communityIds
     * @return array{0: list<array<mixed>>, 1: list<string>, 2: int} importadas, mensagens de falha e quantas ficaram para depois
     */
    private function importBatch(CampaignPanelInput $input, array $communityIds): array
    {
        $imported = [];
        $failures = [];
        $startedAt = microtime(true);
        foreach ($communityIds as $index => $communityId) {
            if ($failures !== [] || microtime(true) - $startedAt > self::IMPORT_TIME_BUDGET_SECONDS) {
                return [$imported, $failures, count($communityIds) - $index];
            }
            if ($index > 0) {
                usleep(self::IMPORT_PAUSE_MICROSECONDS);
            }
            $reserved = null;
            try {
                $reserved = $this->campaigns->reserveExistingCommunity($input->campaignId, $input->userId, $communityId);
                $result = CampaignCommunityImportWorkflow::production()->execute($reserved, $input->campaignId, $input->userId);
                if ($result['status'] !== 'completed') {
                    $failures[] = __('campaigns.detail.feedback.community_import_pending_reconciliation');
                    continue;
                }
                $imported[] = $reserved;
            } catch (Throwable $exception) {
                if (!$exception instanceof LogicException) {
                    Log::error('Falha ao importar Comunidade existente em lote.', ['exception' => $exception::class]);
                }
                $failures[] = $reserved !== null
                    ? __('campaigns.detail.feedback.community_import_pending_reconciliation')
                    : ($exception instanceof LogicException ? $exception->getMessage() : __('campaigns.detail.feedback.o_whatsapp_nao_confirmou_uma_das_comunidades_selecionadas'));
            }
        }

        return [$imported, $failures, 0];
    }

    /**
     * Comunidades escolhidas no diálogo (lista ou campo único), sem repetição.
     *
     * @return array{0: list<string>, 1: bool} os identificadores válidos e se algum foi recusado
     */
    private function selectedCommunities(CampaignPanelInput $input): array
    {
        $raw = $input->raw('existing_community_ids') ?? $input->raw('existing_community_id') ?? [];
        $raw = is_array($raw) ? $raw : [$raw];
        $ids = [];
        $invalid = false;
        foreach ($raw as $value) {
            if (!is_string($value)) {
                $invalid = true;
                continue;
            }
            $id = trim($value);
            if ($id === '') {
                continue;
            }
            if (preg_match('/^[0-9-]{8,96}@g\.us$/', $id) !== 1) {
                $invalid = true;
                continue;
            }
            $ids[$id] = $id;
        }

        return [array_values($ids), $invalid];
    }

    /**
     * Regras nativas do WhatsApp salvas na campanha (communitySettingsForCampaign do original). Os padrões favorecem
     * o controle pelos administradores nas Comunidades novas.
     *
     * @param array<string, mixed> $campaign
     * @return array{announce: bool, locked: bool, memberAddMode: string, joinApproval: string, generalChatEnabled: bool, groupCreationMode: string}
     */
    private function settingsFor(array $campaign): array
    {
        $saved = is_string($campaign['community_settings'] ?? null) ? json_decode($campaign['community_settings'], true) : [];
        $settings = is_array($saved) ? $saved : [];

        return [
            'announce' => true,
            'locked' => ($settings['locked'] ?? true) === true,
            'memberAddMode' => ($settings['memberAddMode'] ?? '') === 'all_member_add' ? 'all_member_add' : 'admin_add',
            'joinApproval' => ($settings['joinApproval'] ?? '') === 'off' ? 'off' : 'on',
            'generalChatEnabled' => ($settings['generalChatEnabled'] ?? false) === true,
            'groupCreationMode' => ($settings['groupCreationMode'] ?? '') === 'anyone' ? 'anyone' : 'admins',
        ];
    }

    /** Valor do campo, ou o padrão quando o campo não veio no formulário (o `??` do original). */
    private function optionalText(CampaignPanelInput $input, string $name, string $default): string
    {
        return $input->has($name) ? $input->text($name) : $default;
    }
}
