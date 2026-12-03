<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Domain\Accounts\AccountContext;
use App\Domain\Accounts\AccountService;
use App\Domain\Auth\PasswordResetLink;
use App\Domain\Clients\ClientService;
use App\Domain\Security\AuditLogger;
use App\Domain\Security\PasswordPolicy;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use LogicException;
use Throwable;

final class TeamSettingsController extends Controller
{
    public function show(
        Request $request,
        AccountService $accounts,
        ClientService $clients,
    ): Response {
        /** @var User $user */
        $user = $request->user();
        $userId = (int) $user->id;
        $context = $this->resolveContext($request, $accounts, $user);

        $inviteLink = $request->session()->pull('team_invite_link');
        $inviteUrl = null;
        if (
            is_array($inviteLink)
            && (int) ($inviteLink['organization_id'] ?? 0) === $context->organizationId
            && (int) ($inviteLink['expires_at'] ?? 0) >= time()
            && is_string($inviteLink['url'] ?? null)
        ) {
            $inviteUrl = $inviteLink['url'];
        }

        $passwordResetUrl = $request->session()->pull('team_password_reset_link');
        $passwordResetUrl = is_array($passwordResetUrl)
            && (int) ($passwordResetUrl['organization_id'] ?? 0) === $context->organizationId
            && (int) ($passwordResetUrl['expires_at'] ?? 0) >= time()
            && is_string($passwordResetUrl['url'] ?? null)
            ? $passwordResetUrl['url']
            : null;

        $response = response()->view('settings.team', [
            'members' => $accounts->members($context->organizationId),
            'memberAccess' => $accounts->memberClientIdsByOrganization($context->organizationId),
            'clients' => $clients->allForUser($userId),
            'inviteUrl' => $inviteUrl,
            'passwordResetUrl' => $passwordResetUrl,
            'settingsSuccess' => $request->session()->get('settings_success'),
            'settingsError' => $request->session()->get('settings_error'),
        ]);

        if ($passwordResetUrl !== null) {
            $response->header('Cache-Control', 'private, no-store');
        }

        return $response;
    }

