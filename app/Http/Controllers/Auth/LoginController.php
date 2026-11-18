<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Domain\Auth\AuthenticatedSessionService;
use App\Domain\Auth\LoginThrottle;
use App\Domain\Auth\TwoFactorService;
use App\Domain\Auth\UserAccountTokens;
use App\Domain\Security\AuditLogger;
use App\Domain\Security\CaptchaService;
use App\Domain\Security\PasswordPolicy;
use App\Domain\Security\RequestFingerprint;
use App\Http\Controllers\Controller;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

final class LoginController extends Controller
{
    public function show(CaptchaService $captcha): View
    {
        return view('auth.login', [
            'email' => '',
            'errorsList' => [],
            'captchaHtml' => $captcha->renderAuth('login'),
        ]);
    }

    public function store(
        Request $request,
        PasswordPolicy $passwords,
        LoginThrottle $throttle,
        CaptchaService $captcha,
        UserAccountTokens $userTokens,
        TwoFactorService $twoFactor,
        AuthenticatedSessionService $authSession,
        RequestFingerprint $fingerprint,
        AuditLogger $audit,
    ): View|RedirectResponse {
        $email = $passwords->normalizeEmail($request->input('email', ''));
        $password = (string) $request->input('password', '');
        $errors = [];

        try {
            if ((string) $request->input('company_website', '') !== '') {
                $errors[] = __('common.errors.request_failed');
            } elseif (($wait = $throttle->blockedFor('login', $email, $request)) > 0) {
                $errors[] = $throttle->waitMessage($wait);
            } else {
                /** @var array<string, mixed> $input */
                $input = $request->all();
                $captchaResult = $captcha->verifyAuthDetailed($input, 'login', $fingerprint->ip($request));
                if (!$captchaResult['valid']) {
                    if ($captchaResult['status'] === 'rejected') {
                        $throttle->captchaFailure('login', $email, $request);
                    }
                    $audit->record('login_captcha_failed', null, $captcha->authAuditContext($captchaResult, 'login'), $request);
                    $errors[] = in_array($captchaResult['status'], ['unavailable', 'not_configured'], true)
                        ? __('common.errors.captcha_unavailable')
                        : __('common.errors.captcha_invalid');
                } else {
                    $user = $passwords->isValidEmail($email) ? $userTokens->findByEmail($email) : null;
                    $valid = $passwords->timingSafeVerify($user?->password_hash, $password);

                    if ($user === null || !$valid || $user->email_verified_at === null) {
                        $throttle->failure('login', $email, $request);
                        $audit->record('login_failed', $user !== null ? (int) $user->id : null, [], $request);
                        $errors[] = __('auth.login.invalid_credentials');
                    } else {
                        if ($passwords->needsRehash((string) $user->password_hash)) {
                            $newHash = $passwords->hash($password);
                            $userTokens->updatePasswordHash((int) $user->id, $newHash);
                            $user->password_hash = $newHash;
                        }

                        if ($twoFactor->isEnabled($user) && !$twoFactor->isTrustedBrowser($user, $request)) {
                            $throttle->success('login', $email, false, $request);
                            $request->session()->regenerate();
                            $request->session()->put('pending_2fa', [
                                'user_id' => (int) $user->id,
                                'email' => $email,
                                'version' => (int) $user->session_version,
                                'ua' => $fingerprint->userAgentHash($request),
                                'attempts' => 0,
                                'expires' => time() + 300,
                            ]);
                            $audit->record('login_password_verified', (int) $user->id, [], $request);

                            return redirect()->to(route('login.two-factor'), 303);
                        }

                        $throttle->success('login', $email, true, $request);
                        $authSession->login($request, $user);
                        $audit->record('login_succeeded', (int) $user->id, [], $request);
                        $request->session()->flash('success', __('auth.login.success'));

                        return redirect()->to($this->postLoginDestination($request), 303);
                    }
                }
            }
        } catch (Throwable $exception) {
            Log::error('Login flow failed.', ['error' => $exception->getMessage()]);
            $errors[] = __('auth.login.failed');
        }

        return view('auth.login', [
            'email' => $email,
            'errorsList' => $errors,
            'captchaHtml' => $captcha->renderAuth('login'),
        ]);
    }

    private function postLoginDestination(Request $request): string
    {
        $mcpReturn = $request->session()->pull('mcp_oauth_return');
        if (is_string($mcpReturn) && str_starts_with($mcpReturn, '/oauth/authorize?') && strlen($mcpReturn) <= 4096) {
            return $mcpReturn;
        }

        return route('dashboard');
    }
}
