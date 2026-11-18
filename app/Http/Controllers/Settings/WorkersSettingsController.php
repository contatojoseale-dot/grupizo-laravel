<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Domain\Security\AuditLogger;
use App\Domain\WhatsApp\WhatsAppConnector;
use App\Domain\Workers\EgressGateway;
use App\Domain\Workers\ExternalWorkerRepository;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use LogicException;
use Throwable;

/**
 * Workers externos da instalação (antes public/settings-workers.php e api/workers-status.php): pareamento, métricas ao
 * vivo, revogação, em qual worker cada número do WhatsApp está e o envio direto quando nenhum worker responde.
 * Só administradores da instalação (middleware grupizo.admin).
 */
final class WorkersSettingsController extends Controller
{
    private const PAIRING_FLASH = 'worker_pairing';

    public function __construct(
        private readonly ExternalWorkerRepository $workers,
        private readonly EgressGateway $egress,
        private readonly WhatsAppConnector $connector,
    ) {
    }

    public function show(Request $request): View
    {
        $safeAppUrl = $this->safeAppUrl();
        $pairingCode = $request->session()->get(self::PAIRING_FLASH);
        $command = is_string($pairingCode) && $safeAppUrl !== null && preg_match('/^[A-Za-z0-9_-]{20,64}$/D', $pairingCode) === 1
            ? 'curl -fsSL ' . $safeAppUrl . '/worker/install.sh | sudo bash -s -- ' . $safeAppUrl . ' ' . $pairingCode
            : null;

        $tunnels = $this->connector->workerTunnels();
        $workers = $this->workers->panelStatus($tunnels);
        $whatsappNumbers = DB::table('whatsapp_accounts')
            ->whereNotNull('connection_id')
            ->where('connection_id', '<>', '')
            ->orderBy('display_name')
            ->orderBy('id')
            ->get(['connection_id', 'display_name', 'phone_number', 'connection_status'])
            ->map(static fn (object $row): array => (array) $row)
            ->all();

        return view('settings.workers', [
            'command' => $command,
            'updateCommand' => $safeAppUrl !== null ? 'curl -fsSL ' . $safeAppUrl . '/worker/install.sh | sudo bash -s -- update' : '',
            'tunnels' => $tunnels,
            'tunnelWorkers' => is_array($tunnels['workers'] ?? null) ? array_values(array_filter($tunnels['workers'], 'is_array')) : [],
            'assignments' => is_array($tunnels['assignments'] ?? null) ? $tunnels['assignments'] : [],
            'workers' => $workers,
            'hasPaired' => $this->workers->hasPairedWorkers(),
            'fallback' => $this->workers->allowDirectFallback(),
            'queue' => $this->egress->queueStats(),
            'whatsappNumbers' => $whatsappNumbers,
            'onlineCount' => count(array_filter($workers, static fn (array $worker): bool => $worker['state'] === 'online')),
            'pairedCount' => count(array_filter($workers, static fn (array $worker): bool => $worker['state'] !== 'pending')),
            'numbersOnWorkers' => array_sum(array_map(static fn (array $worker): int => (int) $worker['whatsapp']['numbers'], $workers)),
            'settingsSuccess' => $request->session()->get('settings_success'),
            'settingsError' => $request->session()->get('settings_error'),
        ]);
    }

    public function update(Request $request, AuditLogger $audit): RedirectResponse
    {
        $userId = $this->userId($request);
        try {
            $action = $this->text($request, 'action');
            if ($action === 'create') {
                // Mostrado uma única vez: só o hash do código de pareamento fica guardado.
                $pairing = $this->workers->createPairing($this->text($request, 'name'), $userId);
                $request->session()->flash(self::PAIRING_FLASH, $pairing['code']);
            } elseif ($action === 'revoke') {
                $this->workers->revoke($this->positiveInt($request, 'worker_id'), $userId);
                $request->session()->flash('settings_success', __('installation.workers_revoked'));
            } elseif ($action === 'assign_whatsapp') {
                $connectionId = $this->text($request, 'connection_id');
                $workerId = $this->positiveInt($request, 'worker_id');
                if (preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $connectionId) !== 1 || $workerId < 1
                    || $this->connector->assignWorker($connectionId, $workerId) === null) {
                    throw new LogicException('assign_failed');
                }
                $audit->record('external_worker_whatsapp_assigned', $userId, ['resource_type' => 'worker', 'resource_id' => $workerId], $request);
                $request->session()->flash('settings_success', __('installation.workers_whatsapp_moved'));
            } elseif ($action === 'fallback') {
                $this->workers->setAllowDirectFallback($this->text($request, 'allow_direct_fallback') === 'true', $userId);
                $request->session()->flash('settings_success', __('installation.saved'));
            } else {
                throw new LogicException('invalid_action');
            }
        } catch (LogicException) {
            $request->session()->flash('settings_error', __('settings.common.invalid_request'));
        } catch (Throwable $exception) {
            Log::error('Falha ao gerenciar os workers externos.', ['exception' => $exception::class, 'message' => $exception->getMessage()]);
            $request->session()->flash('settings_error', __('settings.common.invalid_request'));
        }

        return redirect()->to(route('settings.workers'), 303);
    }

    /** Estado ao vivo dos workers para a atualização automática da tela. */
    public function status(): JsonResponse
    {
        $tunnels = $this->connector->workerTunnels();

        return response()->json([
            'workers' => $this->workers->panelStatus($tunnels),
            'queue' => $this->egress->queueStats(),
            'assignments' => is_array($tunnels['assignments'] ?? null) ? $tunnels['assignments'] : [],
            'connector' => $tunnels !== null,
        ], 200, ['Cache-Control' => 'no-store, private'], JSON_UNESCAPED_UNICODE);
    }

    /** Endereço público só se for HTTPS sem caminho: entra num comando copiado para um terminal com sudo. */
    private function safeAppUrl(): ?string
    {
        $appUrl = rtrim((string) config('app.url', ''), '/');

        return preg_match('#^https://[A-Za-z0-9.-]+(?::[0-9]+)?$#D', $appUrl) === 1 ? $appUrl : null;
    }

    private function text(Request $request, string $field): string
    {
        $value = $request->input($field, '');

        return is_string($value) ? $value : '';
    }

    private function positiveInt(Request $request, string $field): int
    {
        $value = filter_var($request->input($field), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return $value === false ? 0 : (int) $value;
    }

    private function userId(Request $request): int
    {
        $user = $request->user();

        return $user instanceof User ? (int) $user->id : 0;
    }
}
