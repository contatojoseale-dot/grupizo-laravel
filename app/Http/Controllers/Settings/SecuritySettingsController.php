<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Domain\Accounts\AccountContext;
use App\Domain\Accounts\AccountService;
use App\Domain\Auth\AuthenticatedSessionService;
use App\Domain\Auth\TwoFactorService;
use App\Domain\Auth\UserAccountTokens;
use App\Domain\Auth\UserSessionService;
use App\Domain\Security\AuditLogger;
use App\Domain\Security\PasswordBreachCheck;
use App\Domain\Security\PasswordPolicy;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\LocaleFormat;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use LogicException;
use Throwable;

final class SecuritySettingsController extends Controller
{
    public function show(
        Request $request,
        UserSessionService $sessions,
        TwoFactorService $twoFactor,
    ): View {
        /** @var User $user */
        $user = $request->user();
        $userId = (int) $user->id;

        $activeSessions = [];
        foreach ($sessions->activeForUser($userId, $request) as $session) {
            try {
                $formatted = LocaleFormat::dateTimeWithPreposition(
                    new DateTimeImmutable($session['last_seen_at'], new DateTimeZone('UTC')),
                    null,
                    'America/Sao_Paulo',
                );
            } catch (Throwable) {
                $formatted = __('settings.security.now');
            }
            $session['formatted_last_seen'] = $formatted;
            $activeSessions[] = $session;
        }

        $twoFactorEnabled = $twoFactor->isEnabled($user);
        $setupState = $request->session()->get('totp_setup');
        $setupSecret = !$twoFactorEnabled
            && is_array($setupState)
            && (int) ($setupState['expires'] ?? 0) >= time()
            && is_string($setupState['secret'] ?? null)
                ? $setupState['secret']
                : null;

        /** @var list<string>|null $recoveryCodes */
        $recoveryCodes = null;
        $pulledCodes = $request->session()->pull('totp_recovery_codes');
        if (is_array($pulledCodes)) {
            $recoveryCodes = array_values(array_map('strval', $pulledCodes));
        }

        return view('settings.security', [
            'sessions' => $activeSessions,
            'twoFactorEnabled' => $twoFactorEnabled,
            'twoFactorSetupSecret' => $setupSecret,
            'twoFactorQrSvg' => $setupSecret !== null
                ? TwoFactorService::qrSvg(TwoFactorService::provisioningUri($setupSecret, $user->email))
                : null,
            'twoFactorFormattedSecret' => $setupSecret !== null
                ? TwoFactorService::formatSecret($setupSecret)
                : null,
            'recoveryCodes' => $recoveryCodes,
            'recoveryRemaining' => $twoFactorEnabled ? $twoFactor->remainingRecoveryCodes($userId) : 0,
            'settingsSuccess' => $request->session()->get('settings_success'),
            'settingsError' => $request->session()->get('settings_error'),
        ]);
    }

