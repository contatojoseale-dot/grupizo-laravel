<?php

declare(strict_types=1);

namespace App\Domain\Auth;

use App\Domain\Email\EmailTemplateQueue;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use LogicException;

final class PasswordRecoveryEmail
{
    public function __construct(
        private readonly UserAccountTokens $tokens,
        private readonly EmailTemplateQueue $queue,
    ) {
    }

    public function enqueue(User $user): void
    {
        DB::transaction(function () use ($user): void {
            $reset = $this->tokens->createPasswordReset((int) $user->id);
            // Never construct a credential link from the unauthenticated request's host.
            $link = rtrim((string) config('app.url'), '/') . route('password.reset', [
                'selector' => $reset['selector'], 'token' => $reset['token'],
            ], absolute: false);
            $company = trim((string) $user->company_name);
            $name = trim((string) $user->first_name);
            if ($this->queue->enqueue('account.password_recovery', (string) $user->email, [
                'nome' => $name !== '' ? $name : $company,
                'empresa' => $company,
                'expiration_hours' => 1,
                'recovery_url' => $link,
            ]) === false) {
                // A token without a durable message must not invalidate the previous recovery link.
                throw new LogicException('password_recovery_template_unavailable');
            }
        });
    }
}
