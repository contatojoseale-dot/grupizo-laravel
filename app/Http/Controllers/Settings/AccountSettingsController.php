<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Domain\Accounts\AccountContext;
use App\Domain\Accounts\AccountService;
use App\Domain\Auth\AuthenticatedSessionService;
use App\Domain\Auth\TwoFactorService;
use App\Domain\Auth\UserSessionService;
use App\Domain\Media\ManagedMedia;
use App\Domain\Security\AuditLogger;
use App\Domain\Security\IdentityDocumentValidator;
use App\Domain\Security\PasswordPolicy;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use LogicException;
use Throwable;

final class AccountSettingsController extends Controller
{
    private const ALLOWED_TIMEZONES = [
        'America/Sao_Paulo',
        'America/Manaus',
        'America/Recife',
        'America/Fortaleza',
        'America/Cuiaba',
        'UTC',
    ];

    public function show(
        Request $request,
        AccountService $accounts,
        ManagedMedia $media,
        TwoFactorService $twoFactor,
    ): View {
        /** @var User $user */
        $user = $request->user();
        $userId = (int) $user->id;
        $context = $this->resolveContext($request, $accounts, $user);
        $profile = $accounts->profile($userId);
        $resolvedImage = $media->resolveStoredPath($profile['profile_image_path'], 'profile-images');

        return view('settings.account', [
            'profile' => $profile,
            'isOwner' => $context->isOwner(),
            'twoFactorEnabled' => $twoFactor->isEnabled($profile),
            'profileImageUrl' => $resolvedImage !== null
                ? route('settings.profile-image', ['v' => (int) filemtime($resolvedImage)])
                : null,
            'settingsSuccess' => $request->session()->get('settings_success'),
            'settingsError' => $request->session()->get('settings_error'),
        ]);
    }

    public function update(
        Request $request,
        AccountService $accounts,
        PasswordPolicy $passwords,
        IdentityDocumentValidator $validator,
        TwoFactorService $twoFactor,
        ManagedMedia $media,
        AuthenticatedSessionService $authSession,
        UserSessionService $sessions,
        AuditLogger $audit,
    ): RedirectResponse {
        /** @var User $user */
        $user = $request->user();
        $userId = (int) $user->id;
        $context = $this->resolveContext($request, $accounts, $user);
        $profile = $accounts->profile($userId);

        try {
            $firstName = trim((string) $request->input('first_name', ''));
            $lastName = trim((string) $request->input('last_name', ''));
            $email = $passwords->normalizeEmail($request->input('email', ''));
            $phone = $validator->normalizePhone($request->input('phone', ''));
            $timezone = (string) $request->input('timezone', 'America/Sao_Paulo');

            $firstLength = $passwords->stringLength($firstName);
            $lastLength = $passwords->stringLength($lastName);
            if ($firstLength < 2 || $firstLength > 100 || $lastLength > 100) {
                throw new LogicException(__('settings.account.invalid_name'));
            }
            if (!$passwords->isValidEmail($email)) {
                throw new LogicException(__('common.errors.invalid_email'));
            }
            if ($phone !== '' && !$validator->isValidPhone($phone)) {
                throw new LogicException(__('settings.account.invalid_phone'));
            }
            if (!in_array($timezone, self::ALLOWED_TIMEZONES, true)) {
                throw new LogicException(__('settings.account.invalid_timezone'));
            }

            $emailChanged = $email !== $passwords->normalizeEmail($profile['email']);
            if ($emailChanged) {
                $currentPassword = (string) $request->input('current_password', '');
                if (!$passwords->verify($currentPassword, $profile['password_hash'])) {
                    throw new LogicException(__('settings.security.wrong_current_password'));
                }
                if ($twoFactor->isEnabled($profile)) {
                    $code = (string) $request->input('code', '');
                    if (!$twoFactor->verifyForUser($userId, $code) && !$twoFactor->consumeRecoveryCode($userId, $code)) {
                        throw new LogicException(__('settings.security.two_factor_invalid_code'));
                    }
                }
            }

            $imagePath = $media->stageUploadedImage($request->file('profile_image'), 'profile-images', 'foto de perfil');
            $accounts->updateProfile(
                $userId,
                $firstName,
                $lastName,
                $email,
                $phone !== '' ? $phone : null,
                $timezone,
                $imagePath
            );

            if ($emailChanged) {
                $freshUser = $user->fresh();
                $newVersion = $freshUser !== null ? (int) $freshUser->session_version : ($profile['session_version'] + 1);
                $authSession->syncSessionVersion($request, $newVersion);
                $sessions->revokeOthers($userId, $request);
            }

            $audit->record('account_profile_updated', $userId, [
                'organization_id' => $context->organizationId,
                'email_changed' => $emailChanged,
            ], $request);
            $request->session()->flash('settings_success', __('settings.account.updated'));
        } catch (UniqueConstraintViolationException) {
            $request->session()->flash('settings_error', __('settings.account.email_in_use'));
        } catch (QueryException $exception) {
            $isUnique = (string) $exception->getCode() === '23505';
            $request->session()->flash(
                'settings_error',
                $isUnique ? __('settings.account.email_in_use') : __('settings.common.save_failed')
            );
        } catch (LogicException $exception) {
            $request->session()->flash('settings_error', $exception->getMessage());
        } catch (Throwable $exception) {
            Log::error('Failed to update account settings.', ['error' => $exception->getMessage()]);
            $request->session()->flash('settings_error', __('settings.common.save_failed'));
        }

        return redirect()->to(route('settings.account'), 303);
    }

    private function resolveContext(Request $request, AccountService $accounts, User $user): AccountContext
    {
        $context = $request->attributes->get('account_context');

        return $context instanceof AccountContext ? $context : $accounts->ensureForUser($user);
    }
}
