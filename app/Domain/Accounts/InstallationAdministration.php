<?php

declare(strict_types=1);

namespace App\Domain\Accounts;

use App\Domain\Auth\UserAccountTokens;
use App\Domain\Security\AuditLogger;
use App\Domain\Security\PasswordPolicy;
use Illuminate\Support\Facades\DB;
use LogicException;
use Throwable;

/**
 * Explicit installation-level authority; an organization owner is not implicitly a system administrator.
 */
final class InstallationAdministration
{
    public function __construct(
        private readonly PasswordPolicy $passwords,
        private readonly UserAccountTokens $userTokens,
        private readonly AccountService $accounts,
        private readonly AuditLogger $audit,
    ) {
    }

    public function isAdministrator(int $userId): bool
    {
        try {
            return DB::table('installation_administrators')
                ->where('user_id', $userId)
                ->exists();
        } catch (Throwable) {
            return false;
        }
    }

    public function createFirstOwner(string $email, string $password, string $name, bool $requireCli = true): int
    {
        if ($requireCli && PHP_SAPI !== 'cli') {
            throw new LogicException('installation_bootstrap_cli_only');
        }

        $normalizedEmail = $this->passwords->normalizeEmail($email);
        $trimmedName = trim($name);
        $nameLength = $this->passwords->stringLength($trimmedName);
        if (!$this->passwords->isValidEmail($normalizedEmail) || $nameLength < 2 || $nameLength > 200) {
            throw new LogicException('invalid_bootstrap_identity');
        }

        if ($this->passwords->error($password, $normalizedEmail) !== null) {
            throw new LogicException('invalid_bootstrap_password');
        }

        return DB::transaction(function () use ($normalizedEmail, $password, $trimmedName): int {
            if (DB::connection()->getDriverName() === 'pgsql') {
                DB::selectOne("SELECT pg_advisory_xact_lock(hashtext('grupizo:initial-installation-owner'))");
            }

            if (DB::table('installation_administrators')->count() > 0) {
                throw new LogicException('installation_already_initialized');
            }

            if ($this->userTokens->findByEmail($normalizedEmail) !== null) {
                throw new LogicException('bootstrap_email_already_exists');
            }

            $parts = preg_split('/\s+/u', $trimmedName, 2) ?: [];
            $user = $this->userTokens->createInvitedUser(
                $normalizedEmail,
                $password,
                $parts[0] ?? $trimmedName,
                $parts[1] ?? ''
            );

            $this->accounts->ensureForUser($user);
            DB::table('installation_administrators')->insert([
                'user_id' => $user->id,
                'created_at' => gmdate('Y-m-d H:i:s'),
            ]);
            $this->audit->recordStrict('installation.initial_owner_created', $user->id, [
                'resource_type' => 'installation',
            ]);

            return (int) $user->id;
        });
    }
}
