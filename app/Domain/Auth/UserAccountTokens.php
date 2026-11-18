<?php

declare(strict_types=1);

namespace App\Domain\Auth;

use App\Domain\Security\PasswordPolicy;
use App\Models\User;
use Illuminate\Support\Facades\DB;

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
        $expiresAt = gmdate('Y-m-d H:i:s', time() + 86400);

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
    public function createPasswordReset(int $userId): array
    {
        $selector = bin2hex(random_bytes(9));
        $token = bin2hex(random_bytes(32));
        $now = gmdate('Y-m-d H:i:s');
        $expiresAt = gmdate('Y-m-d H:i:s', time() + 3600);

        DB::transaction(static function () use ($userId, $selector, $token, $now, $expiresAt): void {
            DB::table('password_resets')
                ->where('user_id', $userId)
                ->whereNull('used_at')
                ->update(['used_at' => $now]);

            DB::table('password_resets')->insert([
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

    public function resetPassword(string $selector, string $token, string $newPassword): ?int
    {
        if (preg_match('/^[a-f0-9]{18}$/', $selector) !== 1 || preg_match('/^[a-f0-9]{64}$/', $token) !== 1) {
            return null;
        }

        return DB::transaction(function () use ($selector, $token, $newPassword): ?int {
            $query = DB::table('password_resets')->where('selector', $selector);
            if ($this->supportsForUpdate()) {
                $query->lockForUpdate();
            }

            $reset = $query->first();
            $valid = $reset !== null
                && $reset->used_at === null
                && $this->timestamp((string) $reset->expires_at) > time()
                && hash_equals((string) $reset->token_hash, hash('sha256', $token));

            if (!$valid) {
                return null;
            }

            $now = gmdate('Y-m-d H:i:s');
            $userId = (int) $reset->user_id;

            DB::table('users')->where('id', $userId)->update([
                'password_hash' => $this->passwords->hash($newPassword),
                'session_version' => DB::raw('session_version + 1'),
                'updated_at' => $now,
            ]);
            DB::table('password_resets')->where('id', (int) $reset->id)->update([
                'used_at' => $now,
            ]);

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
        DB::table('users')->where('id', $userId)->update([
            'password_hash' => $this->passwords->hash($newPassword),
            'session_version' => DB::raw('session_version + 1'),
            'updated_at' => gmdate('Y-m-d H:i:s'),
        ]);

        return (int) DB::table('users')->where('id', $userId)->value('session_version');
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
