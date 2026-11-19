<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Email\EmailTemplateCatalog;
use App\Domain\I18n\LocaleResolver;
use Illuminate\Console\Command;

final class ProvisionEmailTemplatesCommand extends Command
{
    protected $signature = 'grupizo:provision-email-templates {--locale= : pt-BR, en-US or es-ES}';

    protected $description = 'Insert only missing default self-hosted email templates; does not send email.';

    public function handle(EmailTemplateCatalog $catalog): int
    {
        $requested = $this->option('locale');
        if ($requested !== null && !LocaleResolver::enabled($requested)) {
            $this->error(__('email_templates.catalog.invalid_locale'));

            return self::FAILURE;
        }
        $locale = LocaleResolver::normalize($requested ?? config('app.locale'));
        $inserted = $catalog->provision($locale);
        $this->info(__('email_templates.catalog.provisioned', ['count' => $inserted, 'locale' => $locale]));

        return self::SUCCESS;
    }
}
