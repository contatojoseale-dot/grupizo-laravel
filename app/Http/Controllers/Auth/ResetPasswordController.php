<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Domain\Auth\LoginThrottle;
use App\Domain\Auth\UserAccountTokens;
use App\Domain\Security\AuditLogger;
use App\Domain\Security\PasswordBreachCheck;
use App\Domain\Security\PasswordPolicy;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

final class ResetPasswordController extends Controller
{
    public function show(Request $request): View|RedirectResponse
    {
        $selector = (string) $request->query('selector', '');
        $token = (string) $request->query('token', '');
        $incomingValid = preg_match('/^[a-f0-9]{18}$/', $selector) === 1
            && preg_match('/^[a-f0-9]{64}$/', $token) === 1;

        if ($incomingValid) {
            // Scrub the bearer token from the URL before rendering the page so it never leaks via Referer.
            $request->session()->put('reset_context', [
                'selector' => $selector,
                'token' => $token,
                'expires' => time() + 600,
            ]);

            return redirect()->to(route('password.reset'), 303);
        }

        $context = $this->resolveContext($request);

        return view('auth.reset-password', [
            'validFormat' => $context !== null,
            'errorsList' => [],
        ]);
    }

    public function store(
        Request $request,
        PasswordPolicy $passwords,
        PasswordBreachCheck $breachCheck,
        UserAccountTokens $userTokens,
        LoginThrottle $throttle,
        AuditLogger $audit,
    ): View|RedirectResponse {
        $context = $this->resolveContext($request);
        $password = (string) $request->input('password', '');
        $confirmation = (string) $request->input('password_confirmation', '');
        $errors = [];

        try {
            if ($context === null) {
                $errors[] = __('auth.reset.invalid_link');
            } elseif (($passwordError = $passwords->error($password, '')) !== null) {
                $errors[] = $passwordError;
            } elseif (!hash_equals($password, $confirmation)) {
                $errors[] = __('auth.password.errors.mismatch');
            } elseif (($breachCount = $breachCheck->exposureCount($password)) === null && $breachCheck->failClosed()) {
                $errors[] = __('auth.password.errors.check_unavailable');
            } elseif (($breachCount ?? 0) > 0) {
                $errors[] = __('auth.password.errors.known_breach');
            } else {
                $userId = $userTokens->resetPassword($context['selector'], $context['token'], $password);
                if ($userId === null) {
                    $errors[] = __('auth.reset.invalid_link');
                } else {
                    $audit->record('password_reset_completed', $userId, [], $request);
                    $resetUser = User::query()->find($userId);
                    if ($resetUser instanceof User) {
                        $throttle->reset('login', $passwords->normalizeEmail($resetUser->email), $request);
                    }
                    $request->session()->forget('reset_context');
                    $request->session()->flash('success', __('auth.reset.success'));

                    return redirect()->to(route('login'), 303);
                }
            }
        } catch (Throwable $exception) {
            Log::error('Reset password flow failed.', ['error' => $exception->getMessage()]);
            $errors[] = __('auth.reset.failed');
        }

        return view('auth.reset-password', [
            'validFormat' => $context !== null,
            'errorsList' => $errors,
        ]);
    }

    /**
     * @return array{selector: string, token: string}|null
     */
    private function resolveContext(Request $request): ?array
    {
        $context = $request->session()->get('reset_context');
        if (!is_array($context) || (int) ($context['expires'] ?? 0) < time()) {
            return null;
        }

        $selector = is_string($context['selector'] ?? null) ? $context['selector'] : '';
        $token = is_string($context['token'] ?? null) ? $context['token'] : '';
        if (preg_match('/^[a-f0-9]{18}$/', $selector) !== 1 || preg_match('/^[a-f0-9]{64}$/', $token) !== 1) {
            return null;
        }

        return ['selector' => $selector, 'token' => $token];
    }
}
