<?php

declare(strict_types=1);

namespace App\Domain\Accounts;

use App\Domain\Auth\UserAccountTokens;
use App\Domain\Security\PasswordPolicy;
use App\Domain\Security\PersonalData;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use LogicException;
use RuntimeException;
use Throwable;

final class AccountService
{
    public function __construct(
        private readonly PasswordPolicy $passwords,
        private readonly UserAccountTokens $userTokens,
        private readonly PersonalData $personalData,
    ) {
    }

    public function ensureForUser(User $user): AccountContext
    {
        $userId = (int) $user->id;
        $existing = $this->membershipForUser($userId);
        if ($existing !== null) {
            $this->attachPendingAudit($userId, $existing['organization_id']);

            return $this->buildContext($user, $existing);
        }

        try {
            DB::transaction(static function () use ($user, $userId): void {
                $now = gmdate('Y-m-d H:i:s');
                $org = DB::table('organizations')->where('owner_user_id', $userId)->first();

                if ($org === null) {
                    $displayName = trim((string) ($user->company_name ?? ''));
                    if ($displayName === '') {
                        $displayName = trim((string) ($user->first_name ?? '') . ' ' . (string) ($user->last_name ?? ''));
                    }
                    if ($displayName === '') {
                        $displayName = (string) $user->email;
                    }

                    $organizationId = (int) DB::table('organizations')->insertGetId([
                        'owner_user_id' => $userId,
                        'name' => $displayName,
                        'legal_name' => ($user->company_name ?? null) ?: null,
                        'document_hash' => $user->document_hash ?? null,
                        'document_encrypted' => $user->document_encrypted ?? null,
                        'admin_email' => (string) $user->email,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                } else {
                    $organizationId = (int) $org->id;
                }

                $memberName = trim((string) ($user->first_name ?? '') . ' ' . (string) ($user->last_name ?? ''));
                if ($memberName === '') {
                    $memberName = trim((string) ($user->company_name ?? '')) !== ''
                        ? trim((string) $user->company_name)
                        : (string) $user->email;
                }

                DB::table('organization_members')->insert([
                    'organization_id' => $organizationId,
                    'user_id' => $userId,
                    'invited_name' => $memberName,
                    'email' => (string) $user->email,
                    'role' => 'owner',
                    'all_clients' => true,
                    'status' => 'active',
                    'accepted_at' => $now,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            });
        } catch (Throwable $exception) {
            // Concurrent initial requests may create the owner membership simultaneously.
            $existing = $this->membershipForUser($userId);
            if ($existing !== null) {
                return $this->buildContext($user, $existing);
            }

            throw $exception;
        }

        $created = $this->membershipForUser($userId);
        if ($created === null) {
            throw new RuntimeException((string) __('accounts.errors.company_prepare_failed'));
        }

        $this->attachPendingAudit($userId, $created['organization_id']);

        return $this->buildContext($user, $created);
    }

    /**
     * @return array{
     *     id: int,
     *     organization_id: int,
     *     owner_user_id: int,
     *     organization_name: string,
     *     role: string,
     *     all_clients: bool,
     *     status: string,
     *     invited_name: string,
     *     email: string
     * }|null
     */
    public function membershipForUser(int $userId): ?array
    {
        $row = DB::table('organization_members')
            ->join('organizations', 'organizations.id', '=', 'organization_members.organization_id')
            ->where('organization_members.user_id', $userId)
            ->orderByRaw("CASE WHEN organization_members.status = 'active' THEN 0 ELSE 1 END")
            ->orderByRaw("CASE WHEN organization_members.role = 'owner' THEN 0 ELSE 1 END")
            ->orderBy('organization_members.id')
            ->first([
                'organization_members.id',
                'organization_members.organization_id',
                'organization_members.role',
                'organization_members.all_clients',
                'organization_members.status',
                'organization_members.invited_name',
                'organization_members.email',
                'organizations.owner_user_id',
                'organizations.name as organization_name',
            ]);

        if ($row === null) {
            return null;
        }

        return [
            'id' => (int) $row->id,
            'organization_id' => (int) $row->organization_id,
            'owner_user_id' => (int) $row->owner_user_id,
            'organization_name' => (string) $row->organization_name,
            'role' => (string) $row->role,
            'all_clients' => (bool) $row->all_clients,
            'status' => (string) $row->status,
            'invited_name' => (string) $row->invited_name,
            'email' => (string) $row->email,
        ];
    }

    /**
     * @return list<array{
     *     id: int,
     *     organization_id: int,
     *     user_id: ?int,
     *     invited_name: string,
     *     email: string,
     *     role: string,
     *     all_clients: bool,
     *     status: string,
     *     accepted_at: ?string,
     *     client_count: int
     * }>
     */
    public function members(int $organizationId): array
    {
        $rows = DB::table('organization_members')
            ->leftJoin('users', 'users.id', '=', 'organization_members.user_id')
            ->where('organization_members.organization_id', $organizationId)
            ->orderByRaw("CASE WHEN organization_members.role = 'owner' THEN 0 ELSE 1 END")
            ->orderBy('organization_members.created_at')
            ->select([
                'organization_members.id',
                'organization_members.organization_id',
                'organization_members.user_id',
                'organization_members.invited_name',
                'organization_members.email',
                'organization_members.role',
                'organization_members.all_clients',
                'organization_members.status',
                'organization_members.accepted_at',
            ])
            ->selectSub(
                DB::table('member_client_access')
                    ->selectRaw('COUNT(*)')
                    ->whereColumn('member_client_access.organization_member_id', 'organization_members.id'),
                'client_count'
            )
            ->get();

        $members = [];
        foreach ($rows as $row) {
            $members[] = [
                'id' => (int) $row->id,
                'organization_id' => (int) $row->organization_id,
                'user_id' => $row->user_id !== null ? (int) $row->user_id : null,
                'invited_name' => (string) $row->invited_name,
                'email' => (string) $row->email,
                'role' => (string) $row->role,
                'all_clients' => (bool) $row->all_clients,
                'status' => (string) $row->status,
                'accepted_at' => $row->accepted_at !== null ? (string) $row->accepted_at : null,
                'client_count' => (int) $row->client_count,
            ];
        }

        return $members;
    }

    /**
     * @return list<int>
     */
    public function memberClientIds(int $memberId, int $organizationId): array
    {
        return array_values(array_map(
            'intval',
            DB::table('member_client_access')
                ->join('organization_members', 'organization_members.id', '=', 'member_client_access.organization_member_id')
                ->where('organization_members.id', $memberId)
                ->where('organization_members.organization_id', $organizationId)
                ->pluck('member_client_access.client_id')
                ->all()
        ));
    }

    /**
     * Loads all member client IDs for an organization in a single query (zero N+1).
     *
     * @return array<int, list<int>>
     */
    public function memberClientIdsByOrganization(int $organizationId): array
    {
        $rows = DB::table('member_client_access')
            ->join('organization_members', 'organization_members.id', '=', 'member_client_access.organization_member_id')
            ->where('organization_members.organization_id', $organizationId)
            ->get(['member_client_access.organization_member_id', 'member_client_access.client_id']);

        $grouped = [];
        foreach ($rows as $row) {
            $memberId = (int) $row->organization_member_id;
            $grouped[$memberId] ??= [];
            $grouped[$memberId][] = (int) $row->client_id;
        }

        return $grouped;
    }

    /**
     * @param list<int> $clientIds
     * @return array{selector: string, token: string, member_id: int}
     */
    public function inviteMember(
        int $organizationId,
        int $invitedBy,
        string $name,
        string $email,
        bool $allClients,
        array $clientIds,
    ): array {
        $normalizedEmail = $this->passwords->normalizeEmail($email);
        $trimmedName = trim($name);
        $nameLength = $this->passwords->stringLength($trimmedName);
        if (!$this->passwords->isValidEmail($normalizedEmail) || $nameLength < 2 || $nameLength > 200) {
            throw new LogicException('invalid_invitation_identity');
        }

        $isOwner = DB::table('organizations')
            ->where('id', $organizationId)
            ->where('owner_user_id', $invitedBy)
            ->exists();
        if (!$isOwner) {
            throw new LogicException('invitation_scope_denied');
        }

        $existingUser = $this->userTokens->findByEmail($normalizedEmail);
        if ($existingUser !== null && $this->membershipForUser((int) $existingUser->id) !== null) {
            throw new LogicException((string) __('accounts.errors.email_in_company'));
        }

        if (!$allClients && $clientIds === []) {
            throw new LogicException(__('settings.team.select_client'));
        }

        $selector = bin2hex(random_bytes(9));
        $token = bin2hex(random_bytes(32));

        return DB::transaction(function () use (
            $organizationId,
            $invitedBy,
            $trimmedName,
            $normalizedEmail,
            $allClients,
            $clientIds,
            $existingUser,
            $selector,
            $token,
        ): array {
            $this->assertClientIds($organizationId, $allClients ? [] : $clientIds);

            $now = gmdate('Y-m-d H:i:s');
            $memberId = (int) DB::table('organization_members')->insertGetId([
                'organization_id' => $organizationId,
                'user_id' => $existingUser !== null ? (int) $existingUser->id : null,
                'invited_name' => $trimmedName,
                'email' => $normalizedEmail,
                'role' => 'member',
                'all_clients' => $allClients,
                'status' => 'pending',
                'invite_selector' => $selector,
                'invite_token_hash' => hash('sha256', $token),
                'invite_expires_at' => gmdate('Y-m-d H:i:sP', time() + 86400),
                'invited_by' => $invitedBy,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $this->replaceMemberClients($memberId, $clientIds, $allClients);

            return [
                'selector' => $selector,
                'token' => $token,
                'member_id' => $memberId,
            ];
        });
    }

    /**
     * @param list<int> $clientIds
     */
    public function updateMember(
        int $memberId,
        int $organizationId,
        string $name,
        bool $allClients,
        array $clientIds,
    ): void {
        $trimmedName = trim($name);
        $nameLength = $this->passwords->stringLength($trimmedName);
        if ($nameLength < 2 || $nameLength > 200) {
            throw new LogicException(__('settings.team.invalid_name'));
        }
        if (!$allClients && $clientIds === []) {
            throw new LogicException(__('settings.team.select_client'));
        }

        DB::transaction(function () use ($memberId, $organizationId, $trimmedName, $allClients, $clientIds): void {
            $member = $this->findManagedMember($memberId, $organizationId);
            $this->lockMemberAccount($member['user_id']);
            $this->assertClientIds($organizationId, $allClients ? [] : $clientIds);

            $now = gmdate('Y-m-d H:i:s');
            DB::table('organization_members')
                ->where('id', $memberId)
                ->where('organization_id', $organizationId)
                ->update([
                    'invited_name' => $trimmedName,
                    'all_clients' => $allClients,
                    'updated_at' => $now,
                ]);

            if ($member['user_id'] !== null) {
                $parts = preg_split('/\s+/u', $trimmedName, 2) ?: [];
                DB::table('users')
                    ->where('id', $member['user_id'])
                    ->update([
                        'first_name' => $parts[0] ?? $trimmedName,
                        'last_name' => $parts[1] ?? '',
                        'updated_at' => $now,
                    ]);
            }

            $this->replaceMemberClients($memberId, $clientIds, $allClients);
        });
    }

    public function passwordResetGuestId(int $memberId, int $organizationId): int
    {
        $guestId = DB::table('organization_members')->where('id', $memberId)
            ->where('organization_id', $organizationId)->where('role', 'member')->where('status', 'active')
            ->whereNotNull('accepted_at')->value('user_id');

        if ($guestId === null) {
            throw new LogicException(__('password-recovery.guest_unavailable'));
        }

        return (int) $guestId;
    }

    public function setMemberStatus(int $memberId, int $organizationId, string $status): void
    {
        if (!in_array($status, ['active', 'disabled'], true)) {
            throw new LogicException((string) __('accounts.errors.member_status_invalid'));
        }

        DB::transaction(function () use ($memberId, $organizationId, $status): void {
            $member = $this->findManagedMember($memberId, $organizationId);
            $this->lockMemberAccount($member['user_id']);

            if ($status === 'active' && ($member['status'] === 'pending' || $member['user_id'] === null || $member['accepted_at'] === null)) {
                throw new LogicException((string) __('accounts.errors.invite_not_accepted'));
            }

            DB::table('organization_members')
                ->where('id', $memberId)
                ->where('organization_id', $organizationId)
                ->update([
                    'status' => $status,
                    'updated_at' => gmdate('Y-m-d H:i:s'),
                ]);

            if ($status === 'disabled') {
                DB::table('password_resets')->where('organization_member_id', $memberId)->whereNull('used_at')
                    ->update(['used_at' => gmdate('Y-m-d H:i:s')]);
                if ($member['user_id'] !== null) {
                    $this->incrementSessionVersion($member['user_id']);
                }
            }
        });
    }

    public function removeMember(int $memberId, int $organizationId): void
    {
        DB::transaction(function () use ($memberId, $organizationId): void {
            $member = $this->findManagedMember($memberId, $organizationId);
            $this->lockMemberAccount($member['user_id']);


            DB::table('organization_members')
                ->where('id', $memberId)
                ->where('organization_id', $organizationId)
                ->where('role', 'member')
                ->delete();

            if ($member['user_id'] !== null) {
                $this->incrementSessionVersion($member['user_id']);
            }
        });
    }

    /**
     * @return array{selector: string, token: string}
     */
    public function renewInvite(int $memberId, int $organizationId): array
    {
        $member = $this->findManagedMember($memberId, $organizationId);
        $canRenew = $member['status'] === 'pending'
            || ($member['status'] === 'disabled' && $member['user_id'] === null && $member['accepted_at'] === null);

        if (!$canRenew) {
            throw new LogicException((string) __('settings.team.invite_not_renewable'));
        }

        $selector = bin2hex(random_bytes(9));
        $token = bin2hex(random_bytes(32));

        $updated = DB::table('organization_members')
            ->where('id', $memberId)
            ->where('organization_id', $organizationId)
            ->where(static function ($query): void {
                $query->where('status', 'pending')
                    ->orWhere(static function ($nested): void {
                        $nested->where('status', 'disabled')
                            ->whereNull('user_id')
                            ->whereNull('accepted_at');
                    });
            })
            ->update([
                'status' => 'pending',
                'invite_selector' => $selector,
                'invite_token_hash' => hash('sha256', $token),
                'invite_expires_at' => gmdate('Y-m-d H:i:sP', time() + 86400),
                'updated_at' => gmdate('Y-m-d H:i:s'),
            ]);

        if ($updated !== 1) {
            throw new LogicException((string) __('settings.team.invite_no_longer_pending'));
        }

        return [
            'selector' => $selector,
            'token' => $token,
        ];
    }

    public function revokeInvite(int $memberId, int $organizationId): void
    {
        $this->findManagedMember($memberId, $organizationId);

        $updated = DB::table('organization_members')
            ->where('id', $memberId)
            ->where('organization_id', $organizationId)
            ->where('role', 'member')
            ->where('status', 'pending')
            ->update([
                'status' => 'disabled',
                'invite_selector' => null,
                'invite_token_hash' => null,
                'invite_expires_at' => null,
                'updated_at' => gmdate('Y-m-d H:i:s'),
            ]);

        if ($updated !== 1) {
            throw new LogicException((string) __('settings.team.invite_no_longer_pending'));
        }
    }

    /**
     * @return array{
     *     id: int,
     *     organization_id: int,
     *     organization_name: string,
     *     invited_name: string,
     *     email: string
     * }|null
     */
    public function findInvite(string $selector, string $token): ?array
    {
        if (preg_match('/^[a-f0-9]{18}$/', $selector) !== 1 || preg_match('/^[a-f0-9]{64}$/', $token) !== 1) {
            return null;
        }

        $row = DB::table('organization_members')
            ->join('organizations', 'organizations.id', '=', 'organization_members.organization_id')
            ->where('organization_members.invite_selector', $selector)
            ->where('organization_members.status', 'pending')
            ->first([
                'organization_members.id',
                'organization_members.organization_id',
                'organization_members.invited_name',
                'organization_members.email',
                'organization_members.invite_token_hash',
                'organization_members.invite_expires_at',
                'organizations.name as organization_name',
            ]);

        if (
            $row === null
            || !is_string($row->invite_token_hash)
            || !hash_equals($row->invite_token_hash, hash('sha256', $token))
            || $this->timestamp((string) $row->invite_expires_at) <= time()
        ) {
            return null;
        }

        return [
            'id' => (int) $row->id,
            'organization_id' => (int) $row->organization_id,
            'organization_name' => (string) $row->organization_name,
            'invited_name' => (string) $row->invited_name,
            'email' => (string) $row->email,
        ];
    }

    public function acceptInvite(int $memberId, string $token, string $password): int
    {
        return DB::transaction(function () use ($memberId, $token, $password): int {
            $query = DB::table('organization_members')
                ->where('id', $memberId)
                ->where('status', 'pending');

            if ($this->supportsForUpdate()) {
                $query->lockForUpdate();
            }

            $invite = $query->first();
            if (
                $invite === null
                || !is_string($invite->invite_token_hash)
                || !hash_equals($invite->invite_token_hash, hash('sha256', $token))
                || $this->timestamp((string) $invite->invite_expires_at) <= time()
            ) {
                throw new LogicException((string) __('accounts.errors.invite_expired'));
            }

            $email = (string) $invite->email;
            $existing = $this->userTokens->findByEmail($email);
            if ($existing !== null) {
                $existingMembership = $this->membershipForUser((int) $existing->id);
                if ($existingMembership !== null && $existingMembership['id'] !== (int) $invite->id) {
                    throw new LogicException((string) __('accounts.errors.email_in_company'));
                }
                if (!$this->passwords->verify($password, (string) $existing->password_hash)) {
                    throw new LogicException((string) __('accounts.errors.password_mismatch'));
                }
                $userId = (int) $existing->id;
            } else {
                if ($this->passwords->error($password, $email) !== null) {
                    throw new LogicException('invalid_invitation_password');
                }
                $invitedName = trim((string) $invite->invited_name);
                $parts = preg_split('/\s+/u', $invitedName, 2) ?: [];
                $createdUser = $this->userTokens->createInvitedUser(
                    $email,
                    $password,
                    $parts[0] ?? $invitedName,
                    $parts[1] ?? ''
                );
                $userId = (int) $createdUser->id;
            }

            $now = gmdate('Y-m-d H:i:s');
            DB::table('organization_members')
                ->where('id', $memberId)
                ->update([
                    'user_id' => $userId,
                    'status' => 'active',
                    'accepted_at' => $now,
                    'invite_selector' => null,
                    'invite_token_hash' => null,
                    'invite_expires_at' => null,
                    'updated_at' => $now,
                ]);

            return $userId;
        });
    }

    /**
     * @return array{
     *     id: int,
     *     email: string,
     *     password_hash: string,
     *     first_name: string,
     *     last_name: string,
     *     company_name: ?string,
     *     phone: ?string,
     *     timezone: string,
     *     language: string,
     *     profile_image_path: ?string,
     *     totp_enabled_at: ?string,
     *     totp_secret_ciphertext: ?string,
     *     session_version: int
     * }
     */
    public function profile(int $userId): array
    {
        $row = DB::table('users')
            ->leftJoin('user_settings', 'user_settings.user_id', '=', 'users.id')
            ->where('users.id', $userId)
            ->first([
                'users.id',
                'users.email',
                'users.password_hash',
                'users.first_name',
                'users.last_name',
                'users.company_name',
                'users.totp_enabled_at',
                'users.totp_secret_ciphertext',
                'users.session_version',
                'user_settings.phone',
                'user_settings.timezone',
                'user_settings.language',
                'user_settings.profile_image_path',
            ]);

        if ($row === null) {
            throw new RuntimeException((string) __('accounts.errors.user_not_found'));
        }

        return [
            'id' => (int) $row->id,
            'email' => (string) $row->email,
            'password_hash' => (string) $row->password_hash,
            'first_name' => (string) ($row->first_name ?? ''),
            'last_name' => (string) ($row->last_name ?? ''),
            'company_name' => $row->company_name !== null ? (string) $row->company_name : null,
            'phone' => $row->phone !== null ? (string) $row->phone : null,
            'timezone' => is_string($row->timezone) && $row->timezone !== '' ? $row->timezone : 'America/Sao_Paulo',
            'language' => is_string($row->language) && $row->language !== '' ? $row->language : 'pt-BR',
            'profile_image_path' => $row->profile_image_path !== null ? (string) $row->profile_image_path : null,
            'totp_enabled_at' => $row->totp_enabled_at !== null ? (string) $row->totp_enabled_at : null,
            'totp_secret_ciphertext' => $row->totp_secret_ciphertext !== null ? (string) $row->totp_secret_ciphertext : null,
            'session_version' => (int) $row->session_version,
        ];
    }

    /**
     * Updates the personal account profile and returns true if the login email changed.
     */
    public function updateProfile(
        int $userId,
        string $firstName,
        string $lastName,
        string $email,
        ?string $phone,
        string $timezone,
        ?string $imagePath,
    ): bool {
        return DB::transaction(function () use ($userId, $firstName, $lastName, $email, $phone, $timezone, $imagePath): bool {
            $normalizedEmail = $this->passwords->normalizeEmail($email);
            $currentRaw = DB::table('users')->where('id', $userId)->value('email');
            $currentEmail = $this->passwords->normalizeEmail($currentRaw ?? '');
            $emailChanged = $currentEmail !== '' && $currentEmail !== $normalizedEmail;
            $now = gmdate('Y-m-d H:i:s');

            $userPayload = [
                'first_name' => $firstName,
                'last_name' => $lastName,
                'email' => $normalizedEmail,
                'updated_at' => $now,
            ];
            if ($emailChanged) {
                $userPayload['session_version'] = DB::raw('session_version + 1');
            }

            DB::table('users')->where('id', $userId)->update($userPayload);
            $this->upsertUserSettings($userId, $phone, $timezone, $imagePath);

            DB::table('organization_members')
                ->where('user_id', $userId)
                ->update([
                    'invited_name' => trim($firstName . ' ' . $lastName),
                    'email' => $normalizedEmail,
                    'updated_at' => $now,
                ]);

            return $emailChanged;
        });
    }

    /**
     * @return array{
     *     id: int,
     *     owner_user_id: int,
     *     name: string,
     *     legal_name: ?string,
     *     document_hash: ?string,
     *     document_encrypted: ?string,
     *     admin_email: ?string,
     *     phone: ?string,
     *     logo_path: ?string
     * }
     */
    public function company(int $organizationId): array
    {
        $row = DB::table('organizations')->where('id', $organizationId)->first();
        if ($row === null) {
            throw new RuntimeException((string) __('accounts.errors.company_not_found'));
        }

        return [
            'id' => (int) $row->id,
            'owner_user_id' => (int) $row->owner_user_id,
            'name' => (string) $row->name,
            'legal_name' => $row->legal_name !== null ? (string) $row->legal_name : null,
            'document_hash' => $row->document_hash !== null ? (string) $row->document_hash : null,
            'document_encrypted' => $row->document_encrypted !== null ? (string) $row->document_encrypted : null,
            'admin_email' => $row->admin_email !== null ? (string) $row->admin_email : null,
            'phone' => $row->phone !== null ? (string) $row->phone : null,
            'logo_path' => $row->logo_path !== null ? (string) $row->logo_path : null,
        ];
    }

    public function updateCompany(
        int $organizationId,
        string $name,
        ?string $legalName,
        ?string $document,
        string $adminEmail,
        ?string $phone,
        ?string $logoPath,
    ): void {
        $payload = [
            'name' => $name,
            'legal_name' => $legalName,
            'admin_email' => $adminEmail,
            'phone' => $phone,
            'document_hash' => $document !== null
                ? $this->personalData->documentHash(strlen($document) === 14 ? 'pj' : 'pf', $document)
                : null,
            'document_encrypted' => $document !== null
                ? $this->personalData->encrypt($document)
                : null,
            'updated_at' => gmdate('Y-m-d H:i:s'),
        ];

        if ($logoPath !== null) {
            $payload['logo_path'] = $logoPath;
        }

        DB::table('organizations')->where('id', $organizationId)->update($payload);
    }

    private function upsertUserSettings(int $userId, ?string $phone, string $timezone, ?string $imagePath): void
    {
        $now = gmdate('Y-m-d H:i:s');
        $exists = DB::table('user_settings')->where('user_id', $userId)->exists();
        if ($exists) {
            $payload = [
                'phone' => $phone,
                'timezone' => $timezone,
                'updated_at' => $now,
            ];
            if ($imagePath !== null) {
                $payload['profile_image_path'] = $imagePath;
            }
            DB::table('user_settings')->where('user_id', $userId)->update($payload);

            return;
        }

        DB::table('user_settings')->insert([
            'user_id' => $userId,
            'phone' => $phone,
            'timezone' => $timezone,
            'profile_image_path' => $imagePath,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /**
     * @param array{
     *     id: int,
     *     organization_id: int,
     *     owner_user_id: int,
     *     organization_name: string,
     *     role: string,
     *     all_clients: bool,
     *     status: string,
     *     invited_name: string,
     *     email: string
     * } $membership
     */
    private function buildContext(User $user, array $membership): AccountContext
    {
        return new AccountContext(
            user: $user,
            organizationId: $membership['organization_id'],
            memberId: $membership['id'],
            ownerUserId: $membership['owner_user_id'],
            role: $membership['role'],
            allClients: $membership['all_clients'],
            organizationName: $membership['organization_name'],
            status: $membership['status'],
        );
    }

    private function attachPendingAudit(int $userId, int $organizationId): void
    {
        try {
            DB::table('security_audit_log')
                ->where('user_id', $userId)
                ->whereNull('organization_id')
                ->update(['organization_id' => $organizationId]);
        } catch (Throwable) {
            // Audit synchronization never blocks core authentication.
        }
    }

    /**
     * @return array{
     *     id: int,
     *     user_id: ?int,
     *     status: string,
     *     accepted_at: ?string,
     *     email: string,
     *     invited_name: string
     * }
     */
    private function findManagedMember(int $memberId, int $organizationId): array
    {
        $row = DB::table('organization_members')
            ->where('id', $memberId)
            ->where('organization_id', $organizationId)
            ->where('role', 'member')
            ->first(['id', 'user_id', 'status', 'accepted_at', 'email', 'invited_name']);

        if ($row === null) {
            throw new LogicException((string) __('accounts.errors.member_not_found'));
        }

        return [
            'id' => (int) $row->id,
            'user_id' => $row->user_id !== null ? (int) $row->user_id : null,
            'status' => (string) $row->status,
            'accepted_at' => $row->accepted_at !== null ? (string) $row->accepted_at : null,
            'email' => (string) $row->email,
            'invited_name' => (string) $row->invited_name,
        ];
    }

    /**
     * @param list<int> $clientIds
     */
    private function assertClientIds(int $organizationId, array $clientIds): void
    {
        $unique = array_values(array_unique(array_filter($clientIds, static fn (int $id): bool => $id > 0)));
        if ($unique === []) {
            return;
        }

        $matched = DB::table('clients')
            ->join('organizations', 'organizations.owner_user_id', '=', 'clients.user_id')
            ->where('organizations.id', $organizationId)
            ->whereIn('clients.id', $unique)
            ->count();

        if ($matched !== count($unique)) {
            throw new LogicException((string) __('accounts.errors.client_not_in_company'));
        }
    }

    /**
     * @param list<int> $clientIds
     */
    private function replaceMemberClients(int $memberId, array $clientIds, bool $allClients): void
    {
        DB::table('member_client_access')
            ->where('organization_member_id', $memberId)
            ->delete();

        if ($allClients) {
            return;
        }

        $now = gmdate('Y-m-d H:i:s');
        $rows = [];
        foreach (array_values(array_unique(array_filter($clientIds, static fn (int $id): bool => $id > 0))) as $clientId) {
            $rows[] = [
                'organization_member_id' => $memberId,
                'client_id' => $clientId,
                'created_at' => $now,
            ];
        }

        if ($rows !== []) {
            DB::table('member_client_access')->insert($rows);
        }
    }

    private function lockMemberAccount(?int $userId): void
    {
        // Password resets acquire the user lock before the membership lock.
        if ($userId !== null) {
            User::query()->lockForUpdate()->find($userId);
        }
    }

    private function incrementSessionVersion(int $userId): void
    {
        DB::table('users')
            ->where('id', $userId)
            ->update([
                'session_version' => DB::raw('session_version + 1'),
                'updated_at' => gmdate('Y-m-d H:i:s'),
            ]);
    }

    private function supportsForUpdate(): bool
    {
        return DB::connection()->getDriverName() !== 'sqlite';
    }

    private function timestamp(string $value): int
    {
        $trimmed = trim($value);
        $hasZone = preg_match('/(?:Z|[+-]\d{2}(?::?\d{2})?)$/', $trimmed) === 1;

        return (int) strtotime($trimmed . ($hasZone ? '' : ' UTC'));
    }
}
