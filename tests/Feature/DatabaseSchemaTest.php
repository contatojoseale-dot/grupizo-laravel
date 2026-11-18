<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class DatabaseSchemaTest extends TestCase
{
    use RefreshDatabase;

    public function testConsolidatedSchemaCreatesCoreDomainTablesAndDefaultRows(): void
    {
        $expectedTables = [
            'users',
            'user_settings',
            'user_sessions',
            'user_recovery_codes',
            'organizations',
            'organization_members',
            'clients',
            'member_client_access',
            'contacts',
            'user_blacklist',
            'whatsapp_accounts',
            'whatsapp_group_catalog',
            'worker_nodes',
            'egress_jobs',
            'egress_settings',
            'campaigns',
            'campaign_community_instances',
            'campaign_broadcasts',
            'campaign_smart_links',
            'automations',
            'automation_executions',
            'performance_reports',
            'email_settings',
            'mcp_authorizations',
            'mcp_operation_approvals',
        ];

        foreach ($expectedTables as $table) {
            self::assertTrue(Schema::hasTable($table), "Missing expected table: {$table}");
        }

        self::assertSame(1, DB::table('egress_settings')->where('id', 1)->count());
        self::assertSame(1, DB::table('email_settings')->where('id', 1)->count());
    }

    public function testEffectiveClientAccessViewEnforcesTenantAndMemberIsolation(): void
    {
        $owner = User::factory()->create(['email' => 'owner@example.test']);
        $fullMember = User::factory()->create(['email' => 'full@example.test']);
        $scopedMember = User::factory()->create(['email' => 'scoped@example.test']);
        $disabledMember = User::factory()->create(['email' => 'disabled@example.test']);
        $outsider = User::factory()->create(['email' => 'outsider@example.test']);

        $organizationId = (int) DB::table('organizations')->insertGetId([
            'owner_user_id' => $owner->id,
            'name' => 'Grupizo Org',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $clientAlphaId = (int) DB::table('clients')->insertGetId([
            'user_id' => $owner->id,
            'name' => 'Cliente Alpha',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $clientBetaId = (int) DB::table('clients')->insertGetId([
            'user_id' => $owner->id,
            'name' => 'Cliente Beta',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('organization_members')->insert([
            'organization_id' => $organizationId,
            'user_id' => $owner->id,
            'invited_name' => 'Owner',
            'email' => $owner->email,
            'role' => 'owner',
            'all_clients' => true,
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('organization_members')->insert([
            'organization_id' => $organizationId,
            'user_id' => $fullMember->id,
            'invited_name' => 'Full Access',
            'email' => $fullMember->email,
            'role' => 'member',
            'all_clients' => true,
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $scopedMemberRowId = (int) DB::table('organization_members')->insertGetId([
            'organization_id' => $organizationId,
            'user_id' => $scopedMember->id,
            'invited_name' => 'Scoped Member',
            'email' => $scopedMember->email,
            'role' => 'member',
            'all_clients' => false,
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('member_client_access')->insert([
            'organization_member_id' => $scopedMemberRowId,
            'client_id' => $clientAlphaId,
            'created_at' => now(),
        ]);

        DB::table('organization_members')->insert([
            'organization_id' => $organizationId,
            'user_id' => $disabledMember->id,
            'invited_name' => 'Disabled Member',
            'email' => $disabledMember->email,
            'role' => 'member',
            'all_clients' => true,
            'status' => 'disabled',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $ownerClients = DB::table('effective_client_access')
            ->where('user_id', $owner->id)
            ->orderBy('client_id')
            ->pluck('client_id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();

        $fullMemberClients = DB::table('effective_client_access')
            ->where('user_id', $fullMember->id)
            ->orderBy('client_id')
            ->pluck('client_id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();

        $scopedMemberClients = DB::table('effective_client_access')
            ->where('user_id', $scopedMember->id)
            ->orderBy('client_id')
            ->pluck('client_id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();

        $disabledClients = DB::table('effective_client_access')
            ->where('user_id', $disabledMember->id)
            ->pluck('client_id')
            ->all();

        $outsiderClients = DB::table('effective_client_access')
            ->where('user_id', $outsider->id)
            ->pluck('client_id')
            ->all();

        self::assertSame([$clientAlphaId, $clientBetaId], $ownerClients);
        self::assertSame([$clientAlphaId, $clientBetaId], $fullMemberClients);
        self::assertSame([$clientAlphaId], $scopedMemberClients);
        self::assertSame([], $disabledClients);
        self::assertSame([], $outsiderClients);
    }
}
