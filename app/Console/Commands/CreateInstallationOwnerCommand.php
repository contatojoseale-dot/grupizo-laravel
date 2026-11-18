<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Accounts\InstallationAdministration;
use Illuminate\Console\Command;
use Throwable;

final class CreateInstallationOwnerCommand extends Command
{
    protected $signature = 'grupizo:create-owner';

    protected $description = 'Bootstrap the initial installation owner from INSTALLATION_OWNER_* environment configuration.';

    public function handle(InstallationAdministration $administration): int
    {
        $email = (string) config('grupizo.installation_owner.email', '');
        $password = (string) config('grupizo.installation_owner.password', '');
        $name = (string) config('grupizo.installation_owner.name', '');

        try {
            $id = $administration->createFirstOwner($email, $password, $name);
            $this->line('Installation owner created: ' . $id);

            return self::SUCCESS;
        } catch (Throwable) {
            $this->error('Bootstrap not completed. Check identity, password policy, migration and initialization state.');

            return self::FAILURE;
        }
    }
}
