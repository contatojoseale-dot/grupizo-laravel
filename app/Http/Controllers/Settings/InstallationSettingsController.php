<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Domain\Installation\InstallationEmailSettingsService;
use App\Domain\Security\AuditRetentionService;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Redis;
use LogicException;
use Throwable;

final class InstallationSettingsController extends Controller
{
    private const WORKER_TYPES = ['automation', 'email', 'mcp-write', 'domains'];

    public function show(
        Request $request,
        InstallationEmailSettingsService $emailSettings,
        AuditRetentionService $auditRetention,
    ): View {
        return view('settings.installation', [
            'email' => $emailSettings->current(),
            'workerStates' => $this->workerLastSeenMap(),
            'events' => $auditRetention->recentEvents(20),
            'requestKey' => bin2hex(random_bytes(16)),
            'settingsSuccess' => $request->session()->get('settings_success'),
            'settingsError' => $request->session()->get('settings_error'),
        ]);
    }

    public function update(
        Request $request,
        InstallationEmailSettingsService $emailSettings,
        AuditRetentionService $auditRetention,
    ): View|RedirectResponse {
        /** @var User $user */
        $user = $request->user();

        try {
            /** @var array<string, mixed> $input */
            $input = $request->all();
            $emailSettings->save(
                $input,
                (string) $request->input('request_key', ''),
                (int) $user->id
            );
            $request->session()->flash('settings_success', __('installation.saved'));

            return redirect()->to(route('settings.installation'), 303);
        } catch (LogicException $exception) {
            $errorMessage = in_array($exception->getMessage(), ['installation_administrator_required', 'invalid_idempotency_key'], true)
                ? __('settings.common.invalid_request')
                : $exception->getMessage();
        } catch (Throwable) {
            $errorMessage = __('settings.common.invalid_request');
        }

        return view('settings.installation', [
            'email' => $emailSettings->current(),
            'workerStates' => $this->workerLastSeenMap(),
            'events' => $auditRetention->recentEvents(20),
            'requestKey' => bin2hex(random_bytes(16)),
            'settingsSuccess' => null,
            'settingsError' => $errorMessage,
        ]);
    }

    /**
     * @return array<string, ?string>
     */
    private function workerLastSeenMap(): array
    {
        $states = [];
        $redisEnabled = (bool) config('grupizo.redis_throttles', false);

        foreach (self::WORKER_TYPES as $type) {
            $lastSeen = null;
            if ($redisEnabled) {
                try {
                    $payload = Redis::connection()->command('get', ['worker-status:' . $type]);
                    $decoded = is_string($payload) ? json_decode($payload, true) : null;
                    if (is_array($decoded) && is_string($decoded['at'] ?? null)) {
                        $lastSeen = $decoded['at'];
                    }
                } catch (Throwable) {
                    $lastSeen = null;
                }
            }
            $states[$type] = $lastSeen;
        }

        return $states;
    }
}
