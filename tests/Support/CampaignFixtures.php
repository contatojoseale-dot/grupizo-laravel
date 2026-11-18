<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Monta um cliente com números do WhatsApp e uma campanha de Comunidades, como os testes "smoke" do original.
 */
trait CampaignFixtures
{
    protected const PRIMARY_CONNECTION = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    protected const SECONDARY_CONNECTION = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
    protected const COMMUNITY_JID = '120363000000000001@g.us';
    protected const SECOND_COMMUNITY_JID = '120363000000000002@g.us';

    /**
     * @return array{owner: User, organization: int, client: int, primary: int, secondary: int, foreignClient: int, foreignAccount: int}
     */
    protected function campaignWorkspace(string $emailPrefix = 'campanhas'): array
    {
        $owner = User::factory()->create(['email' => $emailPrefix . '-dono@example.test']);
        $organization = (int) DB::table('organizations')->insertGetId(['owner_user_id' => $owner->id, 'name' => 'Empresa', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('organization_members')->insert([
            'organization_id' => $organization, 'user_id' => $owner->id, 'invited_name' => 'Dono', 'email' => $owner->email,
            'role' => 'owner', 'all_clients' => true, 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $client = (int) DB::table('clients')->insertGetId(['user_id' => $owner->id, 'name' => 'Cliente Campanhas', 'created_at' => now(), 'updated_at' => now()]);
        $primary = $this->insertAccount($client, self::PRIMARY_CONNECTION, 'Principal', '5511911110001');
        $secondary = $this->insertAccount($client, self::SECONDARY_CONNECTION, 'Secundário', '5511911110002');

        $stranger = User::factory()->create(['email' => $emailPrefix . '-alheio@example.test']);
        $foreignClient = (int) DB::table('clients')->insertGetId(['user_id' => $stranger->id, 'name' => 'Cliente Alheio', 'created_at' => now(), 'updated_at' => now()]);
        $foreignAccount = $this->insertAccount($foreignClient, str_repeat('f', 32), 'Alheio', '5511911119999');

        return [
            'owner' => $owner, 'organization' => $organization, 'client' => $client, 'primary' => $primary,
            'secondary' => $secondary, 'foreignClient' => $foreignClient, 'foreignAccount' => $foreignAccount,
        ];
    }

    protected function insertAccount(int $clientId, string $connectionId, string $name, string $phone, string $status = 'connected'): int
    {
        return (int) DB::table('whatsapp_accounts')->insertGetId([
            'client_id' => $clientId, 'connection_id' => $connectionId, 'display_name' => $name, 'phone_number' => $phone,
            'connection_status' => $status, 'connected_at' => $status === 'connected' ? now() : null, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /**
     * Campanha de Comunidades ativa com o número principal e uma Comunidade ativa.
     *
     * @param array{client: int, primary: int} $workspace
     * @return array{campaign: int, instance: int}
     */
    protected function activeCommunityCampaign(array $workspace, string $name = 'Lançamento'): array
    {
        $campaign = (int) DB::table('campaigns')->insertGetId([
            'client_id' => $workspace['client'], 'whatsapp_account_id' => $workspace['primary'], 'name' => $name,
            'message_text' => 'Mensagem', 'status' => 'active', 'audience_type' => 'groups', 'structure_type' => 'community',
            'group_name' => 'VIP', 'group_capacity' => 1000, 'community_name' => 'Comunidade VIP',
        ]);
        DB::table('campaign_whatsapp_accounts')->insert([
            'campaign_id' => $campaign, 'whatsapp_account_id' => $workspace['primary'], 'execution_weight' => 100,
            'is_primary' => true, 'provisioning_status' => 'active',
        ]);
        $instance = (int) DB::table('campaign_community_instances')->insertGetId([
            'campaign_id' => $campaign, 'community_jid' => self::COMMUNITY_JID, 'community_sequence' => 1,
            'community_name' => 'Comunidade VIP 1', 'invite_url' => 'https://chat.whatsapp.com/ConviteComunidade01', 'status' => 'active',
            'member_count' => 10,
        ]);

        return ['campaign' => $campaign, 'instance' => $instance];
    }
}
