<?php

declare(strict_types=1);

namespace App\Http\Controllers\Campaigns;

use App\Domain\Campaigns\CampaignPage;
use App\Domain\Campaigns\CampaignRepository;
use App\Domain\Campaigns\CampaignScheduleDate;
use App\Domain\Campaigns\Panel\BroadcastActions;
use App\Domain\Campaigns\Panel\CampaignPanelAction;
use App\Domain\Campaigns\Panel\CampaignPanelInput;
use App\Domain\Campaigns\Panel\CommunityActions;
use App\Domain\Campaigns\Panel\ContactActions;
use App\Domain\Campaigns\Panel\GroupActions;
use App\Domain\Campaigns\Panel\LinkActions;
use App\Domain\Campaigns\Panel\ModelDraftActions;
use App\Domain\Campaigns\Panel\NumberActions;
use App\Domain\Campaigns\Panel\PollActions;
use App\Domain\Campaigns\Panel\ScheduleActions;
use App\Domain\Campaigns\Panel\WelcomeActions;
use App\Domain\Clients\ClientContext;
use App\Domain\Contacts\ContactRepository;
use App\Domain\Mcp\McpCampaignNumberAdditionTools;
use App\Domain\WhatsApp\WhatsAppProfilePictureCache;
use App\Http\Controllers\Campaigns\Concerns\ReadsCampaignRequest;
use App\Http\Controllers\Controller;
use DomainException;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use LogicException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Tela de uma campanha (antes public/campaign.php): resumo, Comunidades, link, boas-vindas, disparos, enquetes,
 * agendamentos, números e contatos. Também responde ao fragmento da distribuição de números e ao estado de uma
 * inclusão de número pedida pelo painel.
 */
final class CampaignController extends Controller
{
    use ReadsCampaignRequest;

    /** Cada ação do formulário e a classe que a executa (antes o mapa $campaignActionFiles do original). */
    private const ACTION_HANDLERS = [
        'add_campaign_whatsapp_account' => NumberActions::class,
        'retry_campaign_whatsapp_account' => NumberActions::class,
        'update_campaign_whatsapp_weights' => NumberActions::class,
        'remove_campaign_whatsapp_account' => NumberActions::class,
        'save_campaign_link' => LinkActions::class,
        'execute_community_model_draft' => ModelDraftActions::class,
        'delete_community_model_draft' => ModelDraftActions::class,
        'save_welcome_message' => WelcomeActions::class,
        'create_campaign_poll' => PollActions::class,
        'create_campaign_broadcast' => BroadcastActions::class,
        'execute_campaign_broadcast_draft' => BroadcastActions::class,
        'delete_campaign_broadcast_draft' => BroadcastActions::class,
        'reschedule_campaign_broadcast' => ScheduleActions::class,
        'reschedule_community_model_update' => ScheduleActions::class,
        'delete_campaign_schedule' => ScheduleActions::class,
        'sync_campaign_contacts' => ContactActions::class,
        'save_campaign_contact_configuration' => ContactActions::class,
        'create_group' => GroupActions::class,
        'add_existing_group' => GroupActions::class,
        'save_community_template' => CommunityActions::class,
        'set_community_entry_pause' => CommunityActions::class,
        'save_community_instance' => CommunityActions::class,
        'remove_community_from_campaign' => CommunityActions::class,
        'create_community' => CommunityActions::class,
        'create_next_community' => CommunityActions::class,
        'resume_community_creation' => CommunityActions::class,
        'resume_community_imports' => CommunityActions::class,
        'add_existing_community' => CommunityActions::class,
        'save_community_configuration' => CommunityActions::class,
    ];

    /** Ações do gerenciador de contatos: em erro, o diálogo dele reabre. */
    private const CONTACT_ACTIONS = ['sync_campaign_contacts', 'save_campaign_contact_configuration'];

    private const OPERATION_NONCE = 'campaign_operation_nonce';

    /** A página muda com frequência (inclusive imagens privadas): nunca restaurar do cache de voltar do navegador. */
    private const NO_STORE = ['Cache-Control' => 'private, no-store, max-age=0', 'Pragma' => 'no-cache'];

    public function __construct(
        private readonly ClientContext $clientContext,
        private readonly CampaignRepository $campaigns,
        private readonly CampaignPage $page,
    ) {
    }

