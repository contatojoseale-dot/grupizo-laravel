<?php

declare(strict_types=1);

namespace Tests\Feature\Settings;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Convites de equipe (antes public/settings-team.php): mensagens de renovação e revogação no idioma do dono.
 */
final class TeamInviteMessagesTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('renewalRefusalByLocale')]
    public function testRenewingAnActiveMemberShowsTheMessageInTheOwnersLanguage(string $locale, string $expected): void
    {
        $owner = $this->owner($locale);
        $orgId = $this->organizationOf($owner);
        $member = User::factory()->create(['email' => 'ativo.equipe@example.test']);
        $memberId = (int) DB::table('organization_members')->insertGetId([
            'organization_id' => $orgId,
            'user_id' => $member->id,
            'invited_name' => 'Ativo Sintetico',
            'email' => $member->email,
            'role' => 'member',
            'all_clients' => true,
            'status' => 'active',
            'accepted_at' => gmdate('Y-m-d H:i:s'),
        ]);

        $this->actingAs($owner)
            ->from(route('settings.team'))
            ->post(route('settings.team.update'), ['action' => 'resend', 'member_id' => $memberId])
            ->assertRedirect(route('settings.team'))
            ->assertSessionHas('settings_error', $expected);
    }

    #[DataProvider('revocationRefusalByLocale')]
    public function testRevokingTheSameInviteTwiceShowsTheMessageInTheOwnersLanguage(string $locale, string $expected): void
    {
        $owner = $this->owner($locale);
        $this->actingAs($owner)
            ->post(route('settings.team.update'), [
                'action' => 'invite',
                'name' => 'Convidado Sintetico',
                'email' => 'convidado.revogar@example.test',
                'access_scope' => 'all',
            ])
            ->assertRedirect(route('settings.team'));
        $memberId = (int) DB::table('organization_members')->where('email', 'convidado.revogar@example.test')->value('id');

        $this->actingAs($owner)
            ->post(route('settings.team.update'), ['action' => 'revoke_invite', 'member_id' => $memberId])
            ->assertSessionHas('settings_success');

        $this->actingAs($owner)
            ->from(route('settings.team'))
            ->post(route('settings.team.update'), ['action' => 'revoke_invite', 'member_id' => $memberId])
            ->assertRedirect(route('settings.team'))
            ->assertSessionHas('settings_error', $expected);
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function renewalRefusalByLocale(): array
    {
        return [
            'pt-BR' => ['pt-BR', 'Somente convites pendentes podem gerar um novo link.'],
            'en-US' => ['en-US', 'Only pending invitations can generate a new link.'],
            'es-ES' => ['es-ES', 'Solo las invitaciones pendientes pueden generar un nuevo enlace.'],
        ];
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function revocationRefusalByLocale(): array
    {
        return [
            'pt-BR' => ['pt-BR', 'Este convite não está mais pendente. Atualize a lista.'],
            'en-US' => ['en-US', 'This invitation is no longer pending. Refresh the list.'],
            'es-ES' => ['es-ES', 'Esta invitación ya no está pendiente. Actualiza la lista.'],
        ];
    }

    private function owner(string $locale): User
    {
        return User::factory()->create([
            'email' => 'dono.equipe@example.test',
            'locale' => $locale,
        ]);
    }

    private function organizationOf(User $owner): int
    {
        $orgId = (int) DB::table('organizations')->insertGetId([
            'owner_user_id' => $owner->id,
            'name' => 'Empresa Sintetica',
            'admin_email' => $owner->email,
        ]);
        DB::table('organization_members')->insert([
            'organization_id' => $orgId,
            'user_id' => $owner->id,
            'invited_name' => 'Dono Sintetico',
            'email' => $owner->email,
            'role' => 'owner',
            'all_clients' => true,
            'status' => 'active',
            'accepted_at' => gmdate('Y-m-d H:i:s'),
        ]);

        return $orgId;
    }
}
