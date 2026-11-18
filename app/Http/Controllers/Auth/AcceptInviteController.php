<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Domain\Accounts\AccountService;
use App\Domain\Auth\RateLimiter;
use App\Domain\Auth\UserAccountTokens;
use App\Domain\Security\AuditLogger;
use App\Domain\Security\PasswordBreachCheck;
use App\Domain\Security\PasswordPolicy;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use LogicException;
use Throwable;

final class AcceptInviteController extends Controller
{
    public function show(
        Request $request,
        AccountService $accounts,
        UserAccountTokens $userTokens,
    ): Response {
        $selector = (string) $request->query('selector', '');
        $token = (string) $request->query('token', '');
        $invite = $accounts->findInvite($selector, $token);
        $existingUser = $invite !== null && $userTokens->findByEmail($invite['email']) !== null;

        return response()
            ->view('auth.accept-invite', [
                'invite' => $invite,
                'existingUser' => $existingUser,
                'selector' => $selector,
                'token' => $token,
                'errorsList' => [],
            ])
            ->header('Referrer-Policy', 'no-referrer');
    }

    public function store(
        Request $request,
        AccountService $accounts,
        UserAccountTokens $userTokens,
        RateLimiter $limiter,
        PasswordPolicy $passwords,
        PasswordBreachCheck $breachCheck,
        AuditLogger $audit,
    ): Response|RedirectResponse {
        $selector = (string) $request->input('selector', $request->query('selector', ''));
        $token = (string) $request->input('token', $request->query('token', ''));
        $invite = $accounts->findInvite($selector, $token);
        $existingUser = $invite !== null && $userTokens->findByEmail($invite['email']) !== null;
        $errors = [];

        if ((string) $request->input('invite_preview', '') !== '1' && $invite !== null) {
            $rateKey = $limiter->key('accept_invite', $selector, $request);

            try {
                if (!$limiter->isAllowed('accept_invite', $rateKey)) {
                    throw new LogicException(__('common.errors.too_many_attempts'));
                }

                $password = (string) $request->input('password', '');
                if (!$existingUser) {
                    if (($passwordError = $passwords->error($password, $invite['email'])) !== null) {
                        throw new LogicException($passwordError);
                    }
                    if (!hash_equals($password, (string) $request->input('password_confirmation', ''))) {
                        throw new LogicException(__('auth.password.errors.mismatch'));
                    }
                    $exposureCount = $breachCheck->exposureCount($password);
                    if ($exposureCount === null && $breachCheck->failClosed()) {
                        throw new LogicException(__('settings.security.breach_check_failed'));
                    }
                    if (($exposureCount ?? 0) > 0) {
                        throw new LogicException(__('auth.invite.exposed'));
                    }
                }

                $acceptedUserId = $accounts->acceptInvite($invite['id'], $token, $password);
                $limiter->clear('accept_invite', $rateKey);
                $audit->record('team_invite_accepted', $acceptedUserId, [
                    'organization_id' => $invite['organization_id'],
                    'member_id' => $invite['id'],
                ], $request);
                $request->session()->flash('success', __('auth.invite.success'));

                return redirect()
                    ->to(route('login'), 303)
                    ->header('Referrer-Policy', 'no-referrer');
            } catch (LogicException $exception) {
                $limiter->registerFailure('accept_invite', $rateKey, 5, 900, 900);
                $errors[] = match ($exception->getMessage()) {
                    'Este convite expirou ou já foi utilizado.' => __('auth.invite.invalid_invite'),
                    'Este e-mail já participa de uma empresa no Grupizo.' => __('auth.invite.existing_membership'),
                    'A senha informada não confere.' => __('auth.invite.incorrect_password'),
                    default => $exception->getMessage(),
                };
            } catch (Throwable $exception) {
                Log::error('Invitation acceptance failed.', ['error' => $exception->getMessage()]);
                $errors[] = __('auth.invite.failed');
            }
        }

        return response()
            ->view('auth.accept-invite', [
                'invite' => $invite,
                'existingUser' => $existingUser,
                'selector' => $selector,
                'token' => $token,
                'errorsList' => $errors,
            ])
            ->header('Referrer-Policy', 'no-referrer');
    }
}
