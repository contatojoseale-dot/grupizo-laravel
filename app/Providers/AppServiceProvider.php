<?php

declare(strict_types=1);

namespace App\Providers;

use App\Domain\Blacklist\BlacklistEnforcementQueue;
use App\Domain\Blacklist\PendingBlacklistEnforcementQueue;
use App\Domain\Contacts\ContactBroadcastSender;
use App\Domain\Contacts\UnavailableContactBroadcastSender;
use App\Domain\I18n\GrupizoTranslator;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use Illuminate\Translation\Translator;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Implementações provisórias até o conector do WhatsApp (etapa 5) substituir pelas reais.
     *
     * @var array<class-string, class-string>
     */
    public array $bindings = [
        ContactBroadcastSender::class => UnavailableContactBroadcastSender::class,
        BlacklistEnforcementQueue::class => PendingBlacklistEnforcementQueue::class,
    ];

    public function register(): void
    {
        $this->app->extend('translator', static function (Translator $translator, Application $app): GrupizoTranslator {
            $custom = new GrupizoTranslator($translator->getLoader(), $translator->getLocale());
            $custom->setFallback($translator->getFallback());

            return $custom;
        });
    }

    public function boot(): void
    {
    }
}
