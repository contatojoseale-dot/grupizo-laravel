<?php

declare(strict_types=1);

namespace App\Http\Controllers\Contacts;

use App\Domain\Clients\ClientContext;
use App\Domain\Contacts\ContactBroadcastSender;
use App\Domain\Contacts\ContactCsvParser;
use App\Domain\Contacts\ContactRepository;
use App\Domain\Security\AuditLogger;
use App\Http\Controllers\Controller;
use App\Http\Requests\Contacts\ContactActionRequest;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use LogicException;
use Throwable;

/**
 * Tela de Contatos do cliente ativo (antes public/contacts.php e public/api/contact.php).
 */
final class ContactsController extends Controller
{
    private const PER_PAGE = 25;

    public function __construct(
        private readonly ClientContext $clientContext,
        private readonly ContactRepository $contacts,
    ) {
    }

    public function index(Request $request, ContactBroadcastSender $broadcasts): View|RedirectResponse
    {
        $userId = $this->userId($request);
        $client = $this->clientContext->current($userId, $request);
        if ($client === null) {
            return redirect()->route('dashboard');
        }

        $filters = $this->filters($request);
        $page = $this->contacts->paginateForClient($client['id'], $userId, $filters);
        $total = (int) $page['total'];

        return view('contacts.index', [
            'activeClient' => $client,
            'filters' => $filters,
            'contacts' => $page['items'],
            'totalContacts' => $total,
            'totalPages' => max(1, (int) ceil($total / max(1, (int) $page['per_page']))),
            'filterOptions' => $this->contacts->filterOptions($client['id'], $userId),
            'connectedAccounts' => $broadcasts->connectedAccounts($client['id'], $userId),
        ]);
    }

    public function update(ContactActionRequest $request, ContactBroadcastSender $broadcasts, AuditLogger $audit): RedirectResponse
    {
        $userId = $this->userId($request);
        $client = $this->clientContext->current($userId, $request);
        if ($client === null) {
            return redirect()->route('dashboard');
        }
        $clientId = $client['id'];

        try {
            $message = match ($request->action()) {
                'update_contact_name' => $this->updateName($request, $clientId, $userId),
                'import_contacts' => $this->import($request, $clientId, $userId, $audit),
                'bulk_add_tag', 'bulk_remove_tag' => $this->bulkTag($request, $clientId, $userId),
                'bulk_delete' => $this->bulkDelete($request, $clientId, $userId, $audit),
                'contact_broadcast' => $this->broadcast($request, $clientId, $userId, $broadcasts, $audit),
                default => throw new LogicException(__('contacts.errors.unknown_action')),
            };
        } catch (LogicException $exception) {
            return back()->withErrors(['action' => $exception->getMessage()]);
        } catch (Throwable $exception) {
            Log::error('Falha ao gerenciar contatos.', ['exception' => $exception::class, 'message' => $exception->getMessage()]);

            return back()->withErrors(['action' => __('contacts.errors.action_failed')]);
        }

        return redirect()->route('contacts.index')->with('success', $message);
    }