    public function update(
        Request $request,
        AccountService $accounts,
        PasswordPolicy $passwords,
        AuditLogger $audit,
        PasswordResetLink $passwordResetLink,
    ): RedirectResponse {
        /** @var User $user */
        $user = $request->user();
        $userId = (int) $user->id;
        $context = $this->resolveContext($request, $accounts, $user);
        $organizationId = $context->organizationId;

        $action = (string) $request->input('action', '');
        $memberId = filter_var($request->input('member_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        try {
            if ($action === 'invite') {
                $name = trim((string) $request->input('name', ''));
                $email = $passwords->normalizeEmail($request->input('email', ''));
                $allClients = (string) $request->input('access_scope', '') === 'all';
                $clientIds = $this->normalizeClientIds($request->input('client_ids', []));

                if ($passwords->stringLength($name) < 2 || $passwords->stringLength($name) > 200) {
                    throw new LogicException(__('settings.team.invalid_name'));
                }
                if (!$passwords->isValidEmail($email)) {
                    throw new LogicException(__('common.errors.invalid_email'));
                }
                if (!$allClients && $clientIds === []) {
                    throw new LogicException(__('settings.team.select_client'));
                }

                $invite = $accounts->inviteMember($organizationId, $userId, $name, $email, $allClients, $clientIds);
                $this->storeInviteLink($request, $organizationId, $invite['selector'], $invite['token']);
                $audit->record('team_member_invited', $userId, [
                    'organization_id' => $organizationId,
                    'member_id' => $invite['member_id'],
                ], $request);
                $request->session()->flash('settings_success', __('installation.invite_generated'));
            } elseif ($action === 'update' && is_int($memberId)) {
                $name = trim((string) $request->input('name', ''));
                $allClients = (string) $request->input('access_scope', '') === 'all';
                $clientIds = $this->normalizeClientIds($request->input('client_ids', []));

                if ($passwords->stringLength($name) < 2 || $passwords->stringLength($name) > 200) {
                    throw new LogicException(__('settings.team.invalid_name'));
                }
                if (!$allClients && $clientIds === []) {
                    throw new LogicException(__('settings.team.select_client'));
                }

                $accounts->updateMember($memberId, $organizationId, $name, $allClients, $clientIds);
                $audit->record('team_member_access_updated', $userId, [
                    'organization_id' => $organizationId,
                    'member_id' => $memberId,
                ], $request);
                $request->session()->flash('settings_success', __('settings.team.access_updated'));
            } elseif ($action === 'resend' && is_int($memberId)) {
                $invite = $accounts->renewInvite($memberId, $organizationId);
                $this->storeInviteLink($request, $organizationId, $invite['selector'], $invite['token']);
                $audit->record('team_invite_resent', $userId, [
                    'organization_id' => $organizationId,
                    'member_id' => $memberId,
                ], $request);
                $request->session()->flash('settings_success', __('installation.invite_generated'));
            } elseif ($action === 'reset_password' && is_int($memberId)) {
                $guestId = $accounts->passwordResetGuestId($memberId, $organizationId);
                $request->session()->put('team_password_reset_link', [
                    'organization_id' => $organizationId,
                    'expires_at' => time() + 300,
                    'url' => $passwordResetLink->issue($guestId, $memberId, $userId),
                ]);
                $audit->record('team_member_password_reset_requested', $userId, [
                    'organization_id' => $organizationId,
                    'member_id' => $memberId,
                ], $request);
            } elseif ($action === 'revoke_invite' && is_int($memberId)) {
                $accounts->revokeInvite($memberId, $organizationId);
                $audit->record('team_invite_revoked', $userId, [
                    'organization_id' => $organizationId,
                    'member_id' => $memberId,
                ], $request);
                $request->session()->flash('settings_success', __('installation.invite_revoked'));
            } elseif ($action === 'status' && is_int($memberId)) {
                $status = (string) $request->input('status', '');
                $accounts->setMemberStatus($memberId, $organizationId, $status);
                $audit->record(
                    $status === 'disabled' ? 'team_member_disabled' : 'team_member_enabled',
                    $userId,
                    ['organization_id' => $organizationId, 'member_id' => $memberId],
                    $request
                );
                $request->session()->flash(
                    'settings_success',
                    $status === 'disabled' ? __('settings.team.access_disabled') : __('settings.team.access_reactivated')
                );
            } elseif ($action === 'remove' && is_int($memberId)) {
                $accounts->removeMember($memberId, $organizationId);
                $audit->record('team_member_removed', $userId, [
                    'organization_id' => $organizationId,
                    'member_id' => $memberId,
                ], $request);
                $request->session()->flash('settings_success', __('settings.team.member_removed'));
            } else {
                throw new LogicException(__('settings.team.invalid_action'));
            }
        } catch (UniqueConstraintViolationException) {
            $request->session()->flash('settings_error', __('settings.team.email_invited'));
        } catch (QueryException $exception) {
            $isUnique = (string) $exception->getCode() === '23505';
            $request->session()->flash(
                'settings_error',
                $isUnique ? __('settings.team.email_invited') : __('settings.common.action_failed')
            );
        } catch (ValidationException) {
            $request->session()->flash('settings_error', __('password-recovery.guest_unavailable'));
        } catch (LogicException $exception) {
            $request->session()->flash('settings_error', $exception->getMessage());
        } catch (Throwable $exception) {
            Log::error('Team management update failed.', ['error' => $exception->getMessage()]);
            $request->session()->flash('settings_error', __('settings.common.action_failed'));
        }

        return redirect()->to(route('settings.team'), 303);
    }

    private function resolveContext(Request $request, AccountService $accounts, User $user): AccountContext
    {
        $context = $request->attributes->get('account_context');

        return $context instanceof AccountContext ? $context : $accounts->ensureForUser($user);
    }

    /**
     * @return list<int>
     */
    private function normalizeClientIds(mixed $values): array
    {
        if (!is_array($values)) {
            return [];
        }

        return array_values(array_unique(array_filter(
            array_map('intval', $values),
            static fn (int $id): bool => $id > 0
        )));
    }

    private function storeInviteLink(Request $request, int $organizationId, string $selector, #[\SensitiveParameter] string $token): void
    {
        // URL fragment avoids placing the bearer token in HTTP access logs and Referer headers.
        $url = rtrim((string) config('app.url'), '/') . route('invite.accept', ['selector' => $selector], absolute: false) . '#token=' . rawurlencode($token);
        $request->session()->put('team_invite_link', [
            'organization_id' => $organizationId,
            'expires_at' => time() + 300,
            'url' => $url,
        ]);
    }
}
