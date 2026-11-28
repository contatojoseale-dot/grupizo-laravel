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
 * Validações das telas de domínios e instalação: cliente de outra empresa, ação inválida e porta SMTP.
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

    public function testInvalidSmtpPortIsReportedToTheInstallationAdministrator(): void
    {
        $admin = $this->owner('admin.instalacao@example.test');
        DB::table('installation_administrators')->insert([
            'user_id' => $admin->id,
            'created_at' => gmdate('Y-m-d H:i:s'),
        ]);

        $this->actingAs($admin)
            ->post(route('settings.installation.update'), [
                'request_key' => '0123456789abcdef0123456789abcdef',
                'smtp_host' => 'smtp.exemplo.test',
                'smtp_port' => 'abc',
            ])
            ->assertOk()
            ->assertViewHas('settingsError', 'Informe uma porta SMTP válida.');

        self::assertFalse(DB::table('email_settings')->where('smtp_host', 'smtp.exemplo.test')->exists());
    }

    private function owner(string $email): User
    {
        $user = User::factory()->create(['email' => $email]);
        app(AccountService::class)->ensureForUser($user);

        return $user;
    }
}
