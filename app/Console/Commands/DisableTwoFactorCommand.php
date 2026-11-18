<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Auth\LoginThrottle;
use App\Domain\Auth\TwoFactorService;
use App\Domain\Auth\UserAccountTokens;
use App\Domain\Security\AuditLogger;
use App\Domain\Security\PasswordPolicy;
use Illuminate\Console\Command;

final class DisableTwoFactorCommand extends Command
{
    protected $signature = 'grupizo:disable-two-factor {email : E-mail da conta existente}';

    protected $description = 'Disable two-factor authentication for an account via server CLI recovery.';

    public function handle(
        PasswordPolicy $passwords,
        UserAccountTokens $userTokens,
        TwoFactorService $twoFactor,
        LoginThrottle $throttle,
        AuditLogger $audit,
    ): int {
        $email = $passwords->normalizeEmail($this->argument('email'));
        $user = $passwords->isValidEmail($email) ? $userTokens->findByEmail($email) : null;

        if ($user === null) {
            $this->error('Informe o e-mail de uma conta existente.');

            return self::FAILURE;
        }

        if (!$twoFactor->isEnabled($user)) {
            $this->line('A verificação em duas etapas já está desativada para esta conta.');

            return self::SUCCESS;
        }

        $twoFactor->disable((int) $user->id);
        $throttle->reset('login', $email);
        $audit->record('account_two_factor_disabled', (int) $user->id, ['source' => 'server_cli']);
        $this->line('Verificação em duas etapas desativada. A pessoa entra só com a senha e pode ativar de novo em Configurações → Segurança.');

        return self::SUCCESS;
    }
}
