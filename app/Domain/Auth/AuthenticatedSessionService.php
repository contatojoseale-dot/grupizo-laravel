<?php

declare(strict_types=1);

namespace App\Domain\Auth;

use App\Domain\Security\RequestFingerprint;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Throwable;

final class AuthenticatedSessionService
{
    public const SESSION_META_KEY = 'grupizo_auth';

    public function __construct(
        private readonly UserSessionService $sessions,
        private readonly RequestFingerprint $fingerprint,
    ) {
    }

    public function login(Request $request, User $user): void
    {
        Auth::login($user);
        $request->session()->regenerate();
        $request->session()->put(UserSessionService::SESSION_TOKEN_KEY, bin2hex(random_bytes(32)));
        $request->session()->put(self::SESSION_META_KEY, [
            'session_version' => (int) $user->session_version,
            'fingerprint' => $this->fingerprint->userAgentHash($request),
            'authenticated_at' => time(),
        ]);
        $this->sessions->registerCurrent((int) $user->id, $request);
    }

    public function syncSessionVersion(Request $request, int $sessionVersion): void
    {
        $meta = $request->session()->get(self::SESSION_META_KEY);
        if (!is_array($meta)) {
            $meta = [
                'fingerprint' => $this->fingerprint->userAgentHash($request),
                'authenticated_at' => time(),
            ];
        }
        $meta['session_version'] = $sessionVersion;
        $request->session()->put(self::SESSION_META_KEY, $meta);
    }

    public function logout(Request $request): void
    {
        $userId = Auth::id();
        if (is_int($userId) || (is_string($userId) && ctype_digit($userId))) {
            try {
                $this->sessions->revokeCurrent((int) $userId, $request);
            } catch (Throwable) {
                // Best-effort revocation; session state below is destroyed unconditionally.
            }
        }

        Auth::logout();
        if ($request->hasSession()) {
            $request->session()->forget([
                self::SESSION_META_KEY,
                UserSessionService::SESSION_TOKEN_KEY,
                'grupizo_active_client_id',
                'pending_2fa',
                'totp_setup',
                'totp_recovery_codes',
                'team_invite_link',
                'team_password_reset_link',
            ]);
            $request->session()->regenerateToken();
            $request->session()->regenerate(true);
        }
    }
}
