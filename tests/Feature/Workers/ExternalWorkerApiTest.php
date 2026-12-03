<?php

declare(strict_types=1);

namespace Tests\Feature\Workers;

use App\Domain\Workers\EgressGateway;
use App\Domain\Workers\EgressPayloadCipher;
use App\Domain\Workers\ExternalWorkerApi;
use App\Domain\Workers\ExternalWorkerRepository;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\TestCase;

/**
 * Protocolo dos workers externos (antes public/api/worker/*.php): pareamento, presença, fila de saída e o túnel do
 * WhatsApp, chamados sem sessão nem CSRF.
 */
final class ExternalWorkerApiTest extends TestCase
{
    use RefreshDatabase;

    private const INTERNAL_TOKEN = 'token-interno-do-conector-com-tamanho-suficiente';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'grupizo.workers.claim_wait_seconds' => 0,
            'grupizo.whatsapp.callback_token' => self::INTERNAL_TOKEN,
        ]);
    }

    public function testPairingExchangesTheCodeForAToken(): void
    {
        $code = $this->pairingCode();

        $response = $this->postJson('/api/worker/pair.php', ['code' => $code, 'version' => 'grupizo-worker/1.2'])
            ->assertOk()
            ->assertHeader('X-Grupizo-Worker-Latest', ExternalWorkerApi::LATEST_WORKER_VERSION)
            ->assertHeader('Cache-Control', 'no-store, private');
        $token = (string) $response->json('token');
        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]{40,96}$/', $token);
        self::assertSame(hash('sha256', $token), DB::table('worker_nodes')->value('token_hash'));

        // O código vale uma única vez.
        $this->postJson('/api/worker/pair.php', ['code' => $code])->assertForbidden()->assertJson(['error' => 'invalid_or_expired_code']);
    }

    public function testPairingIsRateLimited(): void
    {
        for ($attempt = 0; $attempt < 10; $attempt++) {
            $this->postJson('/api/worker/pair.php', ['code' => str_repeat('x', 30)])->assertForbidden();
        }

        $this->postJson('/api/worker/pair.php', ['code' => $this->pairingCode()])
            ->assertStatus(429)
            ->assertJson(['error' => 'too_many_attempts']);
    }

    public function testInvalidJsonAndMissingTokenAreRejected(): void
    {
        $this->call('POST', '/api/worker/heartbeat.php', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{nao-e-json')
            ->assertStatus(400)
            ->assertJson(['error' => 'invalid_json']);
        $this->postJson('/api/worker/heartbeat.php', ['version' => 'x'])->assertUnauthorized()->assertJson(['error' => 'invalid_token']);
        $this->postJson('/api/worker/claim.php', [], ['Authorization' => 'Bearer ' . str_repeat('a', 48)])->assertUnauthorized();
    }

    public function testHeartbeatStoresPresenceAndMetrics(): void
    {
        $token = $this->pairedToken();
        DB::table('worker_nodes')->update(['last_seen_at' => null, 'metrics_at' => null]);

        $this->postJson('/api/worker/heartbeat.php', ['version' => 'grupizo-worker/1.3', 'metrics' => ['cpu_percent' => 42.5, 'cpu_count' => 8]], $this->bearer($token))
            ->assertNoContent()
            ->assertHeader('X-Grupizo-Worker-Latest', ExternalWorkerApi::LATEST_WORKER_VERSION);

        $worker = DB::table('worker_nodes')->first();
        self::assertNotNull($worker?->last_seen_at);
        self::assertSame('grupizo-worker/1.3', $worker->version);
        $metrics = json_decode((string) $worker->metrics_json, true);
        self::assertIsArray($metrics);
        self::assertEquals(42.5, $metrics['cpu_percent']);
    }

    public function testClaimHandsOutTheNextJobAndResultCompletesIt(): void
    {
        $token = $this->pairedToken();
        $jobId = $this->queueJob(['url' => 'https://exemplo.test/', 'timeout' => 10]);

        $job = $this->postJson('/api/worker/claim.php', ['version' => 'grupizo-worker/1.2'], $this->bearer($token))
            ->assertOk()
            ->json('job');
        self::assertIsArray($job);
        self::assertSame($jobId, (int) $job['id']);
        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/', (string) $job['lease']);
        self::assertSame('claimed', DB::table('egress_jobs')->where('id', $jobId)->value('status'));

        $this->postJson('/api/worker/result.php', ['id' => $jobId, 'lease' => str_repeat('0', 32), 'ok' => true, 'result' => []], $this->bearer($token))
            ->assertStatus(409)
            ->assertJson(['accepted' => false]);
        $this->postJson('/api/worker/result.php', ['id' => $jobId, 'lease' => $job['lease'], 'ok' => true, 'result' => ['status' => 200]], $this->bearer($token))
            ->assertOk()
            ->assertJson(['accepted' => true]);
        self::assertNotSame('claimed', DB::table('egress_jobs')->where('id', $jobId)->value('status'));
    }

    public function testOldWorkersCannotClaimOrCompleteLegacySmtpJobs(): void
    {
        $token = $this->pairedToken();
        $workerId = DB::table('worker_nodes')->value('id');
        $jobId = $this->queueJob(['host' => 'smtp.example.test'], 'smtp');
        $testJobId = $this->queueJob(['host' => 'grupizo-outbound'], 'smtp_test');
        $lease = str_repeat('a', 32);
        DB::table('egress_jobs')->where('id', $jobId)->update([
            'status' => 'claimed', 'worker_id' => $workerId, 'lease_token' => $lease,
        ]);

        $httpJobId = $this->queueJob(['url' => 'https://example.test/']);
        $headers = $this->bearer($token);
        $this->postJson('/api/worker/claim.php', ['version' => 'grupizo-worker/1.2'], $headers)
            ->assertOk()->assertJsonPath('job.id', $httpJobId)->assertJsonPath('job.kind', 'http');
        $this->postJson('/api/worker/claim.php', [], $headers)->assertNoContent();
        $this->postJson('/api/worker/result.php', ['id' => $jobId, 'lease' => $lease, 'ok' => true], $headers)
            ->assertStatus(409)->assertJson(['accepted' => false]);
        $this->assertDatabaseHas('egress_jobs', ['id' => $jobId, 'status' => 'claimed', 'lease_token' => $lease]);
        $this->assertDatabaseHas('egress_jobs', ['id' => $testJobId, 'status' => 'queued']);
    }

    public function testSmtpEgressCannotBeEnqueued(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unsupported egress job kind.');
        app(EgressGateway::class)->run('smtp', ['host' => 'smtp.example.test'], 2);
    }

    public function testClaimWithoutWorkAnswersNoContent(): void
    {
        $token = $this->pairedToken();

        $this->postJson('/api/worker/claim.php', ['version' => 'grupizo-worker/1.2'], $this->bearer($token))->assertNoContent();
    }

    public function testResultValidatesTheJobReference(): void
    {
        $token = $this->pairedToken();

        foreach ([['id' => 0, 'lease' => str_repeat('a', 32)], ['id' => 1, 'lease' => 'curto'], ['lease' => str_repeat('a', 32)]] as $input) {
            $this->postJson('/api/worker/result.php', $input, $this->bearer($token))->assertStatus(400)->assertJson(['error' => 'invalid_job']);
        }
    }

    public function testRevokedWorkersLoseAccess(): void
    {
        $token = $this->pairedToken();
        $admin = User::factory()->create();
        app(ExternalWorkerRepository::class)->revoke((int) DB::table('worker_nodes')->value('id'), (int) $admin->id);

        $this->postJson('/api/worker/heartbeat.php', [], $this->bearer($token))->assertUnauthorized();
    }

    public function testTunnelAuthNeedsTheConnectorSignatureAndMarksTheWorker(): void
    {
        $token = $this->pairedToken();

        $this->postJson('/api/worker/tunnel-auth.php', ['token' => $token])->assertForbidden()->assertJson(['error' => 'forbidden']);
        $this->signed('/api/worker/tunnel-auth.php', ['token' => str_repeat('b', 48)])->assertUnauthorized()->assertJson(['error' => 'invalid_token']);

        $this->signed('/api/worker/tunnel-auth.php', ['token' => $token, 'version' => 'grupizo-worker/1.2'])
            ->assertOk()
            ->assertJsonPath('worker.name', 'Worker Teste');
        self::assertNotNull(DB::table('worker_nodes')->value('tunnel_seen_at'));
    }

    public function testTunnelPolicyListsTunnelWorkersAndTheFallback(): void
    {
        $token = $this->pairedToken();
        $this->signed('/api/worker/tunnel-auth.php', ['token' => $token])->assertOk();
        DB::table('egress_settings')->where('id', 1)->update(['allow_direct_fallback' => true]);

        $this->postJson('/api/worker/tunnel-policy.php', [])->assertForbidden();
        $response = $this->signed('/api/worker/tunnel-policy.php', [])
            ->assertOk()
            ->assertJsonPath('allow_direct_fallback', true);
        self::assertSame((int) DB::table('worker_nodes')->value('id'), (int) $response->json('workers.0.id'));
    }

    private function pairingCode(): string
    {
        $admin = User::factory()->create();

        return app(ExternalWorkerRepository::class)->createPairing('Worker Teste', (int) $admin->id)['code'];
    }

    private function pairedToken(): string
    {
        $token = app(ExternalWorkerRepository::class)->pair($this->pairingCode(), 'grupizo-worker/1.2');
        self::assertIsString($token);

        return $token;
    }

    /** @param array<string, mixed> $payload */
    private function queueJob(array $payload, string $kind = 'http'): int
    {
        return (int) DB::table('egress_jobs')->insertGetId([
            'kind' => $kind,
            'payload_ciphertext' => app(EgressPayloadCipher::class)->encrypt((string) json_encode($payload)),
            'status' => 'queued',
            'created_at' => now(),
            'expires_at' => now()->addMinutes(5),
        ]);
    }

    /** @return array<string, string> */
    private function bearer(string $token): array
    {
        return ['Authorization' => 'Bearer ' . $token];
    }

    /**
     * Chamada interna assinada como o conector do WhatsApp faz (HMAC-SHA256 do corpo com o token de callback).
     *
     * @param array<string, mixed> $body
     * @return TestResponse<\Symfony\Component\HttpFoundation\Response>
     */
    private function signed(string $path, array $body): TestResponse
    {
        $raw = json_encode($body === [] ? new \stdClass() : $body, JSON_THROW_ON_ERROR);

        return $this->call('POST', $path, [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_GRUPIZO_SIGNATURE' => hash_hmac('sha256', $raw, self::INTERNAL_TOKEN),
        ], $raw);
    }
}
