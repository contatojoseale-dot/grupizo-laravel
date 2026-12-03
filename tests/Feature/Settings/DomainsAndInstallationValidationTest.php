<?php

declare(strict_types=1);

namespace Tests\Feature\Settings;

use App\Domain\Accounts\AccountService;
use App\Domain\Clients\ClientService;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Validações das telas de domínios: cliente de outra empresa, ação inválida e identificador ausente.
 */
final class DomainsAndInstallationValidationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'grupizo.domains.campaign_cname_target' => 'cname.grupizo.test',
            'grupizo.domains.campaign_default_host' => 'links.grupizo.test',
        ]);
    }

    public function testSavingADomainForAClientOfAnotherCompanyIsRefused(): void
    {
        $owner = $this->owner('dono.dominio.a@example.test');
        $otherOwner = $this->owner('dono.dominio.b@example.test');
        $otherClientId = app(ClientService::class)->create($otherOwner->id, 'Cliente Outra Empresa');

        $this->actingAs($owner)
            ->post(route('settings.domains.update'), [
                'action' => 'save_domain',
                'client_id' => $otherClientId,
                'hostname' => 'comunidade.marca.com.br',
            ])
            ->assertOk()
            ->assertViewHas('errorsList', ['Cliente não encontrado nesta empresa.']);

        self::assertSame(0, DB::table('client_custom_domains')->count());
    }

    public function testUnknownDomainActionIsRefused(): void
    {
        $owner = $this->owner('dono.dominio.acao@example.test');

        $this->actingAs($owner)
            ->post(route('settings.domains.update'), ['action' => 'apagar_tudo'])
            ->assertOk()
            ->assertViewHas('errorsList', [__('settings.domains.invalid_action')]);

        self::assertSame(0, DB::table('client_custom_domains')->count());
    }

    public function testRemovingADomainWithoutAnIdentifierIsRefused(): void
    {
        $owner = $this->owner('dono.dominio.remover@example.test');

        $this->actingAs($owner)
            ->post(route('settings.domains.update'), ['action' => 'remove_domain'])
            ->assertOk()
            ->assertViewHas('errorsList', [__('settings.domains.invalid_domain')]);

        self::assertSame(0, DB::table('client_custom_domains')->count());
    }

    private function owner(string $email): User
    {
        $user = User::factory()->create(['email' => $email]);
        app(AccountService::class)->ensureForUser($user);

        return $user;
    }
}