    public function update(
        Request $request,
        AccountService $accounts,
        UserSessionService $sessions,
        AuthenticatedSessionService $authSession,
        TwoFactorService $twoFactor,
        UserAccountTokens $userTokens,
        PasswordPolicy $passwords,
        PasswordBreachCheck $breachCheck,
        AuditLogger $audit,
    ): RedirectResponse {
        /** @var User $user */
        $user = $request->user();
        $userId = (int) $user->id;
        $context = $request->attributes->get('account_context');
        $organizationId = $context instanceof AccountContext
            ? $context->organizationId
            : $accounts->ensureForUser($user)->organizationId;

        $action = (string) $request->input('action', 'change_password');

        try {
            if ($action === 'disconnect_session') {
                $sessionId = filter_var($request->input('session_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if (!is_int($sessionId)) {
                    throw new LogicException(__('settings.security.invalid_session'));
                }
                $result = $sessions->revokeById($userId, $sessionId, $request);
                if (!$result['revoked']) {
                    throw new LogicException(__('settings.security.session_not_found'));
                }
                $audit->record('account_session_revoked', $userId, [
                    'organization_id' => $organizationId,
                    'session_id' => $sessionId,
                ], $request);

                if ($result['current']) {
                    $authSession->logout($request);
                    $request->session()->flash('success', __('settings.security.current_disconnected'));

                    return redirect()->to(route('login'), 303);
                }

                $request->session()->flash('settings_success', __('settings.security.disconnected'));

                return redirect()->to(route('settings.security'), 303);
            }

            if ($action === 'disconnect_others') {
                $revoked = $sessions->revokeOthers($userId, $request);
                $audit->record('account_other_sessions_revoked', $userId, [
                    'organization_id' => $organizationId,
                    'count' => $revoked,
                ], $request);
                $request->session()->flash('settings_success', trans_choice('settings.security.others_disconnected', $revoked));

                return redirect()->to(route('settings.security'), 303);
            }

            if (in_array($action, ['totp_start', 'totp_cancel', 'totp_confirm', 'totp_regenerate', 'totp_disable'], true)) {
                $enabled = $twoFactor->isEnabled($user);
                if ($action === 'totp_start' && !$enabled) {
                    $request->session()->put('totp_setup', [
                        'secret' => TwoFactorService::generateSecret(),
                        'expires' => time() + 900,
                    ]);
                } elseif ($action === 'totp_cancel') {
                    $request->session()->forget('totp_setup');
                } else {
                    $currentPassword = (string) $request->input('current_password', '');
                    if (!$passwords->verify($currentPassword, (string) $user->password_hash)) {
                        throw new LogicException(__('settings.security.wrong_current_password'));
                    }

                    $code = (string) $request->input('code', '');
                    if ($action === 'totp_confirm' && !$enabled) {
                        $setup = $request->session()->get('totp_setup');
                        if (!is_array($setup) || (int) ($setup['expires'] ?? 0) < time() || !is_string($setup['secret'] ?? null)) {
                            $request->session()->forget('totp_setup');
                            throw new LogicException(__('settings.security.two_factor_setup_expired'));
                        }
                        $step = TwoFactorService::matchStep($setup['secret'], $code, null);
                        if ($step === null) {
                            throw new LogicException(__('settings.security.two_factor_invalid_code'));
                        }
                        $codes = $twoFactor->enable($userId, $setup['secret'], $step);
                        $request->session()->put('totp_recovery_codes', $codes);
                        $request->session()->forget('totp_setup');

                        $freshUser = $user->fresh();
                        $newVersion = $freshUser !== null ? (int) $freshUser->session_version : ((int) $user->session_version + 1);
                        $authSession->syncSessionVersion($request, $newVersion);
                        $sessions->revokeOthers($userId, $request);
                        $audit->record('account_two_factor_enabled', $userId, ['organization_id' => $organizationId], $request);
                        $request->session()->flash('settings_success', __('settings.security.two_factor_enabled_notice'));
                    } elseif ($action === 'totp_regenerate' && $enabled) {
                        if (!$twoFactor->verifyForUser($userId, $code) && !$twoFactor->consumeRecoveryCode($userId, $code)) {
                            throw new LogicException(__('settings.security.two_factor_invalid_code'));
                        }
                        $codes = $twoFactor->regenerateRecoveryCodes($userId);
                        $request->session()->put('totp_recovery_codes', $codes);
                        $audit->record('account_two_factor_codes_renewed', $userId, ['organization_id' => $organizationId], $request);
                        $request->session()->flash('settings_success', __('settings.security.two_factor_codes_renewed'));
                    } elseif ($action === 'totp_disable' && $enabled) {
                        if (!$twoFactor->verifyForUser($userId, $code) && !$twoFactor->consumeRecoveryCode($userId, $code)) {
                            throw new LogicException(__('settings.security.two_factor_invalid_code'));
                        }
                        $twoFactor->disable($userId);
                        $freshUser = $user->fresh();
                        $newVersion = $freshUser !== null ? (int) $freshUser->session_version : ((int) $user->session_version + 1);
                        $authSession->syncSessionVersion($request, $newVersion);
                        $sessions->revokeOthers($userId, $request);
                        $audit->record('account_two_factor_disabled', $userId, ['organization_id' => $organizationId], $request);
                        $request->session()->flash('settings_success', __('settings.security.two_factor_disabled_notice'));
                    }
                }

                return redirect()->to(route('settings.security') . '#two-factor', 303);
            }

            if ($action !== 'change_password') {
                throw new LogicException(__('settings.security.invalid_action'));
            }

            $currentPassword = (string) $request->input('current_password', '');
            $newPassword = (string) $request->input('new_password', '');
            $confirmation = (string) $request->input('password_confirmation', '');

            if (!$passwords->verify($currentPassword, (string) $user->password_hash)) {
                throw new LogicException(__('settings.security.wrong_current_password'));
            }
            if (($passwordError = $passwords->error($newPassword, $user->email)) !== null) {
                throw new LogicException($passwordError);
            }
            if (!hash_equals($newPassword, $confirmation)) {
                throw new LogicException(__('settings.security.password_mismatch'));
            }
            $exposureCount = $breachCheck->exposureCount($newPassword);
            if ($exposureCount === null && $breachCheck->failClosed()) {
                throw new LogicException(__('settings.security.breach_check_failed'));
            }
            if (($exposureCount ?? 0) > 0) {
                throw new LogicException(__('settings.security.breached_password'));
            }

            $newVersion = $userTokens->changePassword($userId, $newPassword);
            $authSession->syncSessionVersion($request, $newVersion);
            $sessions->revokeOthers($userId, $request);
            $audit->record('account_password_changed', $userId, ['organization_id' => $organizationId], $request);
            $request->session()->flash('settings_success', __('settings.security.password_changed'));
        } catch (LogicException $exception) {
            $request->session()->flash('settings_error', $exception->getMessage());
        } catch (Throwable $exception) {
            Log::error('Account security update failed.', ['error' => $exception->getMessage()]);
            $request->session()->flash('settings_error', __('settings.security.action_failed'));
        }

        return redirect()->to(route('settings.security'), 303);
    }
}
