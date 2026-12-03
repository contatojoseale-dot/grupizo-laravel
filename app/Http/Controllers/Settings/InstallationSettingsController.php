<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Domain\Security\AuditRetentionService;
use App\Http\Controllers\Controller;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Redis;
use Throwable;

final class InstallationSettingsController extends Controller
{
    private const WORKER_TYPES = ['automation', 'mcp-write', 'domains'];

    public function show(
        Request $request,
        AuditRetentionService $auditRetention,
    ): View {
        return view('settings.installation', [
            'workerStates' => $this->workerLastSeenMap(),
            'events' => $auditRetention->recentEvents(20),
            'settingsSuccess' => $request->session()->get('settings_success'),
            'settingsError' => $request->session()->get('settings_error'),
        ]);
    }

    public function update(): never
    {
        abort(410);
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
