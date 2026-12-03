<?php

declare(strict_types=1);

namespace App\Domain\Auth;

use App\Domain\Security\PasswordPolicy;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class UserAccountTokens
{
    public function __construct(
        private readonly PasswordPolicy $passwords,
    ) {
    }

    public function findByEmail(string $email): ?User
    {
        $normalized = $this->passwords->normalizeEmail($email);
        if ($normalized === '') {
            return null;
        }

        return User::query()->where('email', $normalized)->first();
    }

    public function createInvitedUser(string $email, string $password, string $firstName, string $lastName): User
    {
        $now = gmdate('Y-m-d H:i:s');
        $id = (int) DB::table('users')->insertGetId([
            'email' => $this->passwords->normalizeEmail($email),
            'password_hash' => $this->passwords->hash($password),
            'first_name' => $firstName,
            'last_name' => $lastName,
            'email_verified_at' => $now,
            'session_version' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return User::query()->findOrFail($id);
    }

    /**
     * @return array{selector: string, token: string}
     */
    public function createEmailVerification(int $userId): array
    {
        $selector = bin2hex(random_bytes(9));
        $token = bin2hex(random_bytes(32));
        $now = gmdate('Y-m-d H:i:s');
        $expiresAt = gmdate('Y-m-d H:i:sP', time() + 86400);

        DB::transaction(static function () use ($userId, $selector, $token, $now, $expiresAt): void {
            DB::table('email_verifications')->where('user_id', $userId)->delete();
            DB::table('email_verifications')->insert([
                'user_id' => $userId,
                'selector' => $selector,
                'token_hash' => hash('sha256', $token),
                'expires_at' => $expiresAt,
                'used_at' => null,
                'created_at' => $now,
            ]);
        });

        return ['selector' => $selector, 'token' => $token];
    }

    public function confirmEmail(string $selector, string $token): ?int
    {
        if (preg_match('/^[a-f0-9]{18}$/', $selector) !== 1 || preg_match('/^[a-f0-9]{64}$/', $token) !== 1) {
            return null;
        }

        return DB::transaction(function () use ($selector, $token): ?int {
            $query = DB::table('email_verifications')->where('selector', $selector);
            if ($this->supportsForUpdate()) {
                $query->lockForUpdate();
            }

            $verification = $query->first();
            $valid = $verification !== null
                && $verification->used_at === null
                && $this->timestamp((string) $verification->expires_at) > time()
                && hash_equals((string) $verification->token_hash, hash('sha256', $token));

            if (!$valid) {
                return null;
            }

            $now = gmdate('Y-m-d H:i:s');
            $userId = (int) $verification->user_id;
            DB::table('users')->where('id', $userId)->update([
                'email_verified_at' => $now,
                'updated_at' => $now,
            ]);
            DB::table('email_verifications')->where('id', (int) $verification->id)->update([
                'used_at' => $now,
            ]);

            return $userId;
        });
    }

    /**
     * @return array{selector: string, token: string}
     */
    public function createPasswordReset(int $userId, ?int $memberId = null, ?int $ownerId = null, int $validForSeconds = 3600): array
    {
        $selector = bin2hex(random_bytes(9));
        $token = bin2hex(random_bytes(32));
        $now = gmdate('Y-m-d H:i:s');
        $expiresAt = gmdate('Y-m-d H:i:sP', time() + $validForSeconds);

        DB::transaction(function () use ($userId, $selector, $token, $now, $expiresAt, $memberId, $ownerId): void {
            User::query()->lockForUpdate()->findOrFail($userId);
            if ($memberId !== null && ($ownerId === null || !$this->isEligibleGuest($userId, $memberId, $ownerId))) {
                throw ValidationException::withMessages(['member_id' => __('password-recovery.guest_unavailable')]);
            }

            DB::table('password_resets')
                ->where('user_id', $userId)
                ->whereNull('used_at')
                ->update(['used_at' => $now]);

            DB::table('password_resets')->insert([
                'user_id' => $userId,
                'organization_member_id' => $memberId,
                'selector' => $selector,
                'token_hash' => $this->passwordResetHash($token, $memberId !== null),
                'expires_at' => $expiresAt,
                'used_at' => null,
                'created_at' => $now,
            ]);
        });

        return ['selector' => $selector, 'token' => $token];
    }

    public function resetPassword(string $selector, string $token, string $newPassword): ?int
    {
        if (preg_match('/^[a-f0-9]{18}$/', $selector) !== 1 || preg_match('/^[a-f0-9]{64}$/', $token) !== 1) {
            return null;
        }

        return DB::transaction(function () use ($selector, $token, $newPassword): ?int {
            $query = DB::table('password_resets')->where('selector', $selector);
            $userId = (int) $query->value('user_id');
            if ($userId === 0 || User::query()->lockForUpdate()->find($userId) === null) {
                return null;
            }

            $reset = $query->lockForUpdate()->first();
            $valid = $reset !== null
                && $reset->used_at === null
                && $this->timestamp((string) $reset->expires_at) > time()
                && hash_equals((string) $reset->token_hash, $this->passwordResetHash($token, $reset->organization_member_id !== null));

            if (!$valid || ($reset->organization_member_id !== null
                && !$this->isEligibleGuest($userId, (int) $reset->organization_member_id))) {
                return null;
            }

            $this->changePassword($userId, $newPassword);

            return $userId;
        });
    }

    public function updatePasswordHash(int $userId, string $passwordHash): void
    {
        DB::table('users')->where('id', $userId)->update([
            'password_hash' => $passwordHash,
            'updated_at' => gmdate('Y-m-d H:i:s'),
        ]);
    }

    public function changePassword(int $userId, string $newPassword): int
    {
        return DB::transaction(function () use ($userId, $newPassword): int {
            $user = User::query()->lockForUpdate()->findOrFail($userId);
            $now = gmdate('Y-m-d H:i:s');
            $sessionVersion = $user->session_version + 1;
            DB::table('users')->where('id', $userId)->update([
                'password_hash' => $this->passwords->hash($newPassword),
                'session_version' => $sessionVersion,
                'updated_at' => $now,
            ]);
            DB::table('password_resets')->where('user_id', $userId)->whereNull('used_at')->update(['used_at' => $now]);

            return $sessionVersion;
        });
    }

    private function isEligibleGuest(int $userId, int $memberId, ?int $ownerId = null): bool
    {
        $member = DB::table('organization_members')->where('id', $memberId)
            ->where('user_id', $userId)->where('role', 'member')->where('status', 'active')
            ->whereNotNull('accepted_at')->lockForUpdate()->first(['organization_id']);

        return $member !== null
            && ($ownerId === null || DB::table('organizations')->where('id', $member->organization_id)
                ->where('owner_user_id', $ownerId)->exists())
            && !DB::table('organizations')->where('owner_user_id', $userId)->exists()
            && !DB::table('organization_members')->where('user_id', $userId)
                ->where('organization_id', '<>', $member->organization_id)->exists();
    }

    private function passwordResetHash(#[\SensitiveParameter] string $token, bool $delegated): string
    {
        // Older app versions cannot redeem links whose organization scope they do not enforce.
        return hash('sha256', $delegated ? 'team-password-reset:' . $token : $token);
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