    /** Detalhes de um contato para o painel lateral (antes public/api/contact.php). */
    public function details(Request $request): JsonResponse
    {
        $userId = $this->userId($request);
        $client = $this->clientContext->current($userId, $request);
        $contactId = filter_var($request->query('contact'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $contact = $client !== null && is_int($contactId)
            ? $this->contacts->detailsForClient($contactId, $client['id'], $userId)
            : false;

        $response = is_array($contact)
            ? response()->json(['contact' => $contact], 200, [], JSON_UNESCAPED_UNICODE)
            : response()->json(['error' => 'not_found'], 404);

        return $response->header('Cache-Control', 'no-store, private');
    }

    private function updateName(ContactActionRequest $request, int $clientId, int $userId): string
    {
        $contactId = (int) $request->positiveInt('contact_id');
        if (!$this->contacts->updateNameForClient($contactId, $clientId, $userId, $request->text('contact_name'))) {
            throw new LogicException(__('contacts.errors.not_found'));
        }

        return __('contacts.success.name_updated');
    }

    private function import(ContactActionRequest $request, int $clientId, int $userId, AuditLogger $audit): string
    {
        $tagId = $request->text('new_tag_name') !== ''
            ? $this->contacts->createTag($clientId, $userId, $request->text('new_tag_name'))
            : $request->positiveInt('tag_id');

        $file = $request->csvFile();
        $handle = $file === null ? false : fopen($file->getRealPath(), 'rb');
        if ($handle === false) {
            throw new LogicException(__('contacts.errors.csv_read'));
        }
        try {
            $rows = ContactCsvParser::parse($handle);
        } finally {
            fclose($handle);
        }

        $result = $this->contacts->importForClient($clientId, $userId, $rows, $tagId);
        $audit->record('contacts_imported', $userId, $result, $request);

        return trans_choice('contacts.import.new', (int) $result['new'], ['count' => $this->number((int) $result['new'])])
            . '; '
            . trans_choice('contacts.import.updated', (int) $result['updated'], ['count' => $this->number((int) $result['updated'])]);
    }

    private function bulkTag(ContactActionRequest $request, int $clientId, int $userId): string
    {
        $remove = $request->action() === 'bulk_remove_tag';
        $tagId = !$remove && $request->text('new_tag_name') !== ''
            ? $this->contacts->createTag($clientId, $userId, $request->text('new_tag_name'))
            : (int) $request->positiveInt('tag_id');

        $this->contacts->bulkTag($clientId, $userId, $request->contactIds(), $tagId, $remove);

        return $remove ? __('contacts.success.tag_removed') : __('contacts.success.tag_added');
    }

    private function bulkDelete(ContactActionRequest $request, int $clientId, int $userId, AuditLogger $audit): string
    {
        $deleted = $this->contacts->deleteBulk($clientId, $userId, $request->contactIds());
        $audit->record('contacts_deleted', $userId, ['count' => $deleted], $request);

        return trans_choice('contacts.success.deleted', $deleted);
    }

    private function broadcast(
        ContactActionRequest $request,
        int $clientId,
        int $userId,
        ContactBroadcastSender $broadcasts,
        AuditLogger $audit,
    ): string {
        $accountId = (int) $request->positiveInt('whatsapp_account_id');
        $message = $request->text('message');
        $phones = $this->contacts->recipientPhones($clientId, $userId, $request->contactIds());
        if ($phones === []) {
            throw new LogicException(__('contacts.errors.no_recipients'));
        }

        // Repetir o mesmo formulário com o mesmo conteúdo mantém a mesma identidade de lote no conector.
        $operationId = substr(hash('sha256', (string) $request->input('_token', '') . '|' . $accountId . '|'
            . json_encode($phones, JSON_THROW_ON_ERROR) . '|' . $message), 0, 32);
        $delivery = $broadcasts->queue($clientId, $userId, $accountId, $phones, $message, $operationId);
        if ($delivery === null) {
            throw new LogicException(__('contacts.errors.connector_unconfirmed'));
        }
        $audit->record('contact_broadcast_queued', $userId, ['requested' => count($phones), 'job_id' => $delivery['id']], $request);

        return trans_choice('contacts.success.broadcast_queued', count($phones), ['count' => $this->number(count($phones))]);
    }

    /**
     * @return array{search: string, campaign_id: ?int, community_id: ?int, tag_id: ?int, date: string, page: int, per_page: int}
     */
    private function filters(Request $request): array
    {
        $positive = static function (mixed $value): ?int {
            $number = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

            return is_int($number) ? $number : null;
        };
        $search = $request->query('q', '');
        $date = $request->query('date', '');

        return [
            'search' => mb_substr(trim(is_string($search) ? $search : ''), 0, 120),
            'campaign_id' => $positive($request->query('campaign')),
            'community_id' => $positive($request->query('community')),
            'tag_id' => $positive($request->query('tag')),
            'date' => is_string($date) && in_array($date, ['7', '30', '90'], true) ? $date : '',
            'page' => $positive($request->query('page')) ?? 1,
            'per_page' => self::PER_PAGE,
        ];
    }

    private function number(int $value): string
    {
        return \App\Support\LocaleFormat::number($value);
    }

    private function userId(Request $request): int
    {
        $user = $request->user();

        return $user instanceof User ? (int) $user->id : 0;
    }
}
