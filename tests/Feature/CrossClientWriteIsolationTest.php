<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Automations\AutomationFolderRepository;
use App\Domain\Automations\AutomationRepository;
use App\Domain\Blacklist\BlacklistRepository;
use App\Domain\Clients\ClientContext;
use App\Domain\Contacts\ContactRepository;
use App\Domain\Mcp\McpAuthorizationRepository;
use App\Models\User;
use App\Support\LegacyDb;
use Illuminate\Support\Facades\DB;
use Tests\Support\CampaignFixtures;
use Tests\Support\TruncatesDatabase;
use Tests\TestCase;

/**
 * Auditoria de isolamento nas ações de escrita: um dono de outra empresa e um membro restrito (all_clients=false) da
 * própria empresa da vítima enviam IDs de recursos do cliente da vítima. Nada da vítima pode mudar e nada pode virar 500.
 */
final class CrossClientWriteIsolationTest extends TestCase
{
    use CampaignFixtures;
    use TruncatesDatabase;

    private const MARKER = 'VITIMA-ESCRITA-4410';

    /**
     * @return array<string, mixed>
     */
    private function scenario(): array
    {
        $victim = $this->campaignWorkspace('vitima');
        $owner = $victim['owner'];
        $clientB = $victim['client'];
        $clientB2 = (int) DB::table('clients')->insertGetId(['user_id' => $owner->id, 'name' => 'Cliente liberado ao membro', 'created_at' => now(), 'updated_at' => now()]);

        $member = User::factory()->create(['email' => 'membro-restrito@example.test']);
        $memberRow = (int) DB::table('organization_members')->insertGetId([
            'organization_id' => $victim['organization'], 'user_id' => $member->id, 'invited_name' => 'Membro', 'email' => $member->email,
            'role' => 'member', 'all_clients' => false, 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('member_client_access')->insert(['organization_member_id' => $memberRow, 'client_id' => $clientB2]);

        $attacker = User::factory()->create(['email' => 'atacante-escrita@example.test']);
        $attackerOrg = (int) DB::table('organizations')->insertGetId(['owner_user_id' => $attacker->id, 'name' => 'Outra', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('organization_members')->insert([
            'organization_id' => $attackerOrg, 'user_id' => $attacker->id, 'invited_name' => 'Dono', 'email' => $attacker->email,
            'role' => 'owner', 'all_clients' => true, 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $clientA = (int) DB::table('clients')->insertGetId(['user_id' => $attacker->id, 'name' => 'Cliente Atacante', 'created_at' => now(), 'updated_at' => now()]);
        $attackerMember = (int) DB::table('organization_members')->insertGetId([
            'organization_id' => $attackerOrg, 'user_id' => null, 'invited_name' => 'Cúmplice', 'email' => 'cumplice@example.test',
            'role' => 'member', 'all_clients' => false, 'status' => 'invited', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('member_client_access')->insert(['organization_member_id' => $attackerMember, 'client_id' => $clientA]);

        $contact = (int) DB::table('contacts')->insertGetId(['client_id' => $clientB, 'name' => self::MARKER, 'phone' => '5511988887777', 'phone_normalized' => '5511988887777', 'created_at' => now(), 'updated_at' => now()]);
        $tag = app(ContactRepository::class)->createTag($clientB, (int) $owner->id, 'TAG-' . substr(self::MARKER, 0, 20));
        $entry = app(BlacklistRepository::class)->add((int) $owner->id, '5511977776666', self::MARKER, null);
        $automation = app(AutomationRepository::class)->create($clientB, (int) $owner->id, self::MARKER, '', [
            'schemaVersion' => 1, 'nodes' => [['id' => 'trigger_1', 'type' => 'trigger.manual', 'name' => 'Manual', 'config' => []]], 'edges' => [],
        ]);
        $folder = app(AutomationFolderRepository::class)->create($clientB, (int) $owner->id, self::MARKER);
        $authorization = (new McpAuthorizationRepository(LegacyDb::connection()))
            ->create((int) $owner->id, 'https://cliente.example/app.json', 'App da vítima', [$clientB], ['account:read']);
        $domain = (int) DB::table('client_custom_domains')->insertGetId([
            'organization_id' => $victim['organization'], 'client_id' => $clientB, 'hostname' => 'vitima-qa.example.com',
            'status' => 'pending', 'created_by' => $owner->id, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return compact('victim', 'owner', 'clientB', 'clientB2', 'member', 'memberRow', 'attacker', 'clientA', 'attackerMember', 'contact', 'tag', 'entry', 'automation', 'folder', 'authorization', 'domain');
    }

    public function testForeignIdsInWriteActionsNeverChangeAnotherClient(): void
    {
        $s = $this->scenario();
        $entryId = (int) $s['entry']['id'];
        $publishedBefore = DB::table('automations')->where('id', $s['automation'])->value('published_version');
        $actors = ['atacante' => [$s['attacker'], $s['clientA']], 'membro restrito' => [$s['member'], $s['clientB2']]];
        $statuses = [];

        foreach ($actors as $label => [$user, $activeClient]) {
            $posts = [
                ['/contacts', ['action' => 'update_contact_name', 'contact_id' => $s['contact'], 'contact_name' => 'HACK']],
                ['/contacts', ['action' => 'bulk_add_tag', 'tag_id' => $s['tag'], 'contact_ids' => [$s['contact']]]],
                ['/contacts', ['action' => 'bulk_delete', 'contact_ids' => [$s['contact']]]],
                ['/blacklist', ['action' => 'remove', 'entry_id' => $entryId]],
                ['/automations', ['action' => 'duplicate', 'automation_id' => $s['automation']]],
                ['/automations', ['action' => 'rename_folder', 'folder_id' => $s['folder'], 'folder_name' => 'HACK', 'name' => 'HACK']],
                ['/automations', ['action' => 'delete_folder', 'folder_id' => $s['folder']]],
                ['/automation', ['action' => 'publish', 'automation_id' => $s['automation']]],
                ['/automation', ['action' => 'execute', 'automation_id' => $s['automation']]],
                ['/settings/mcp', ['action' => 'revoke', 'authorization_id' => $s['authorization']]],
                ['/settings/domains', ['action' => 'remove_domain', 'domain_id' => $s['domain']]],
                ['/settings/domains', ['action' => 'verify_domain', 'domain_id' => $s['domain']]],
                ['/settings/domains', ['action' => 'save_domain', 'client_id' => $s['clientB'], 'hostname' => 'sequestro-qa.example.com']],
                ['/settings/team', ['action' => 'remove', 'member_id' => $s['memberRow']]],
                ['/settings/team', ['action' => 'status', 'member_id' => $s['memberRow'], 'status' => 'disabled']],
                ['/settings/team', ['action' => 'update', 'member_id' => $s['attackerMember'], 'name' => 'Cúmplice', 'access_scope' => 'specific', 'client_ids' => [$s['clientB']]]],
            ];
            foreach ($posts as [$path, $data]) {
                $response = $this->actingAs($user)->withSession([ClientContext::SESSION_KEY => $activeClient])->post($path, $data);
                $statuses[] = $label . ' ' . $path . ' ' . $data['action'] . ' → ' . $response->getStatusCode();
                $this->assertLessThan(500, $response->getStatusCode(), $label . ' ' . $path . ' ' . $data['action'] . ' deu 500');
            }
        }
        fwrite(STDERR, implode(PHP_EOL, $statuses) . PHP_EOL);

        $this->assertSame(self::MARKER, DB::table('contacts')->where('id', $s['contact'])->value('name'), 'nome do contato da vítima mudou ou foi apagado');
        $this->assertSame(0, DB::table('contact_tag_assignments')->where('tag_id', $s['tag'])->count(), 'tag da vítima foi aplicada');
        $this->assertTrue(DB::table('user_blacklist')->where('id', $entryId)->exists(), 'entrada da lista de bloqueio da vítima removida');
        $this->assertSame(1, DB::table('automations')->where('name', 'like', self::MARKER . '%')->count(), 'automação da vítima duplicada');
        $this->assertSame($publishedBefore, DB::table('automations')->where('id', $s['automation'])->value('published_version'), 'automação da vítima publicada');
        $this->assertSame(0, DB::table('automation_executions')->where('automation_id', $s['automation'])->count(), 'automação da vítima executada');
        $this->assertSame(self::MARKER, DB::table('automation_folders')->where('id', $s['folder'])->value('name'), 'pasta da vítima renomeada ou apagada');
        $this->assertNull(DB::table('mcp_authorizations')->where('id', $s['authorization'])->value('revoked_at'), 'autorização MCP da vítima revogada');
        $this->assertTrue(DB::table('client_custom_domains')->where('id', $s['domain'])->whereNull('deleted_at')->exists(), 'domínio da vítima removido');
        $this->assertFalse(DB::table('client_custom_domains')->where('hostname', 'sequestro-qa.example.com')->exists(), 'domínio criado no cliente da vítima');
        $this->assertSame('active', DB::table('organization_members')->where('id', $s['memberRow'])->value('status'), 'membro da vítima alterado ou removido');
        $this->assertFalse(DB::table('member_client_access')->where('organization_member_id', $s['attackerMember'])->where('client_id', $s['clientB'])->exists(), 'membro do atacante ganhou acesso ao cliente da vítima');
    }
}
