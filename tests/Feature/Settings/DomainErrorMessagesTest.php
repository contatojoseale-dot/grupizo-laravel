<?php

declare(strict_types=1);

namespace Tests\Feature\Settings;

use App\Domain\Accounts\AccountService;
use App\Domain\Clients\ClientService;
use App\Domain\Domains\CustomDomainService;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Mensagens de erro de domínio de campanha (antes fixas em português) seguem o idioma do dono.
 */
final class DomainErrorMessagesTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('reservedHostnameMessageByLocale')]
    public function testReservedHostnameMessageFollowsTheOwnersLanguage(string $locale, string $expected): void
    {
        config([
            'app.url' => 'https://painel.grupizo.test',
            'grupizo.domains.campaign_cname_target' => 'cname.grupizo.test',
            'grupizo.domains.campaign_default_host' => 'links.grupizo.test',
        ]);
        $owner = User::factory()->create(['email' => 'dono.dominio@example.test', 'locale' => $locale]);
        app(AccountService::class)->ensureForUser($owner);
        $clientId = app(ClientService::class)->create($owner->id, 'Cliente Sintetico');

        $this->actingAs($owner)
            ->post(route('settings.domains.update'), [
                'action' => 'save_domain',
                'client_id' => $clientId,
                'hostname' => 'cname.grupizo.test',
            ])
            ->assertOk()
            ->assertViewHas('errorsList', [$expected]);
    }

    #[DataProvider('invalidHostnameMessageByLocale')]
    public function testInvalidHostnameMessageFollowsTheOwnersLanguage(string $locale, string $expected): void
    {
        app()->setLocale($locale);

        try {
            CustomDomainService::normalizeHostname('https://comunidade.marca.com.br/caminho');
            self::fail('Expected a hostname with scheme and path to be rejected.');
        } catch (LogicException $exception) {
            self::assertSame($expected, $exception->getMessage());
        }
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function invalidHostnameMessageByLocale(): array
    {
        return [
            'pt-BR' => ['pt_BR', 'Informe um domínio ou subdomínio válido, sem https:// ou caminhos.'],
            'en-US' => ['en_US', 'Enter a valid domain or subdomain, without https:// or paths.'],
            'es-ES' => ['es_ES', 'Ingresa un dominio o subdominio válido, sin https:// ni rutas.'],
        ];
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function reservedHostnameMessageByLocale(): array
    {
        return [
            'pt-BR' => ['pt_BR', 'Este endereço é reservado pela Grupizo.'],
            'en-US' => ['en_US', 'This address is reserved by Grupizo.'],
            'es-ES' => ['es_ES', 'Esta dirección está reservada por Grupizo.'],
        ];
    }
}
