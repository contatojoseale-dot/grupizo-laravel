<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Auth\PasswordResetLink;
use App\Domain\Auth\UserAccountTokens;
use App\Domain\Security\AuditLogger;
use Illuminate\Console\Command;

final class PasswordResetLinkCommand extends Command
{
    protected $signature = 'grupizo:password-reset-link {email? : Existing account email}';

    protected $description = 'Generate a single-use password reset link on the server without SMTP.';

    public function handle(UserAccountTokens $tokens, PasswordResetLink $links, AuditLogger $audit): int
    {
        $user = $tokens->findByEmail((string) ($this->argument('email') ?? $this->ask(__('password-recovery.email'))));
        if ($user === null) {
            $this->error(__('password-recovery.account_not_found'));

            return self::FAILURE;
        }

        $link = $links->issue($user->id);
        $audit->record('password_reset_requested', $user->id, ['source' => 'server_cli']);
        $this->line($link);

        return self::SUCCESS;
    }
}
