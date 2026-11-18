<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Domain\Auth\AuthenticatedSessionService;
use App\Domain\Auth\LoginThrottle;
use App\Domain\Auth\TwoFactorService;
use App\Domain\Security\AuditLogger;
use App\Domain\Security\RequestFingerprint;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

final class TwoFactorLoginController extends Controller
{
    public function show(Request $request, TwoFactorService $twoFactor, RequestFingerprint $fingerprint): View|RedirectResponse
    {
        $resolved = $this->resolvePendingUser($request, $twoFactor, $fingerprint);
        if ($resolved === null) {
            $request->session()->forget('pending_2fa');
            $request->session()->flash('error', __('auth.two_factor.expired'));

            return redirect()->to(route('login'), 303);
        }

        return view('auth.login-two-factor', [
            'email' => $resolved['email'],
            'errorsList' => [],
        ]);
    }

    public function store(
        Request $request,
        TwoFactorService $twoFactor,
        LoginThrottle $throttle,
        AuthenticatedSessionService $authSession,
        RequestFingerprint $fingerprint,
        AuditLogger $audit,
    ): View|RedirectResponse {
        $resolved = $this->resolvePendingUser($request, $twoFactor, $fingerprint);
        if ($resolved === null) {
            $request->session()->forget('pending_2fa');
            $request->session()->flash('error', __('auth.two_factor.expired'));

            return redirect()->to(route('login'), 303);
        }

        $user = $resolved['user'];
        $email = $resolved['email'];
        $errors = [];

        try {
            $code = trim((string) $request->input('code', ''));
            if (($wait = $throttle->blockedFor('login_2fa', $email, $request)) > 0) {
                $errors[] = $throttle->waitMessage($wait);
            } else {
                $usedRecovery = false;
                $valid = $twoFactor->verifyForUser((int) $user->id, $code);
                if (!$valid && preg_match('/^\d{6}$/', preg_replace('/\s+/', '', $code) ?? '') !== 1) {
                    $usedRecovery = $twoFactor->consumeRecoveryCode((int) $user->id, $code);
                    $valid = $usedRecovery;
                }

                if (!$valid) {
                    /** @var array<string, mixed> $pending */
                    $pending = (array) $request->session()->get('pending_2fa', []);
                    $attempts = (int) ($pending['attempts'] ?? 0) + 1;
                    $pending['attempts'] = $attempts;
                    $request->session()->put('pending_2fa', $pending);

                    $throttle->failure('login_2fa', $email, $request);
                    $audit->record('login_two_factor_failed', (int) $user->id, [], $request);

                    if ($attempts >= 5) {
                        $request->session()->forget('pending_2fa');
                        $request->session()->flash('error', __('auth.two_factor.expired'));

                        return redirect()->to(route('login'), 303);
                    }

                    $errors[] = __('auth.two_factor.invalid');
                } else {
                    $request->session()->forget('pending_2fa');
                    $throttle->success('login_2fa', $email, false, $request);
                    $throttle->success('login', $email, true, $request);

                    if ((string) $request->input('remember', '') === '1') {
                        $twoFactor->trustBrowser($user, $request);
                    }

                    $authSession->login($request, $user);
                    $audit->record('login_succeeded', (int) $user->id, [
                        'two_factor' => $usedRecovery ? 'recovery_code' : 'authenticator',
                    ], $request);

                    if ($usedRecovery) {
                        $remaining = $twoFactor->remainingRecoveryCodes((int) $user->id);
                        $request->session()->flash('success', trans_choice('auth.two_factor.recovery_used', $remaining));
                    } else {
                        $request->session()->flash('success', __('auth.login.success'));
                    }

                    $mcpReturn = $request->session()->pull('mcp_oauth_return');
                    if (is_string($mcpReturn) && str_starts_with($mcpReturn, '/oauth/authorize?') && strlen($mcpReturn) <= 4096) {
                        return redirect()->to($mcpReturn, 303);
                    }

                    return redirect()->to(route('dashboard'), 303);
                }
            }
        } catch (Throwable $exception) {
            Log::error('Two-factor login flow failed.', ['error' => $exception->getMessage()]);
            $errors[] = __('auth.login.failed');
        }

        return view('auth.login-two-factor', [
            'email' => $email,
            'errorsList' => $errors,
        ]);
    }

    /**
     * @return array{user: User, email: string}|null
     */
    private function resolvePendingUser(
        Request $request,
        TwoFactorService $twoFactor,
        RequestFingerprint $fingerprint,
    ): ?array {
        $pending = $request->session()->get('pending_2fa');
        if (!is_array($pending) || (int) ($pending['expires'] ?? 0) < time()) {
            return null;
        }

        $user = User::query()->find((int) ($pending['user_id'] ?? 0));
        if (
            !$user instanceof User
            || (int) $user->session_version !== (int) ($pending['version'] ?? -1)
            || !$twoFactor->isEnabled($user)
        ) {
            return null;
        }

        if (isset($pending['ua']) && !hash_equals((string) $pending['ua'], $fingerprint->userAgentHash($request))) {
            return null;
        }

        return [
            'user' => $user,
            'email' => (string) ($pending['email'] ?? $user->email),
        ];
    }
}
