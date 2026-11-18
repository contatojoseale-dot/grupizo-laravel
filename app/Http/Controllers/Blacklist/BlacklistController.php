<?php

declare(strict_types=1);

namespace App\Http\Controllers\Blacklist;

use App\Domain\Blacklist\BlacklistEnforcementQueue;
use App\Domain\Blacklist\BlacklistRepository;
use App\Domain\Security\AuditLogger;
use App\Http\Controllers\Controller;
use App\Http\Requests\Blacklist\BlacklistActionRequest;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use LogicException;
use Throwable;

/**
 * Lista de Bloqueio da empresa, que vale para todos os clientes (antes public/blacklist.php). O acesso é limitado ao
 * dono e a membros com acesso a todos os clientes pelo middleware grupizo.full-access.
 */
final class BlacklistController extends Controller
{
    private const PER_PAGE = 20;

    public function __construct(
        private readonly BlacklistRepository $blacklist,
    ) {
    }

    public function index(Request $request): View
    {
        $search = $request->query('q', '');
        $search = mb_substr(trim(is_string($search) ? $search : ''), 0, 120);
        $page = filter_var($request->query('page'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $page = is_int($page) ? $page : 1;

        $result = $this->blacklist->paginate($this->userId($request), $search, $page, self::PER_PAGE);
        $total = (int) $result['total'];

        return view('blacklist.index', [
            'search' => $search,
            'page' => $page,
            'entries' => $result['items'],
            'total' => $total,
            'totalPages' => max(1, (int) ceil($total / max(1, (int) $result['per_page']))),
        ]);
    }

    public function update(BlacklistActionRequest $request, BlacklistEnforcementQueue $enforcement, AuditLogger $audit): RedirectResponse
    {
        $userId = $this->userId($request);

        try {
            $message = $request->action() === 'add'
                ? $this->add($request, $userId, $enforcement, $audit)
                : $this->remove($request, $userId, $audit);
        } catch (LogicException $exception) {
            return back()->withErrors(['action' => $exception->getMessage()]);
        } catch (Throwable $exception) {
            Log::error('Falha ao gerenciar a Lista de Bloqueio.', ['exception' => $exception::class, 'message' => $exception->getMessage()]);

            return back()->with('error', __('blacklist.errors.action_failed'));
        }

        return redirect()->route('blacklist.index')->with('success', $message);
    }

    private function add(BlacklistActionRequest $request, int $userId, BlacklistEnforcementQueue $enforcement, AuditLogger $audit): string
    {
        $entry = $this->blacklist->add(
            $userId,
            (string) $request->input('phone', ''),
            $request->optionalText('name'),
            $request->optionalText('reason'),
        );
        $connectionIds = $this->blacklist->connectedConnectionIds($userId);
        $queued = $connectionIds === []
            ? null
            : $enforcement->queue($connectionIds, $entry['phone_normalized'] . '@s.whatsapp.net');
        $audit->record('blacklist_entry_saved', $userId, [
            'entry_id' => $entry['id'],
            'connected_accounts' => count($connectionIds),
            'enforcement_queued' => is_array($queued),
        ], $request);

        if ($connectionIds === []) {
            return __('blacklist.success.added_no_connection');
        }

        return is_array($queued) ? __('blacklist.success.added_queued') : __('blacklist.success.added_rule_active');
    }

    private function remove(BlacklistActionRequest $request, int $userId, AuditLogger $audit): string
    {
        $entryId = (int) $request->entryId();
        if (!$this->blacklist->remove($userId, $entryId)) {
            throw new LogicException(__('blacklist.errors.not_found'));
        }
        $audit->record('blacklist_entry_removed', $userId, ['entry_id' => $entryId], $request);

        return __('blacklist.success.removed');
    }

    private function userId(Request $request): int
    {
        $user = $request->user();

        return $user instanceof User ? (int) $user->id : 0;
    }
}
