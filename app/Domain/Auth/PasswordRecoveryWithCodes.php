<?php

declare(strict_types=1);

namespace App\Domain\Auth;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class PasswordRecoveryWithCodes
{
    public function __construct(
        private readonly TwoFactorService $twoFactor,
        private readonly UserAccountTokens $tokens,
    ) {
    }

    public function reset(
        string $email,
        #[\SensitiveParameter] string $authenticatorCode,
        #[\SensitiveParameter] string $recoveryCode,
        #[\SensitiveParameter] string $password,
    ): ?int {
        try {
            return DB::transaction(function () use ($email, $authenticatorCode, $recoveryCode, $password): ?int {
                $user = User::query()->where('email', $email)->lockForUpdate()->first();
                if ($user === null || !$this->twoFactor->isEnabled($user)) {
                    return null;
                }

                if (!$this->twoFactor->consumeRecoveryCode($user->id, $recoveryCode)) {
                    return null;
                }
                if (!$this->twoFactor->verifyForUser($user->id, $authenticatorCode)) {
                    // Roll back the recovery code consumption when the second credential fails.
                    throw ValidationException::withMessages(['recovery_code' => __('password-recovery.invalid_codes')]);
                }

                $this->tokens->changePassword($user->id, $password);

                return $user->id;
            });
        } catch (ValidationException) {
            return null;
        }
    }
}
