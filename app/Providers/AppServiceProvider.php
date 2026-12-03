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
use App\Domain\Groups\GroupOperationGuard;
use App\Domain\I18n\GrupizoTranslator;
use App\Domain\WhatsApp\Contracts\CommunityPermissionGuardInterface;
use App\Domain\WhatsApp\Contracts\WelcomeConfigurationGateInterface;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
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
        // O conector recusa mudar permissões de comunidade enquanto o MCP tem uma edição em andamento nela.
        CommunityPermissionGuardInterface::class => GroupOperationGuard::class,
        // Reserva a revisão das boas-vindas antes de enviar ao conector (painel e MCP disputam a mesma sessão).
        WelcomeConfigurationGateInterface::class => WelcomeConfigurationGate::class,
    ];

    public function register(): void
    {
        // Laravel merges framework mailers into the file config, and upgrades may have an old cache.
        config([
            'mail.default' => 'array',
            'mail.mailers' => ['array' => ['transport' => 'array']],
        ]);

        $this->app->bind(CustomHostnameProviderInterface::class, CloudflareCustomHostnameProvider::class);

        $this->app->extend('translator', static function (Translator $translator, Application $app): GrupizoTranslator {
            $custom = new GrupizoTranslator($translator->getLoader(), $translator->getLocale());
            $custom->setFallback($translator->getFallback());

            return $custom;
        });
    }

    public function boot(): void
    {
        $this->loadRoutesFrom(base_path('routes/email-assets.php'));

        RateLimiter::for('password-recovery', static function (Request $request): array {
            $email = $request->input('email');
            $account = is_string($email) ? strtolower(trim($email)) : '';

            return [
                Limit::perMinute(10)->by('ip:' . $request->ip()),
                Limit::perMinute(5)->by('account:' . hash('sha256', $account)),
            ];
        });
    }
}
