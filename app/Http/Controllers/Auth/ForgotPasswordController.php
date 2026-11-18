<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Domain\Auth\RateLimiter;
use App\Domain\Auth\UserAccountTokens;
use App\Domain\Security\AuditLogger;
use App\Domain\Security\CaptchaService;
use App\Domain\Security\PasswordPolicy;
use App\Domain\Security\RequestFingerprint;
use App\Http\Controllers\Controller;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

final class ForgotPasswordController extends Controller
{
    public function show(CaptchaService $captcha): View
    {
        return view('auth.forgot-password', [
            'email' => '',
            'errorsList' => [],
            'captchaHtml' => $captcha->renderAuth('forgot_password'),
        ]);
    }

    public function store(
        Request $request,
        PasswordPolicy $passwords,
        RateLimiter $limiter,
        CaptchaService $captcha,
        UserAccountTokens $userTokens,
        RequestFingerprint $fingerprint,
        AuditLogger $audit,
    ): View|RedirectResponse {
        $email = $passwords->normalizeEmail($request->input('email', ''));
        $rateKey = $limiter->key('forgot_password', $email, $request);
        $errors = [];

        try {
            if ((string) $request->input('company_website', '') !== '') {
                $errors[] = __('common.errors.request_failed');
            } elseif (!$limiter->isAllowed('forgot_password', $rateKey)) {
                $errors[] = __('common.errors.too_many_attempts');
            } else {
                /** @var array<string, mixed> $input */
                $input = $request->all();
                $captchaResult = $captcha->verifyAuthDetailed($input, 'forgot_password', $fingerprint->ip($request));
                if (!$captchaResult['valid']) {
                    if ($captchaResult['status'] === 'rejected') {
                        $limiter->registerFailure('forgot_password', $rateKey, 3, 3600, 3600);
                    }
                    $audit->record(
                        'password_reset_captcha_failed',
                        null,
                        $captcha->authAuditContext($captchaResult, 'forgot_password'),
                        $request
                    );
                    $errors[] = in_array($captchaResult['status'], ['unavailable', 'not_configured'], true)
                        ? __('common.errors.captcha_unavailable')
                        : __('common.errors.captcha_invalid');
                } else {
                    $user = $passwords->isValidEmail($email) ? $userTokens->findByEmail($email) : null;
                    if ($user !== null && $user->email_verified_at !== null) {
                        $reset = $userTokens->createPasswordReset((int) $user->id);
                        $link = route('password.reset', [
                            'selector' => $reset['selector'],
                            'token' => $reset['token'],
                        ]);

                        try {
                            Mail::raw(
                                __('auth.forgot.intro') . "\n\n" . $link,
                                static function (Message $message) use ($email): void {
                                    $message->to($email)->subject(__('auth.forgot.title'));
                                }
                            );
                        } catch (Throwable) {
                            // Never leak mail transport status during unauthenticated password recovery.
                        }

                        $audit->record('password_reset_requested', (int) $user->id, [], $request);
                    } else {
                        $audit->record('password_reset_requested_unknown', null, [], $request);
                    }

                    $limiter->registerFailure('forgot_password', $rateKey, 3, 3600, 3600);
                    $request->session()->flash('success', __('auth.forgot.success'));

                    return redirect()->to(route('password.request'), 303);
                }
            }
        } catch (Throwable $exception) {
            Log::error('Forgot password flow failed.', ['error' => $exception->getMessage()]);
            $errors[] = __('auth.forgot.failed');
        }

        return view('auth.forgot-password', [
            'email' => $email,
            'errorsList' => $errors,
            'captchaHtml' => $captcha->renderAuth('forgot_password'),
        ]);
    }
}
