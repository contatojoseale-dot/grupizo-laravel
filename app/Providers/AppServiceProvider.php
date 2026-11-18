<?php

declare(strict_types=1);

namespace App\Providers;

use App\Domain\Blacklist\BlacklistEnforcementQueue;
use App\Domain\Blacklist\WhatsAppBlacklistEnforcementQueue;
use App\Domain\Contacts\ContactBroadcastSender;
use App\Domain\Contacts\WhatsAppContactBroadcastSender;
use App\Domain\Domains\CloudflareCustomHostnameProvider;
use App\Domain\Domains\CustomHostnameProviderInterface;
use App\Domain\I18n\GrupizoTranslator;
use App\Domain\Installation\SmtpConnectionTesterInterface;
use App\Domain\Installation\SocketSmtpConnectionTester;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use Illuminate\Translation\Translator;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Telas que falam com o conector do WhatsApp por meio de interfaces do domínio.
     *
     * @var array<class-string, class-string>
     */
    public array $bindings = [
        ContactBroadcastSender::class => WhatsAppContactBroadcastSender::class,
        BlacklistEnforcementQueue::class => WhatsAppBlacklistEnforcementQueue::class,
    ];

    public function register(): void
    {
        $this->app->bind(CustomHostnameProviderInterface::class, CloudflareCustomHostnameProvider::class);
        $this->app->bind(SmtpConnectionTesterInterface::class, SocketSmtpConnectionTester::class);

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
