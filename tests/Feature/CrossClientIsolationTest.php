<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\CampaignFixtures;
use Tests\Support\TruncatesDatabase;
use Tests\TestCase;

/**
 * Varredura de isolamento: um usuário logado troca os IDs da URL pelos de outro cliente e não pode ver nenhum dado
 * dele em nenhuma tela ou endpoint de leitura do painel.
 */
final class CrossClientIsolationTest extends TestCase
{
    use CampaignFixtures;
    use TruncatesDatabase;

    private const MARKER = 'VITIMA-SEGREDO-7781';

    /**
     * Dono de outra empresa, com um cliente próprio (selecionado sozinho por ser o único) e sem números.
     */
    private function attacker(): User
    {
        $owner = User::factory()->create(['email' => 'atacante@example.test']);
        $organization = (int) DB::table('organizations')->insertGetId(['owner_user_id' => $owner->id, 'name' => 'Outra', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('organization_members')->insert([
            'organization_id' => $organization, 'user_id' => $owner->id, 'invited_name' => 'Dono', 'email' => $owner->email,
            'role' => 'owner', 'all_clients' => true, 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('clients')->insert(['user_id' => $owner->id, 'name' => 'Cliente Atacante', 'created_at' => now(), 'updated_at' => now()]);

        return $owner;
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function readEndpoints(): iterable
    {
        foreach ([
            '/dashboard', '/tasks', '/contacts', '/contacts/details', '/accounts', '/numbers', '/numbers/connection-status',
            '/whatsapp/profile-image', '/reports', '/reports/view', '/reports/pdf', '/groups', '/groups/invite', '/campaigns',
            '/campaign', '/campaigns/image', '/campaigns/community-image', '/campaigns/community-instance-image',
            '/campaigns/broadcast-media', '/campaigns/broadcast-audio', '/campaigns/evasion', '/campaigns/live-metrics',
            '/campaigns/link-availability', '/campaigns/community-members', '/campaigns/polls', '/campaigns/poll',
            '/campaigns/poll-export', '/campaigns/broadcasts', '/campaigns/broadcast', '/campaigns/operation-progress',
            '/campaigns/engagement', '/campaigns/engagement-export', '/campaigns/available-groups',
            '/campaigns/available-communities', '/campaigns/community-invite', '/automations', '/automation',
            '/api/automation-execution.php', '/settings/integrations', '/settings/mcp',
        ] as $path) {
            yield $path => [$path];
        }
    }

    #[DataProvider('readEndpoints')]
    public function testForeignIdsInTheUrlNeverExposeAnotherClient(string $path): void
    {
        $attacker = $this->attacker();
        $victim = $this->campaignWorkspace('vitima');
        $victimCampaign = $this->activeCommunityCampaign($victim, self::MARKER);
        DB::table('whatsapp_accounts')->where('id', $victim['primary'])->update(['display_name' => self::MARKER]);
        DB::table('clients')->where('id', $victim['client'])->update(['name' => self::MARKER]);

        $foreign = [
            'id' => $victimCampaign['campaign'], 'campaign' => $victimCampaign['campaign'],
            'campaign_id' => $victimCampaign['campaign'], 'community' => $victimCampaign['instance'],
            'community_instance_id' => $victimCampaign['instance'], 'client' => $victim['client'],
            'client_id' => $victim['client'], 'number' => $victim['primary'], 'account_id' => $victim['primary'],
            'whatsapp_account_id' => $victim['primary'], 'connection' => self::PRIMARY_CONNECTION,
            'connection_id' => self::PRIMARY_CONNECTION, 'whatsapp_connection_id' => self::PRIMARY_CONNECTION,
        ];

        $response = $this->actingAs($attacker)->get($path . '?' . http_build_query($foreign));

        $this->assertLessThan(500, $response->getStatusCode(), $path . ' respondeu ' . $response->getStatusCode());
        $this->assertStringNotContainsString(self::MARKER, (string) $response->getContent(), $path . ' expôs dado de outro cliente');
    }

    public function testSelectingAForeignClientDoesNotSwitchTheContext(): void
    {
        $attacker = $this->attacker();
        $victim = $this->campaignWorkspace('vitima');
        DB::table('clients')->where('id', $victim['client'])->update(['name' => self::MARKER]);

        $this->actingAs($attacker)
            ->post('/client-context', ['action' => 'select', 'client_id' => $victim['client']]);
        $this->actingAs($attacker)
            ->post('/client-context', ['action' => 'update', 'client_id' => $victim['client'], 'client_name' => 'Renomeado']);
        $this->actingAs($attacker)
            ->post('/client-context', ['action' => 'delete', 'client_id' => $victim['client']]);

        $this->assertSame(self::MARKER, DB::table('clients')->where('id', $victim['client'])->value('name'));
        $this->assertStringNotContainsString(
            self::MARKER,
            (string) $this->actingAs($attacker)->get('/dashboard')->getContent(),
        );
    }
}
