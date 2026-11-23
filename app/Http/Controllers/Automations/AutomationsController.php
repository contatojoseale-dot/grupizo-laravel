<?php

declare(strict_types=1);

namespace App\Http\Controllers\Automations;

use App\Domain\Accounts\InstallationPolicy;
use App\Domain\Automations\AutomationCatalog;
use App\Domain\Automations\AutomationEventBus;
use App\Domain\Automations\AutomationFolderRepository;
use App\Domain\Automations\AutomationRepository;
use App\Domain\Automations\AutomationWorkflow;
use App\Domain\Clients\ClientContext;
use App\Domain\Security\AuditLogger;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use LogicException;
use Throwable;

/**
 * Central de Automações do cliente ativo (antes public/automations.php): pastas, filtros, paginação e as ações dos
 * cartões (criar, mover, ativar, duplicar, excluir e executar).
 */
final class AutomationsController extends Controller
{
    private const PER_PAGE = 10;
    private const RETURN_PATH = '#^/automations(?:\?[a-zA-Z0-9_=&%+.\[\]-]*)?$#';

    public function __construct(
        private readonly ClientContext $clientContext,
        private readonly AutomationRepository $automations,
        private readonly AutomationFolderRepository $folders,
        private readonly AutomationCatalog $catalog,
        private readonly AutomationWorkflow $workflows,
    ) {
    }

