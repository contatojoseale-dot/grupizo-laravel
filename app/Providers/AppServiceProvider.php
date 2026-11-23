<?php

declare(strict_types=1);

namespace App\Providers;

use App\Domain\Blacklist\BlacklistEnforcementQueue;
use App\Domain\Campaigns\WelcomeConfigurationGate;
use App\Domain\Blacklist\WhatsAppBlacklistEnforcementQueue;
use App\Domain\Contacts\ContactBroadcastSender;
use App\Domain\Contacts\WhatsAppContactBroadcastSender;
use App\Domain\Domains\CloudflareCustomHostnameProvider;
use App\Domain\Domains\CustomHostnameProviderInterface;
use App\Domain\Email\EmailDeliveryTransport;
use App\Domain\Email\EmailSmtpTransport;
use App\Domain\Groups\GroupOperationGuard;
use App\Domain\I18n\GrupizoTranslator;
use App\Domain\Installation\SmtpConnectionTesterInterface;
use App\Domain\Installation\SocketSmtpConnectionTester;
use App\Domain\WhatsApp\Contracts\CommunityPermissionGuardInterface;
use App\Domain\WhatsApp\Contracts\WelcomeConfigurationGateInterface;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use Illuminate\Translation\Translator;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Implementações das interfaces de transporte e integração do domínio.
     *
     * @var array<class-string, class-string>
     */
    public array $bindings = [
        ContactBroadcastSender::class => WhatsAppContactBroadcastSender::class,
        BlacklistEnforcementQueue::class => WhatsAppBlacklistEnforcementQueue::class,
        EmailDeliveryTransport::class => EmailSmtpTransport::class,
        // O conector recusa mudar permissões de comunidade enquanto o MCP tem uma edição em andamento nela.
        CommunityPermissionGuardInterface::class => GroupOperationGuard::class,
        // Reserva a revisão das boas-vindas antes de enviar ao conector (painel e MCP disputam a mesma sessão).
        WelcomeConfigurationGateInterface::class => WelcomeConfigurationGate::class,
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
        $this->loadRoutesFrom(base_path('routes/email-assets.php'));
    }
}