    public function show(Request $request, WhatsAppProfilePictureCache $profilePictures, CampaignScheduleDate $scheduleDates): Response
    {
        $campaignId = $this->positiveQuery($request, 'campaign');
        if ($campaignId === null) {
            abort(404, __('campaigns.errors.not_found'));
        }
        $userId = $this->userId($request);
        $campaign = $this->ownedCampaign($request, $campaignId, $userId);
        if ($campaign === null) {
            return redirect()->route('campaigns.index')
                ->withErrors(['action' => __('campaigns.detail.feedback.esta_campanha_nao_pertence_ao_cliente_que_voce_esta_administ')]);
        }

        if ($request->has('number_distribution_fragment')) {
            return response()
                ->view('campaigns.partials.whatsapp-accounts-dialog', [
                    'campaignId' => $campaignId,
                    'profilePictures' => $profilePictures,
                    ...$this->page->campaignAccounts($campaignId, $userId),
                ], 200, self::NO_STORE + ['Content-Type' => 'text/html; charset=utf-8']);
        }
        if ($request->has('number_operation_status')) {
            return $this->numberOperationStatus($request, $campaignId, $userId);
        }

        $operationProgress = $this->operationProgress($request);

        return response()->view('campaigns.show', [
            ...$this->page->build($campaign, $userId, is_string($request->query('number_operation')) ? $request->query('number_operation') : ''),
            'contactSyncResult' => $this->flashedJson($request, 'contact_sync_result'),
            'operationProgress' => $operationProgress,
            'profilePictures' => $profilePictures,
            'scheduleDates' => $scheduleDates,
        ], 200, self::NO_STORE);
    }

    /**
     * Página do engajamento da campanha. A tabela é carregada pelo navegador em campaigns.engagement; aqui só se
     * confere que a campanha é do cliente atual e se entregam as tags para a aplicação em lote.
     */
    public function engagement(Request $request, ContactRepository $contacts): Response
    {
        $campaignId = $this->positiveQuery($request, 'campaign');
        if ($campaignId === null) {
            abort(404, __('campaigns.errors.not_found'));
        }
        $userId = $this->userId($request);
        $campaign = $this->ownedCampaign($request, $campaignId, $userId);
        if ($campaign === null) {
            return redirect()->route('campaigns.index')
                ->withErrors(['action' => __('campaigns.detail.feedback.esta_campanha_nao_pertence_ao_cliente_que_voce_esta_administ')]);
        }

        return response()->view('campaigns.engagement', [
            'campaign' => $campaign,
            'campaignId' => $campaignId,
            'contactTags' => $contacts->tagsForClient((int) $campaign['client_id'], $userId),
        ], 200, self::NO_STORE);
    }

    /**
     * Ações dos formulários da tela. Os formulários não têm action: enviam para a mesma URL da página, como no
     * original. Ação desconhecida não faz nada e volta para a página.
     */
    public function update(Request $request, Container $container): Response
    {
        $campaignId = $this->positiveQuery($request, 'campaign');
        if ($campaignId === null) {
            abort(404, __('campaigns.errors.not_found'));
        }
        $userId = $this->userId($request);
        $campaign = $this->ownedCampaign($request, $campaignId, $userId);
        if ($campaign === null) {
            return redirect()->route('campaigns.index')
                ->withErrors(['action' => __('campaigns.detail.feedback.esta_campanha_nao_pertence_ao_cliente_que_voce_esta_administ')]);
        }
        $action = is_string($request->input('action')) ? $request->input('action') : '';
        $handlerClass = self::ACTION_HANDLERS[$action] ?? null;
        if ($handlerClass === null) {
            return redirect()->route('campaigns.show', ['campaign' => $campaignId]);
        }
        $input = $this->panelInput($request, $campaign, $userId);
        if ($action === 'add_campaign_whatsapp_account' && $request->input('response_format') === 'json') {
            return $this->requestNumberAsJson($request, $container->make(NumberActions::class), $input);
        }

        try {
            /** @var CampaignPanelAction $handler */
            $handler = $container->make($handlerClass);
            $result = $handler->handle($action, $input);
        } catch (LogicException $exception) {
            return $this->backWithError($request, $action, $exception->getMessage());
        } catch (Throwable $exception) {
            Log::error('Falha ao configurar campanha.', ['action' => $action, 'exception' => $exception::class, 'message' => $exception->getMessage()]);

            return $this->backWithError($request, $action, __('campaigns.errors.action_failed'));
        }
        $this->rotateOperationNonce($request);
        foreach ($result->flash as $key => $value) {
            $request->session()->flash($key, $value);
        }

        return redirect()->route('campaigns.show', ['campaign' => $campaignId, ...$result->query]);
    }