    public function index(Request $request): View|RedirectResponse
    {
        $userId = $this->userId($request);
        $client = $this->clientContext->current($userId, $request);
        if ($client === null) {
            return redirect()->route('dashboard');
        }
        $clientId = $client['id'];
        $search = mb_substr(trim(is_string($request->query('q')) ? $request->query('q') : ''), 0, 120);
        $status = in_array($request->query('status'), ['draft', 'active', 'inactive', 'error'], true) ? (string) $request->query('status') : '';
        $sort = in_array($request->query('sort'), ['updated', 'name', 'executions', 'created'], true) ? (string) $request->query('sort') : 'updated';
        $folders = $this->folders->allForClient($clientId, $userId);
        $folderFilter = $this->folderFilter($request, $clientId, $userId);
        $page = filter_var($request->query('page'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $pagination = $this->automations->paginateForClient($clientId, $userId, $search, $status, $folderFilter, $sort, is_int($page) ? $page : 1, self::PER_PAGE);
        $summary = $this->automations->summaryForClient($clientId, $userId, InstallationPolicy::CODE);
        $currentPage = (int) $pagination['page'];
        $total = (int) $pagination['total'];
        $queryParameters = array_filter([
            'q' => $search !== '' ? $search : null,
            'status' => $status !== '' ? $status : null,
            'sort' => $sort !== 'updated' ? $sort : null,
            'folder' => $folderFilter === 0 ? 'none' : (is_int($folderFilter) ? (string) $folderFilter : null),
            'page' => $currentPage > 1 ? $currentPage : null,
        ], static fn (mixed $value): bool => $value !== null);
        $averageMs = (int) $summary['average_duration_ms'];

        return view('automations.index', [
            'activeClient' => $client,
            'templates' => $this->catalog->templates(),
            'search' => $search,
            'status' => $status,
            'sort' => $sort,
            'folders' => $folders,
            'folderFilter' => $folderFilter,
            'activeFolderName' => $this->folderName($folders, $folderFilter),
            'automations' => array_map($this->withCard(...), $pagination['items']),
            'automationTotal' => $total,
            'currentPage' => $currentPage,
            'totalPages' => (int) $pagination['pages'],
            'firstAutomation' => $total === 0 ? 0 : (($currentPage - 1) * (int) $pagination['per_page']) + 1,
            'lastAutomation' => min($total, $currentPage * (int) $pagination['per_page']),
            'summary' => $summary,
            'averageDuration' => $averageMs >= 1000 ? number_format($averageMs / 1000, 1, ',', '.') . ' s' : number_format($averageMs, 0, ',', '.') . ' ms',
            'queryParameters' => $queryParameters,
            'returnUrl' => '/automations' . ($queryParameters === [] ? '' : '?' . http_build_query($queryParameters)),
            'paginationSlots' => $this->paginationSlots($currentPage, (int) $pagination['pages']),
        ]);
    }

    public function update(Request $request, AutomationEventBus $events, AuditLogger $audit): RedirectResponse
    {
        $userId = $this->userId($request);
        $client = $this->clientContext->current($userId, $request);
        if ($client === null) {
            return redirect()->route('dashboard');
        }
        $clientId = $client['id'];
        $returnTo = is_string($request->input('return_to')) && preg_match(self::RETURN_PATH, $request->input('return_to')) === 1
            ? $request->input('return_to')
            : '/automations';
        $action = is_string($request->input('action')) ? $request->input('action') : '';

        try {
            if ($action === 'create_folder') {
                $folderId = $this->folders->create($clientId, $userId, $this->text($request, 'folder_name'));
                $audit->record('automation_folder_created', $userId, ['folder_id' => $folderId, 'client_id' => $clientId], $request);

                return redirect()->route('automations.index', ['folder' => $folderId])
                    ->with('success', __('automations.feedback.pasta_criada_agora_voce_ja_pode_mover_automacoes_para_ela'));
            }
            if ($action === 'rename_folder' || $action === 'delete_folder') {
                return $this->folderAction($request, $action, $clientId, $userId, $returnTo, $audit);
            }
            if ($action === 'create') {
                return $this->create($request, $clientId, $userId, $audit);
            }

            $automationId = $this->positive($request, 'automation_id');
            if ($automationId === null) {
                throw new LogicException(__('automations.feedback.selecione_uma_automacao_valida'));
            }
            if ($action === 'duplicate') {
                $copyId = $this->automations->duplicate($automationId, $clientId, $userId);
                $audit->record('automation_duplicated', $userId, ['automation_id' => $automationId, 'copy_id' => $copyId, 'client_id' => $clientId], $request);

                return redirect()->route('automations.show', ['automation' => $copyId]);
            }
            $message = match ($action) {
                'move' => $this->move($request, $automationId, $clientId, $userId),
                'toggle' => $this->toggle($request, $automationId, $clientId, $userId),
                'delete' => $this->delete($request, $automationId, $clientId, $userId, $audit),
                'execute' => $this->execute($request, $automationId, $clientId, $userId, $events, $audit),
                default => throw new LogicException(__('automations.feedback.acao_nao_reconhecida')),
            };

            return redirect()->to($returnTo)->with('success', $message);
        } catch (LogicException $exception) {
            return redirect()->to($returnTo)->with('error', $exception->getMessage());
        } catch (Throwable $exception) {
            Log::error('Falha na central de Automações.', ['exception' => $exception::class, 'message' => $exception->getMessage()]);

            return redirect()->to($returnTo)->with('error', __('automations.feedback.nao_foi_possivel_concluir_esta_acao_agora'));
        }
    }

    private function folderAction(Request $request, string $action, int $clientId, int $userId, string $returnTo, AuditLogger $audit): RedirectResponse
    {
        $folderId = $this->positive($request, 'folder_id');
        if ($folderId === null) {
            throw new LogicException(__('automations.feedback.selecione_uma_pasta_valida'));
        }
        if ($action === 'rename_folder') {
            if (!$this->folders->rename($folderId, $clientId, $userId, $this->text($request, 'folder_name'))) {
                throw new LogicException(__('automations.feedback.a_pasta_nao_foi_encontrada'));
            }
            $audit->record('automation_folder_renamed', $userId, ['folder_id' => $folderId, 'client_id' => $clientId], $request);

            return redirect()->to($returnTo)->with('success', __('automations.feedback.pasta_renomeada'));
        }
        if (!$this->folders->delete($folderId, $clientId, $userId)) {
            throw new LogicException(__('automations.feedback.a_pasta_nao_foi_encontrada'));
        }
        $audit->record('automation_folder_deleted', $userId, ['folder_id' => $folderId, 'client_id' => $clientId], $request);

        return redirect()->route('automations.index')->with('success', __('automations.feedback.pasta_removida_as_automacoes_foram_mantidas_fora_de_pastas'));
    }

    private function create(Request $request, int $clientId, int $userId, AuditLogger $audit): RedirectResponse
    {
        $templateKey = $this->text($request, 'template') !== '' ? $this->text($request, 'template') : 'blank';
        $template = $this->catalog->templates()[$templateKey] ?? null;
        if (!is_array($template) || ($template['available'] ?? false) !== true) {
            throw new LogicException(__('automations.feedback.este_modelo_ainda_nao_esta_disponivel'));
        }
        $name = trim($this->text($request, 'name'));
        $description = $request->has('description') ? trim($this->text($request, 'description')) : trim((string) $template['description']);
        $automationId = $this->automations->create(
            $clientId,
            $userId,
            $name !== '' ? $name : (string) $template['name'],
            $description,
            (array) $template['workflow'],
            $this->positive($request, 'folder_id'),
        );
        $audit->record('automation_created', $userId, ['automation_id' => $automationId, 'client_id' => $clientId, 'template' => $templateKey], $request);

        return redirect()->route('automations.show', ['automation' => $automationId]);
    }

    private function move(Request $request, int $automationId, int $clientId, int $userId): string
    {
        $folderId = $this->positive($request, 'folder_id');
        if (!$this->folders->moveAutomation($automationId, $folderId, $clientId, $userId)) {
            throw new LogicException(__('automations.feedback.a_automacao_nao_foi_encontrada'));
        }

        return $folderId === null ? __('automations.feedback.automacao_removida_da_pasta') : __('automations.feedback.automacao_movida_para_a_pasta_selecionada');
    }

    private function toggle(Request $request, int $automationId, int $clientId, int $userId): string
    {
        $active = $request->input('active') === '1';
        if (!$this->automations->setActive($automationId, $clientId, $userId, $active)) {
            throw new LogicException($active ? __('automations.feedback.publique_a_automacao_antes_de_ativa_la') : __('automations.feedback.a_automacao_nao_foi_encontrada'));
        }

        return $active ? __('automations.feedback.automacao_ativada') : __('automations.feedback.automacao_pausada');
    }

    private function delete(Request $request, int $automationId, int $clientId, int $userId, AuditLogger $audit): string
    {
        if (!$this->automations->delete($automationId, $clientId, $userId)) {
            throw new LogicException(__('automations.feedback.a_automacao_nao_foi_encontrada'));
        }
        $audit->record('automation_deleted', $userId, ['automation_id' => $automationId, 'client_id' => $clientId], $request);

        return __('automations.feedback.automacao_removida_com_seguranca');
    }

    private function execute(Request $request, int $automationId, int $clientId, int $userId, AutomationEventBus $events, AuditLogger $audit): string
    {
        if ($events->publishManual($automationId, $clientId, $userId) < 1) {
            throw new LogicException(__('automations.feedback.a_execucao_nao_foi_adicionada_a_fila'));
        }
        $audit->record('automation_manual_execution_queued', $userId, ['automation_id' => $automationId, 'client_id' => $clientId], $request);

        return __('automations.feedback.execucao_adicionada_a_fila');
    }

    /** Pasta do filtro: 0 para "fora de pastas", o id quando a pasta é do cliente, null para todas. */
    private function folderFilter(Request $request, int $clientId, int $userId): ?int
    {
        $folder = is_string($request->query('folder')) ? $request->query('folder') : '';
        if ($folder === 'none') {
            return 0;
        }

        return ctype_digit($folder) && (int) $folder > 0 && is_array($this->folders->findOwned((int) $folder, $clientId, $userId)) ? (int) $folder : null;
    }

    /** @param list<array<string, mixed>> $folders */
    private function folderName(array $folders, ?int $folderFilter): ?string
    {
        if ($folderFilter === 0) {
            return __('automations.folder.outside');
        }
        foreach ($folders as $folder) {
            if ($folderFilter !== null && (int) $folder['id'] === $folderFilter) {
                return (string) $folder['name'];
            }
        }

        return null;
    }

    /**
     * Dados do cartão. Um workflow legado ou corrompido não pode derrubar a biblioteca: o cartão aparece com status
     * de atenção, para poder ser removido.
     *
     * @param array<string, mixed> $automation
     * @return array<string, mixed>
     */
    private function withCard(array $automation): array
    {
        try {
            $workflow = $this->workflows->decode((string) $automation['draft_workflow_json']);
            $trigger = $this->workflows->trigger($workflow);
            $definition = $this->catalog->nodes()[(string) $trigger['type']] ?? ['label' => __('automations.catalog.trigger')];
            $card = ['invalid' => false, 'node_count' => count($workflow['nodes']), 'trigger_label' => (string) $definition['label'], 'status' => (string) $automation['status']];
        } catch (Throwable $exception) {
            $raw = json_decode((string) $automation['draft_workflow_json'], true);
            $card = [
                'invalid' => true,
                'node_count' => is_array($raw) && is_array($raw['nodes'] ?? null) ? count($raw['nodes']) : 0,
                'trigger_label' => __('automations.catalog.review_needed'),
                'status' => 'error',
            ];
            Log::warning('Automação com workflow incompatível.', ['automation_id' => (int) $automation['id'], 'message' => $exception->getMessage()]);
        }

        return [...$automation, 'card' => $card];
    }

    /** @return list<int|null> números de página, com null onde entram reticências */
    private function paginationSlots(int $currentPage, int $totalPages): array
    {
        if ($totalPages <= 1) {
            return [];
        }
        $visible = $totalPages <= 7
            ? range(1, $totalPages)
            : array_values(array_unique(array_filter(
                [1, $currentPage - 2, $currentPage - 1, $currentPage, $currentPage + 1, $currentPage + 2, $totalPages],
                static fn (int $page): bool => $page >= 1 && $page <= $totalPages,
            )));
        sort($visible);
        $slots = [];
        $previous = 0;
        foreach ($visible as $page) {
            if ($previous > 0 && $page > $previous + 1) {
                $slots[] = null;
            }
            $slots[] = $page;
            $previous = $page;
        }

        return $slots;
    }

    private function positive(Request $request, string $field): ?int
    {
        $value = filter_var($request->input($field), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return is_int($value) ? $value : null;
    }

    private function text(Request $request, string $field): string
    {
        $value = $request->input($field);

        return is_string($value) ? $value : '';
    }

    private function userId(Request $request): int
    {
        $user = $request->user();

        return $user instanceof User ? (int) $user->id : 0;
    }
}
