<?php

declare(strict_types=1);

namespace App\Domain\Auth;

final class PasswordResetLink
{
    public function __construct(private readonly UserAccountTokens $tokens)
    {
    }

    public function issue(int $userId, ?int $memberId = null, ?int $ownerId = null): string
    {
        $reset = $this->tokens->createPasswordReset($userId, $memberId, $ownerId, validForSeconds: 900);

        return rtrim((string) config('app.url'), '/')
            . route('password.reset', ['selector' => $reset['selector']], absolute: false)
            . '#token=' . $reset['token'];
    }
}
