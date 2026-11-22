<?php

declare(strict_types=1);

namespace App\Http\Controllers\Campaigns;

use App\Domain\Accounts\InstallationPolicy;
use App\Domain\Campaigns\CampaignRepository;
use App\Domain\Clients\ClientContext;
use App\Domain\Media\ManagedMedia;
use App\Domain\Security\AuditLogger;
use App\Domain\WhatsApp\WhatsAppAccountRepository;
use App\Domain\WhatsApp\WhatsAppConnectionSynchronizer;
use App\Http\Controllers\Controller;
use App\Http\Requests\Campaigns\CampaignActionRequest;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use LogicException;
use RuntimeException;
use Throwable;

/**
 * Lista de Campanhas do cliente ativo, com criação, edição e exclusão (antes public/campaigns.php).
 */
final class CampaignsController extends Controller
{
    private const PER_PAGE = 10;
    private const IMAGE_DIRECTORY = 'campaign-images';

    public function __construct(
        private readonly ClientContext $clientContext,
        private readonly CampaignRepository $campaigns,
        private readonly ManagedMedia $media,
    ) {
    }

    public function index(Request $request, WhatsAppAccountRepository $accounts, WhatsAppConnectionSynchronizer $synchronizer): View|RedirectResponse
    {
        $userId = $this->userId($request);
        $client = $this->clientContext->current($userId, $request);
        if ($client === null) {
            return redirect()->route('dashboard');
        }

        $connectedAccounts = array_values(array_filter(
            $synchronizer->synchronize($accounts->allForClientOwned($client['id'], $userId)),
            static fn (array $account): bool => ($account['connection_status'] ?? null) === 'connected',
        ));
        $filters = $this->filters($request, $client['id']);
        $page = $this->campaigns->paginateForUser($userId, $filters);
        $total = (int) $page['total'];
        $totalPages = max(1, (int) ceil($total / $filters['per_page']));
        if ($total > 0 && $filters['page'] > $totalPages) {
            $filters['page'] = $totalPages;
            $page = $this->campaigns->paginateForUser($userId, $filters);
        }

        return view('campaigns.index', [
            'activeClient' => $client,
            'filters' => $filters,
            'campaigns' => $page['items'],
            'total' => $total,
            'totalPages' => $totalPages,
            'counts' => $this->campaigns->summaryForUser($userId, $client['id']),
            'connectedAccounts' => $connectedAccounts,
            'canCreate' => InstallationPolicy::allows('campaigns') && $connectedAccounts !== [],
        ]);
    }

    public function update(CampaignActionRequest $request, AuditLogger $audit): RedirectResponse
    {
        $userId = $this->userId($request);
        $client = $this->clientContext->current($userId, $request);
        if ($client === null) {
            return redirect()->route('dashboard');
        }
        $stagedImage = null;

        try {
            if ($request->action() === 'create_campaign') {
                if (!InstallationPolicy::allows('campaigns')) {
                    throw new LogicException(__('campaigns.errors.plus_required'));
                }
                $stagedImage = $this->stageImage($request);
                $campaignId = $this->campaigns->createDraft($userId, $client['id'], (int) $request->accountId(), $request->name(), $stagedImage);
                $stagedImage = null;
                $audit->record('campaign_created', $userId, ['campaign_id' => $campaignId], $request);

                return redirect()->to($this->campaignUrl($campaignId));
            }

            $campaignId = (int) $request->campaignId();
            $campaign = $this->campaigns->forUser($campaignId, $userId);
            if (!is_array($campaign) || (int) $campaign['client_id'] !== $client['id']) {
                throw new LogicException(__('campaigns.errors.not_found'));
            }

            if ($request->action() === 'edit_campaign') {
                $stagedImage = $this->stageImage($request);
                $replaceImage = $request->removeImage() || $stagedImage !== null;
                if (!$this->campaigns->updateDetails($campaignId, $userId, $request->name(), $stagedImage, $replaceImage)) {
                    throw new RuntimeException('Unable to update campaign.');
                }
                // A imagem antiga só sai do disco depois que o banco já aponta para a nova (ou para nenhuma).
                if ($replaceImage) {
                    $this->removeStoredImage(is_string($campaign['campaign_image_path'] ?? null) ? $campaign['campaign_image_path'] : null);
                }
                $stagedImage = null;
                $audit->record('campaign_updated', $userId, ['campaign_id' => $campaignId], $request);

                return redirect()->route('campaigns.index')->with('success', __('campaigns.success.updated'));
            }

            if (!$this->campaigns->deleteOwned($campaignId, $userId)) {
                throw new LogicException(__('campaigns.errors.not_found'));
            }
            $audit->record('campaign_deleted', $userId, ['campaign_id' => $campaignId], $request);

            return redirect()->route('campaigns.index')->with('success', __('campaigns.success.deleted'));
        } catch (LogicException $exception) {
            $this->removeStoredImage($stagedImage);

            return back()->withErrors(['action' => $exception->getMessage()]);
        } catch (Throwable $exception) {
            $this->removeStoredImage($stagedImage);
            Log::error('Falha ao gerenciar campanhas.', ['exception' => $exception::class, 'message' => $exception->getMessage()]);

            return back()->withErrors(['action' => __('campaigns.errors.action_failed')]);
        }
    }

    private function stageImage(CampaignActionRequest $request): ?string
    {
        return $this->media->stageUploadedImage($request->campaignImage(), self::IMAGE_DIRECTORY, errorMessages: [
            'receive' => __('campaigns.errors.image_receive'),
            'invalid' => __('campaigns.errors.image_invalid'),
        ]);
    }

    /** Remove somente imagens guardadas no diretório privado das campanhas. */
    private function removeStoredImage(?string $path): void
    {
        $file = $this->media->resolveStoredPath($path, self::IMAGE_DIRECTORY);
        if ($file !== null && is_file($file)) {
            unlink($file);
        }
    }

    /** A tela da campanha chega no próximo passo da Etapa 7; até lá a criação volta para a lista. */
    private function campaignUrl(int $campaignId): string
    {
        return Route::has('campaigns.show')
            ? route('campaigns.show', ['campaign' => $campaignId])
            : route('campaigns.index');
    }

    /**
     * @return array{search: string, client_id: int, status: ?string, structure: ?string, sort: string, page: int, per_page: int}
     */
    private function filters(Request $request, int $clientId): array
    {
        $text = static fn (string $name): string => is_string($request->query($name)) ? trim((string) $request->query($name)) : '';
        $search = $text('q');
        $status = $text('status');
        $structure = $text('structure');
        $sort = $text('sort');
        $page = filter_var($request->query('page'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return [
            'search' => mb_strlen($search) > 120 ? '' : $search,
            'client_id' => $clientId,
            'status' => in_array($status, ['draft', 'creating', 'scheduled', 'active', 'failed'], true) ? $status : null,
            'structure' => in_array($structure, ['group', 'community'], true) ? $structure : null,
            'sort' => in_array($sort, ['recent', 'oldest', 'alphabetical', 'alphabetical_desc'], true) ? $sort : 'recent',
            'page' => is_int($page) ? $page : 1,
            'per_page' => self::PER_PAGE,
        ];
    }

    private function userId(Request $request): int
    {
        $user = $request->user();

        return $user instanceof User ? (int) $user->id : 0;
    }
}