    /** Inclusão de número pelo diálogo, sem recarregar a página: o progresso é acompanhado pelo JavaScript. */
    private function requestNumberAsJson(Request $request, NumberActions $numbers, CampaignPanelInput $input): JsonResponse
    {
        try {
            $operation = $numbers->request($input);
            $this->rotateOperationNonce($request);

            return new JsonResponse(['operation' => $operation, 'csrf_token' => csrf_token()]);
        } catch (LogicException $exception) {
            return new JsonResponse(['error' => $exception->getMessage()], 422);
        }
    }

    private function backWithError(Request $request, string $action, string $message): RedirectResponse
    {
        if (in_array($action, self::CONTACT_ACTIONS, true)) {
            $request->session()->flash('contact_manager_return', '1');
        }

        return back()->withErrors(['action' => $message])->withInput(['action' => $action]);
    }

    /** @param array<string, mixed> $campaign */
    private function panelInput(Request $request, array $campaign, int $userId): CampaignPanelInput
    {
        $nonce = $request->session()->get(self::OPERATION_NONCE);
        if (!is_string($nonce) || $nonce === '') {
            $nonce = $this->rotateOperationNonce($request);
        }

        return new CampaignPanelInput(
            (int) $campaign['id'],
            $userId,
            $campaign,
            $request->except(['_token', 'csrf_token']),
            array_filter($request->allFiles(), static fn (mixed $file): bool => $file instanceof UploadedFile),
            $nonce,
        );
    }

    private function rotateOperationNonce(Request $request): string
    {
        $nonce = bin2hex(random_bytes(16));
        $request->session()->put(self::OPERATION_NONCE, $nonce);

        return $nonce;
    }

    private function numberOperationStatus(Request $request, int $campaignId, int $userId): JsonResponse
    {
        $operationId = $request->query('number_operation_status');
        try {
            return new JsonResponse(McpCampaignNumberAdditionTools::panelStatus($campaignId, is_string($operationId) ? $operationId : '', $userId), 200, self::NO_STORE);
        } catch (DomainException) {
            return new JsonResponse(['error' => 'Operação indisponível'], 404, self::NO_STORE);
        }
    }

    /**
     * A campanha só abre no cliente ativo do usuário.
     *
     * @return array<string, mixed>|null
     */
    private function ownedCampaign(Request $request, int $campaignId, int $userId): ?array
    {
        $client = $this->clientContext->current($userId, $request);
        $campaign = $client !== null ? $this->campaigns->forUser($campaignId, $userId) : false;

        return is_array($campaign) && $client !== null && (int) $campaign['client_id'] === $client['id'] ? $campaign : null;
    }

    /**
     * Operação em várias Comunidades que acabou de começar: a página abre o modal de progresso dela.
     *
     * @return array{type: string, kind: string, id: string}|null
     */
    private function operationProgress(Request $request): ?array
    {
        $progress = $this->flashedJson($request, 'operation_progress');
        $type = $progress['type'] ?? null;
        if (!is_string($type) || !in_array($type, ['broadcast', 'model', 'configuration'], true)) {
            return null;
        }
        $kind = $progress['kind'] ?? null;

        return [
            'type' => $type,
            'kind' => is_string($kind) && in_array($kind, ['broadcast', 'poll', 'model', 'configuration'], true) ? $kind : 'broadcast',
            'id' => is_scalar($progress['id'] ?? null) ? (string) $progress['id'] : '',
        ];
    }

    /** @return array<mixed>|null */
    private function flashedJson(Request $request, string $key): ?array
    {
        $value = $request->session()->get($key);
        $decoded = is_string($value) ? json_decode($value, true) : null;

        return is_array($decoded) ? $decoded : null;
    }
}
