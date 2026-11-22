<?php

declare(strict_types=1);

namespace App\Http\Controllers\Campaigns;

use App\Domain\Campaigns\CampaignPage;
use App\Domain\Campaigns\CampaignRepository;
use App\Domain\Campaigns\CampaignScheduleDate;
use App\Domain\Clients\ClientContext;
use App\Domain\Mcp\McpCampaignNumberAdditionTools;
use App\Domain\WhatsApp\WhatsAppProfilePictureCache;
use App\Http\Controllers\Campaigns\Concerns\ReadsCampaignRequest;
use App\Http\Controllers\Controller;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Tela de uma campanha (antes public/campaign.php): resumo, Comunidades, link, boas-vindas, disparos, enquetes,
 * agendamentos, números e contatos. Também responde ao fragmento da distribuição de números e ao estado de uma
 * inclusão de número pedida pelo painel.
 */
final class CampaignController extends Controller
{
    use ReadsCampaignRequest;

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
