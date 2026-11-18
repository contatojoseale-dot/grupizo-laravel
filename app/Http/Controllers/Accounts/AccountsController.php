<?php

declare(strict_types=1);

namespace App\Http\Controllers\Accounts;

use App\Domain\Accounts\InstallationPolicy;
use App\Domain\Clients\ClientContext;
use App\Domain\Clients\ClientService;
use App\Domain\Security\AuditLogger;
use App\Domain\WhatsApp\WhatsAppAccountRepository;
use App\Domain\WhatsApp\WhatsAppConnectionSynchronizer;
use App\Domain\WhatsApp\WhatsAppConnector;
use App\Http\Controllers\Controller;
use App\Http\Requests\Accounts\AccountActionRequest;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use LogicException;
use Throwable;

/**
 * Central de contas (antes public/accounts.php): aparece quando nenhum cliente está ativo e reúne os clientes, com os
 * números de cada um. Com um cliente ativo, quem chega aqui vai direto para a tela de Números.
 */
final class AccountsController extends Controller
{
    private const OWNER_ONLY = 'Somente o proprietário pode adicionar clientes.';

    public function __construct(
        private readonly ClientContext $clientContext,
        private readonly ClientService $clients,
        private readonly WhatsAppAccountRepository $accounts,
        private readonly WhatsAppConnector $connector,
        private readonly WhatsAppConnectionSynchronizer $synchronizer,
        private readonly AuditLogger $audit,
    ) {
    }

    public function index(Request $request): View|RedirectResponse
    {
        $userId = $this->userId($request);
        if ($this->clientContext->current($userId, $request) !== null) {
            return redirect()->route('numbers.index');
        }

        $clients = $this->clients->allForUser($userId);
        $accountsByClient = [];
        foreach ($this->synchronizer->synchronize($this->accounts->allForUser($userId)) as $account) {
            $accountsByClient[(int) $account['client_id']][] = $account;
        }

        $requested = $request->query('connection');
        $selected = is_string($requested) && preg_match('/^[a-f0-9]{32}$/', $requested) === 1
            ? $this->accounts->findOwnedByConnectionId($requested, $userId)
            : null;
        if ($selected !== null) {
            $selected['client_name'] = (string) ($this->clients->findAccessible((int) $selected['client_id'], $userId)['name'] ?? '');
        }

        return view('accounts.index', [
            'clients' => $clients,
            'accountsByClient' => $accountsByClient,
            'canAddClient' => InstallationPolicy::allows('clients'),
            'numberLimitReached' => !InstallationPolicy::allows('whatsapp'),
            'selectedConnection' => $selected,
        ]);
    }

    public function update(AccountActionRequest $request): RedirectResponse
    {
        $userId = $this->userId($request);
        if ($this->clientContext->current($userId, $request) !== null) {
            return redirect()->route('numbers.index');
        }

        try {
            return match ($request->action()) {
                'create_client' => $this->createClient($request, $userId),
                'delete_client' => $this->deleteClient($request, $userId),
                'register_number' => $this->registerNumber($request, $userId),
                'connect_whatsapp' => $this->connect($request, $userId),
                default => throw new LogicException(__('accounts.errors.action')),
            };
        } catch (LogicException $exception) {
            return $this->fail($exception->getMessage());
        } catch (Throwable $exception) {
            Log::error('Falha ao gerenciar contas do WhatsApp.', ['exception' => $exception::class, 'message' => $exception->getMessage()]);

            return $this->fail(__('accounts.errors.action'));
        }
    }

    private function createClient(AccountActionRequest $request, int $userId): RedirectResponse
    {
        $this->assertNoProblem($request->clientNameProblem());
        try {
            $clientId = $this->clients->create($userId, $request->clientName());
        } catch (UniqueConstraintViolationException) {
            throw new LogicException(__('accounts.center.duplicate'));
        } catch (LogicException $exception) {
            throw new LogicException($exception->getMessage() === self::OWNER_ONLY ? __('accounts.center.owner_only') : $exception->getMessage());
        }
        $this->audit->record('client_created', $userId, ['client_id' => $clientId], $request);
        // Como no original, o cliente novo abre a tela de Números para cadastrar os números dele.
        $this->clientContext->select($userId, $clientId, $request);

        return redirect()->route('numbers.index')->with('success', __('accounts.center.created'));
    }

    private function deleteClient(AccountActionRequest $request, int $userId): RedirectResponse
    {
        $clientId = $request->clientId();
        $client = $clientId === null ? null : $this->clients->findAccessible($clientId, $userId);
        if ($client === null) {
            throw new LogicException(__('accounts.errors.client_missing'));
        }
        // As sessões do WhatsApp são encerradas antes; se alguma falhar, nada é apagado.
        foreach ($this->accounts->allForClientOwned($client['id'], $userId) as $account) {
            if (!$this->connector->deleteConnection((string) $account['connection_id'])) {
                throw new LogicException(__('accounts.center.delete_sessions'));
            }
        }
        if (!$this->clients->deleteOwned($client['id'], $userId)) {
            throw new LogicException(__('sidebar.clients.errors.delete_failed'));
        }
        $this->audit->record('client_deleted', $userId, ['client_id' => $client['id']], $request);

        return $this->done(__('accounts.center.deleted'));
    }

    private function registerNumber(AccountActionRequest $request, int $userId): RedirectResponse
    {
        $clientId = $request->clientId();
        if ($clientId === null || $this->clients->findAccessible($clientId, $userId) === null) {
            throw new LogicException(__('accounts.errors.client_missing'));
        }
        $this->assertNoProblem($request->nameProblem(), $request->phoneProblem());
        try {
            $this->accounts->registerNumber($clientId, bin2hex(random_bytes(16)), $request->displayName(), $request->phone());
        } catch (UniqueConstraintViolationException) {
            throw new LogicException(__('accounts.errors.duplicate_phone'));
        }
        $this->audit->record('whatsapp_number_registered', $userId, [], $request);

        return $this->done(__('accounts.success.registered'));
    }

    private function connect(AccountActionRequest $request, int $userId): RedirectResponse
    {
        $connectionId = $request->connectionId();
        $account = $connectionId === null ? null : $this->accounts->findOwnedByConnectionId($connectionId, $userId);
        if ($connectionId === null || $account === null) {
            throw new LogicException(__('accounts.errors.number_missing'));
        }
        if ($account['connection_status'] === 'connected') {
            throw new LogicException(__('accounts.errors.already_connected'));
        }
        // Conectar de novo pode levar o número para outro worker, se o atual estiver fora do ar.
        $connection = $this->connector->startConnection($connectionId, true);
        if ($connection === null) {
            throw new LogicException(__('accounts.errors.start_failed'));
        }
        $this->synchronizer->synchronizeAccount($account, $connection);
        $this->audit->record('whatsapp_connection_started', $userId, [], $request);

        return redirect()->route('accounts.index', ['connection' => $connectionId])->with('success', __('accounts.success.scan_qr'));
    }

    /** A primeira regra quebrada, na ordem em que foram passadas, vira a mensagem de erro. */
    private function assertNoProblem(?string ...$problems): void
    {
        foreach ($problems as $problem) {
            if ($problem !== null) {
                throw new LogicException($problem);
            }
        }
    }

    private function done(string $message): RedirectResponse
    {
        return redirect()->route('accounts.index')->with('success', $message);
    }

    private function fail(string $message): RedirectResponse
    {
        return redirect()->route('accounts.index')->withErrors(['action' => $message]);
    }

    private function userId(Request $request): int
    {
        $user = $request->user();

        return $user instanceof User ? (int) $user->id : 0;
    }
}
