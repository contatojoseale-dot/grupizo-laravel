<?php

declare(strict_types=1);

namespace Tests\Feature\WhatsApp;

use App\Domain\WhatsApp\WhatsAppAccountRepository;
use App\Domain\WhatsApp\WhatsAppConnectionSynchronizer;
use App\Domain\WhatsApp\WhatsAppConnector;
use App\Domain\Workers\EgressGateway;
use App\Domain\Workers\EgressHttp;
use App\Domain\Workers\ExternalWorkerRepository;
use App\Models\User;
use Illuminate\Database\DatabaseManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class WhatsAppConnectionSynchronizerTest extends TestCase
{
    use RefreshDatabase;

    private function makeSynchronizer(?string $baseUrl = 'http://connector.internal:3333'): WhatsAppConnectionSynchronizer
    {
        $db = $this->app->make(DatabaseManager::class);
        $accounts = new WhatsAppAccountRepository($db);
        $egressHttp = new EgressHttp(new EgressGateway($db, new ExternalWorkerRepository($db)));
        $connector = new WhatsAppConnector(
            http: $this->app->make(HttpFactory::class),
            egressHttp: $egressHttp,
            baseUrl: $baseUrl,
            apiToken: 'test-token',
        );

        return new WhatsAppConnectionSynchronizer($accounts, $connector);
    }

    private function seedOwnerOrganization(User $owner): void
    {
        $organizationId = (int) DB::table('organizations')->insertGetId([
            'owner_user_id' => $owner->id,
            'name' => 'Org ' . $owner->id,
        ]);
        DB::table('organization_members')->insert([
            'organization_id' => $organizationId,
            'user_id' => $owner->id,
            'invited_name' => 'Owner',
            'email' => $owner->email,
            'role' => 'owner',
            'all_clients' => true,
            'status' => 'active',
        ]);
    }

    public function testMissingConnectionInLiveBatchResponseTransitionsConnectedAccountToDisconnected(): void
    {
        $owner = User::factory()->create(['email' => 'owner@example.test']);
        $this->seedOwnerOrganization($owner);
        $clientId = (int) DB::table('clients')->insertGetId(['user_id' => $owner->id, 'name' => 'Cliente A']);
        $connectionId = str_repeat('a', 32);

        $accountId = (int) DB::table('whatsapp_accounts')->insertGetId([
            'client_id' => $clientId,
            'connection_id' => $connectionId,
            'display_name' => 'Comercial',
            'connection_status' => 'connected',
        ]);

        $repository = $this->app->make(WhatsAppAccountRepository::class);
        $account = $repository->findOwned($accountId, $owner->id);
        self::assertIsArray($account);

        $synchronizer = $this->makeSynchronizer();
        $synchronized = $synchronizer->synchronizeKnownStatuses(
            [$account, ['id' => 999999, 'connection_id' => 'invalid id!', 'connection_status' => 'connected']],
            [],
        );

        $storedStatus = DB::table('whatsapp_accounts')->where('id', $accountId)->value('connection_status');
        self::assertSame('disconnected', $synchronized[0]['connection_status']);
        self::assertSame('connected', $synchronized[1]['connection_status']);
        self::assertSame('disconnected', $storedStatus);
    }

    public function testConnectorOutageAndAuthenticatedReconnectNeverCauseFalseDisconnections(): void
    {
        $owner = User::factory()->create();
        $this->seedOwnerOrganization($owner);
        $clientId = (int) DB::table('clients')->insertGetId(['user_id' => $owner->id, 'name' => 'Cliente B']);
        $connReconnecting = str_repeat('b', 32);
        $connFreshPhone = str_repeat('c', 32);

        $idReconnecting = (int) DB::table('whatsapp_accounts')->insertGetId([
            'client_id' => $clientId,
            'connection_id' => $connReconnecting,
            'display_name' => 'Reconnecting',
            'phone_number' => '5511999990001',
            'connection_status' => 'connected',
        ]);
        $idFreshPhone = (int) DB::table('whatsapp_accounts')->insertGetId([
            'client_id' => $clientId,
            'connection_id' => $connFreshPhone,
            'display_name' => 'Awaiting QR',
            'phone_number' => null,
            'connection_status' => 'awaiting_qr',
        ]);

        $repository = $this->app->make(WhatsAppAccountRepository::class);
        $accounts = $repository->allForClientOwned($clientId, $owner->id);

        Http::fake([
            'http://connector.internal:3333/connections/statuses' => Http::sequence()
                ->push(['error' => 'Unavailable'], 503)
                ->push([
                    'connections' => [
                        $connReconnecting => [
                            'status' => 'connecting',
                            'authenticated' => true,
                            'phoneNumber' => '5511999990001',
                        ],
                        $connFreshPhone => [
                            'status' => 'connected',
                            'authenticated' => true,
                            'phoneNumber' => '5511999990002',
                        ],
                    ],
                ], 200),
            'http://connector.internal:3333/connections/*' => Http::response(['error' => 'Unavailable'], 503),
        ]);

        $synchronizer = $this->makeSynchronizer();

        self::assertSame([], $synchronizer->synchronize([]));

        // 1. Outage (503 on both batch & fallback): persisted "connected" status remains untouched.
        $afterOutage = $synchronizer->synchronize($accounts);
        self::assertSame('connected', DB::table('whatsapp_accounts')->where('id', $idReconnecting)->value('connection_status'));
        self::assertCount(2, $afterOutage);

        // 2. Authenticated socket recovery keeps "connected", while newly connected number updates phone & status.
        $afterBatch = $synchronizer->synchronize($accounts);
        $byId = [];
        foreach ($afterBatch as $row) {
            $byId[(int) $row['id']] = $row;
        }

        self::assertSame('connected', $byId[$idReconnecting]['connection_status']);
        self::assertSame('connected', DB::table('whatsapp_accounts')->where('id', $idReconnecting)->value('connection_status'));

        self::assertSame('connected', $byId[$idFreshPhone]['connection_status']);
        self::assertSame('5511999990002', $byId[$idFreshPhone]['phone_number']);
        self::assertSame('5511999990002', DB::table('whatsapp_accounts')->where('id', $idFreshPhone)->value('phone_number'));

        // Unknown live status string is ignored safely.
        $unchanged = $synchronizer->synchronizeAccount($byId[$idFreshPhone], ['status' => 'bogus']);
        self::assertSame('connected', $unchanged['connection_status']);
    }
}
