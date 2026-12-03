<?php

declare(strict_types=1);

namespace Tests\Feature\Workers;

use App\Domain\Security\PersonalData;
use App\Domain\Workers\Contracts\WorkerAuditRecorderInterface;
use App\Domain\Accounts\AccountService;
use App\Domain\Automations\Integrations\Google\GoogleApiClient;
use App\Domain\Automations\Integrations\Google\GoogleConnectionRepository;
use App\Domain\Clients\ClientService;
use App\Domain\Workers\EgressGateway;
use App\Domain\Workers\EgressHttp;
use App\Domain\Workers\EgressPayloadCipher;
use App\Domain\Workers\Exceptions\ExternalWorkerApiException;
use App\Domain\Workers\ExternalWorkerApi;
use App\Domain\Workers\ExternalWorkerRepository;
use App\Domain\Workers\NullWorkerAuditRecorder;
use App\Models\User;
use Illuminate\Database\DatabaseManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

final class ExternalWorkersAndEgressTest extends TestCase
{
    use RefreshDatabase;

    public function testPairingBearerAuthFallbackAndJobLeaseCycleMatchReferenceContract(): void
    {
        $owner = User::factory()->create(['email' => 'owner@example.test']);
        $auditEvents = [];
        $auditRecorder = new class ($auditEvents) implements WorkerAuditRecorderInterface {
            /** @var list<array{event: string, user_id: int, metadata: array<string, int|string|bool|null>}> */
            public array $recorded;

            /**
             * @param list<array{event: string, user_id: int, metadata: array<string, int|string|bool|null>}> $recorded
             */
            public function __construct(array &$recorded)
            {
                $this->recorded = &$recorded;
            }

            public function record(string $event, int $userId, array $metadata = []): void
            {
                $this->recorded[] = ['event' => $event, 'user_id' => $userId, 'metadata' => $metadata];
            }
        };

        $db = $this->app->make(DatabaseManager::class);
        $cipher = new EgressPayloadCipher(configuredKey: '', production: false);
        $workers = new ExternalWorkerRepository($db, $auditRecorder);
        $gateway = new EgressGateway($db, $workers, $cipher);

        self::assertFalse($gateway->shouldUseWorkers(), 'Without workers, outbound traffic stays direct.');

        $pairing = $workers->createPairing('Worker SP', $owner->id);
        $storedHash = (string) DB::table('worker_nodes')->where('id', $pairing['id'])->value('pairing_hash');
        self::assertSame(hash('sha256', $pairing['code']), $storedHash);
        self::assertStringNotContainsString($pairing['code'], $storedHash);
        self::assertFalse($gateway->shouldUseWorkers(), 'Unpaired worker slot does not divert outbound traffic yet.');

        $token = $workers->pair($pairing['code'], 'grupizo-worker/1.0');
        self::assertIsString($token);
        self::assertGreaterThanOrEqual(40, strlen($token));
        self::assertNull($workers->pair($pairing['code'], 'x'), 'Pairing code must be single-use.');
        self::assertNull($workers->pair('AAAAAAAAAAAAAAAAAAAAAAAAAAAA', 'x'), 'Unknown pairing code must fail.');
        self::assertNull($workers->pair('short', 'x'), 'Malformed pairing code must fail.');

        $authenticated = $workers->authenticate('Bearer ' . $token, 'grupizo-worker/1.1');
        self::assertIsArray($authenticated);
        self::assertSame($pairing['id'], (int) $authenticated['id']);
        self::assertNull($workers->authenticate('Bearer ' . str_repeat('x', 64)));
        self::assertSame(1, $workers->onlineCount());
        self::assertTrue($gateway->shouldUseWorkers());

        DB::table('worker_nodes')->where('id', $pairing['id'])->update(['last_seen_at' => '2000-01-01 00:00:00']);
        self::assertTrue($gateway->shouldUseWorkers(), 'Offline workers without fallback must hold calls.');

        $workers->setAllowDirectFallback(true, $owner->id);
        self::assertTrue($workers->allowDirectFallback());
        self::assertFalse($gateway->shouldUseWorkers(), 'Offline workers with fallback enabled allow direct egress.');

        $workers->setAllowDirectFallback(false, $owner->id);
        self::assertFalse($workers->allowDirectFallback());

        DB::table('egress_jobs')->insert([
            'kind' => 'http',
            'payload_ciphertext' => $cipher->encrypt((string) json_encode(['url' => 'https://example.com/', 'timeout' => 10])),
            'expires_at' => gmdate('Y-m-d H:i:sP', time() + 60),
        ]);

        self::assertSame(['queued' => 1, 'claimed' => 0], $gateway->queueStats());

        $job = $gateway->claim((int) $authenticated['id']);
        self::assertIsArray($job);
        self::assertSame('https://example.com/', $job['payload']['url']);
        self::assertSame(32, strlen($job['lease']));
        self::assertSame(['queued' => 0, 'claimed' => 1], $gateway->queueStats());
        self::assertNull($gateway->claim((int) $authenticated['id']), 'Claimed job must not be delivered twice.');

        self::assertFalse($gateway->complete((int) $authenticated['id'], $job['id'], str_repeat('0', 32), true, ['status' => 200]));
        self::assertTrue($gateway->complete((int) $authenticated['id'], $job['id'], $job['lease'], true, ['status' => 200]));

        $completedRow = DB::table('egress_jobs')->where('id', $job['id'])->first();
        self::assertNotNull($completedRow);
        self::assertSame('done', $completedRow->status);
        self::assertStringNotContainsString('200', (string) $completedRow->result_ciphertext);
        self::assertSame(['status' => 200], json_decode($cipher->decrypt((string) $completedRow->result_ciphertext), true));

        DB::table('egress_jobs')->insert([
            'kind' => 'http',
            'payload_ciphertext' => $cipher->encrypt('{}'),
            'expires_at' => gmdate('Y-m-d H:i:sP', time() - 5),
        ]);
        self::assertNull($gateway->claim((int) $authenticated['id']), 'Expired job must never be claimed.');

        $workers->revoke((int) $authenticated['id'], $owner->id);
        self::assertNull($workers->authenticate('Bearer ' . $token));
        self::assertFalse($gateway->shouldUseWorkers());

        $eventNames = array_column($auditRecorder->recorded, 'event');
        self::assertSame([
            'external_worker_pairing_created',
            'external_worker_fallback_changed',
            'external_worker_fallback_changed',
            'external_worker_revoked',
        ], $eventNames);
    }

    public function testMetricsSanitizationPanelStatusAndTunnelTracking(): void
    {
        $owner = User::factory()->create();
        $workers = new ExternalWorkerRepository($this->app->make(DatabaseManager::class));
        $api = new ExternalWorkerApi($workers, 'cb-token', 'api-token');

        $pending = $workers->createPairing("  \n\t  ", $owner->id);
        $pairedSlot = $workers->createPairing('Worker RJ', $owner->id);
        $token = $workers->pair($pairedSlot['code'], ExternalWorkerApi::LATEST_WORKER_VERSION);
        self::assertIsString($token);

        $request = Request::create('/api/worker/heartbeat', 'POST');
        $request->headers->set('Authorization', 'Bearer ' . $token);
        $authed = $api->authenticateRequest($request, ExternalWorkerApi::LATEST_WORKER_VERSION);
        self::assertSame($pairedSlot['id'], (int) $authed['id']);

        $unauthedRequest = Request::create('/api/worker/heartbeat', 'POST');
        try {
            $api->authenticateRequest($unauthedRequest);
            self::fail('Expected missing Bearer header to fail with 401.');
        } catch (ExternalWorkerApiException $exception) {
            self::assertSame(401, $exception->statusCode());
        }

        $workers->storeMetrics($pairedSlot['id'], [
            'cpu_percent' => 88.456,
            'mem_total' => 1000,
            'mem_used' => 500,
            'disk_total' => 2000,
            'disk_used' => 400,
            'out_of_bounds' => 999,
            'cpu_count' => -5,
        ]);

        // Second immediate call within 4s throttle window keeps first snapshot intact.
        $workers->storeMetrics($pairedSlot['id'], ['cpu_percent' => 10.0]);

        $workers->markTunnel($pairedSlot['id']);
        self::assertSame([['id' => $pairedSlot['id'], 'name' => 'Worker RJ']], $workers->tunnelWorkers());

        $panel = $workers->panelStatus([
            'workers' => [
                ['id' => $pairedSlot['id'], 'online' => true, 'streams' => 3],
            ],
            'assignments' => [
                'conn-a' => $pairedSlot['id'],
                'conn-b' => $pairedSlot['id'],
            ],
        ]);

        self::assertCount(2, $panel);
        self::assertSame($pending['id'], $panel[0]['id']);
        self::assertSame('pending', $panel[0]['state']);
        self::assertStringStartsWith('Worker ', $panel[0]['name']);

        self::assertSame($pairedSlot['id'], $panel[1]['id']);
        self::assertSame('online', $panel[1]['state']);
        self::assertFalse($panel[1]['outdated']);
        self::assertTrue($panel[1]['busy']);
        self::assertSame(88.46, $panel[1]['usage']['cpu']);
        self::assertSame(50.0, $panel[1]['usage']['memory']);
        self::assertSame(20.0, $panel[1]['usage']['disk']);
        self::assertSame([
            'capable' => true,
            'tunnel_online' => true,
            'numbers' => 2,
            'streams' => 3,
        ], $panel[1]['whatsapp']);
    }

    public function testEgressGatewayRunAndEgressHttpMediaLocalization(): void
    {
        $owner = User::factory()->create();
        $db = $this->app->make(DatabaseManager::class);
        $cipher = new EgressPayloadCipher(configuredKey: '', production: false);
        $workers = new ExternalWorkerRepository($db);

        $slot = $workers->createPairing('Worker Media', $owner->id);
        $token = $workers->pair($slot['code'], ExternalWorkerApi::LATEST_WORKER_VERSION);
        self::assertIsString($token);
        $worker = $workers->authenticate('Bearer ' . $token, ExternalWorkerApi::LATEST_WORKER_VERSION);
        self::assertIsArray($worker);
        $workerId = (int) $worker['id'];

        $sharedPdo = $db->connection()->getPdo();

        // Seed an old expired job (> 1h ago) to verify deterministic purge on run().
        DB::table('egress_jobs')->insert([
            'kind' => 'http',
            'payload_ciphertext' => $cipher->encrypt('{}'),
            'expires_at' => gmdate('Y-m-d H:i:sP', time() - 7200),
        ]);

        /** @var array{ok: bool, result: array<string, mixed>|null, error: string} $nextOutcome */
        $nextOutcome = ['ok' => true, 'result' => [
            'status' => 200,
            'content_type' => 'image/png',
            'body_b64' => base64_encode('PNG-BINARY-DATA'),
        ], 'error' => ''];

        $workerClaimer = new EgressGateway($db, $workers, $cipher);
        $gateway = new EgressGateway(
            db: $db,
            workers: $workers,
            cipher: $cipher,
            independentPdoResolver: static fn () => $sharedPdo,
            pollSleeper: static function () use ($workerClaimer, $workerId, &$nextOutcome): void {
                $claimed = $workerClaimer->claim($workerId);
                if ($claimed !== null) {
                    $workerClaimer->complete(
                        $workerId,
                        $claimed['id'],
                        $claimed['lease'],
                        $nextOutcome['ok'],
                        $nextOutcome['result'],
                        $nextOutcome['error'],
                    );
                }
            },
            purgeProbabilityDenominator: 1,
        );

        $tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'grupizo-egress-test-' . bin2hex(random_bytes(6));
        mkdir($tempDir, 0770, true);
        $staleFile = $tempDir . DIRECTORY_SEPARATOR . 'egress-stale.png';
        file_put_contents($staleFile, 'old');
        touch($staleFile, time() - 90_000);

        try {
            $egressHttp = new EgressHttp($gateway, $tempDir, purgeProbabilityDenominator: 1);

            self::assertNull($egressHttp->localizeMedia(null, 'image'));
            self::assertSame('/local/file.png', $egressHttp->localizeMedia('/local/file.png', 'image'));
            self::assertSame('https://cdn.example.com/file.exe', $egressHttp->localizeMedia('https://cdn.example.com/file.exe', 'image'));

            $url = 'https://cdn.example.com/banner.png';
            $localized = $egressHttp->localizeMedia($url, 'image');
            $expectedPath = $tempDir . DIRECTORY_SEPARATOR . 'egress-' . hash('sha256', $url) . '.png';

            self::assertSame($expectedPath, $localized);
            self::assertFileExists($expectedPath);
            self::assertSame('PNG-BINARY-DATA', file_get_contents($expectedPath));
            self::assertFileDoesNotExist($staleFile);
            self::assertSame(0, DB::table('egress_jobs')->count(), 'Completed and purged egress jobs must be cleaned up.');

            // Worker failure surfaces sanitized error message.
            $nextOutcome = ['ok' => false, 'result' => null, 'error' => "Falha SSRF bloqueada\n"];
            try {
                $egressHttp->request('POST', 'https://example.com/hook', ['X-Test' => '1'], '{"a":1}', 5, 1024);
                self::fail('Expected worker failure to throw RuntimeException.');
            } catch (RuntimeException $exception) {
                self::assertSame('Falha SSRF bloqueada', $exception->getMessage());
            }

            // Blocked target response surfaces blocked reason.
            $nextOutcome = ['ok' => true, 'result' => ['blocked' => 'Destino interno bloqueado.'], 'error' => ''];
            try {
                $egressHttp->request('GET', 'https://example.com', [], null, 5, 1024);
                self::fail('Expected blocked response to throw RuntimeException.');
            } catch (RuntimeException $exception) {
                self::assertSame('Destino interno bloqueado.', $exception->getMessage());
            }

            // Oversized response body is rejected.
            $nextOutcome = ['ok' => true, 'result' => ['status' => 200, 'body_b64' => base64_encode('1234567890')], 'error' => ''];
            try {
                $egressHttp->request('GET', 'https://example.com', [], null, 5, 4);
                self::fail('Expected oversized response to throw RuntimeException.');
            } catch (RuntimeException $exception) {
                self::assertSame('A resposta externa ultrapassou o limite permitido.', $exception->getMessage());
            }
        } finally {
            foreach (glob($tempDir . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($tempDir);
        }
    }

    public function testCalendarEgressCannotSendLegacyInvitesOrReminders(): void
    {
        $owner = User::factory()->create();
        app(AccountService::class)->ensureForUser($owner);
        $clientId = app(ClientService::class)->create($owner->id, 'Calendário');
        $connectionId = app(GoogleConnectionRepository::class)->save(
            $clientId,
            $owner->id,
            'calendar@example.test',
            ['access_token' => 'fixture', 'refresh_token' => 'fixture', 'expires_in' => 3600],
            [],
        );
        $db = app(DatabaseManager::class);
        $workers = new ExternalWorkerRepository($db);
        $slot = $workers->createPairing('Calendar worker', $owner->id);
        $workers->pair($slot['code'], ExternalWorkerApi::LATEST_WORKER_VERSION);
        $workerId = $slot['id'];
        $claimer = new EgressGateway($db, $workers);
        $gateway = new EgressGateway(
            db: $db,
            workers: $workers,
            independentPdoResolver: static fn () => $db->connection()->getPdo(),
            pollSleeper: static function () use ($claimer, $workerId): void {
                $job = $claimer->claim($workerId);
                self::assertNotNull($job);
                $payload = $job['payload'];
                self::assertSame('https://www.googleapis.com/calendar/v3/calendars/primary/events?sendUpdates=none', $payload['url']);
                $event = json_decode(base64_decode((string) $payload['body_b64']), true, flags: JSON_THROW_ON_ERROR);
                self::assertIsArray($event);
                self::assertArrayNotHasKey('attendees', $event);
                self::assertSame(['useDefault' => false], $event['reminders']);
                self::assertTrue($claimer->complete($workerId, $job['id'], $job['lease'], true, [
                    'status' => 200,
                    'body_b64' => base64_encode('{"id":"fixture-event"}'),
                ]));
            },
        );
        $this->app->instance(EgressHttp::class, new EgressHttp($gateway));

        $event = app(GoogleApiClient::class)->createCalendarEvent($clientId, $connectionId, [
            'summary' => 'Evento',
            'start' => '2026-12-03T12:00:00+00:00',
            'end' => '2026-12-03T13:00:00+00:00',
            'timezone' => 'UTC',
            'attendees' => ['guest@example.test'],
            'notification' => 'all',
        ]);
        self::assertSame('fixture-event', $event['id']);
    }

    public function testEgressGatewayTimeoutMarksQueuedJobExpiredAndDistinguishesClaimedTimeout(): void
    {
        $owner = User::factory()->create();
        $db = $this->app->make(DatabaseManager::class);
        $cipher = new EgressPayloadCipher(configuredKey: '', production: false);
        $workers = new ExternalWorkerRepository($db);

        $slot = $workers->createPairing('Worker Timeout', $owner->id);
        $token = $workers->pair($slot['code'], ExternalWorkerApi::LATEST_WORKER_VERSION);
        self::assertIsString($token);
        $worker = $workers->authenticate('Bearer ' . $token);
        self::assertIsArray($worker);
        $workerId = (int) $worker['id'];

        $clock = 1000.0;
        $sharedPdo = $db->connection()->getPdo();
        $workerClaimer = new EgressGateway($db, $workers, $cipher);

        // 1. Unclaimed job expires cleanly.
        $queuedTimeoutGateway = new EgressGateway(
            db: $db,
            workers: $workers,
            cipher: $cipher,
            independentPdoResolver: static fn () => $sharedPdo,
            pollSleeper: static function () use (&$clock): void {
                $clock += 100.0;
            },
            microtime: static function () use (&$clock): float {
                return $clock;
            },
            purgeProbabilityDenominator: 1000,
        );

        try {
            $queuedTimeoutGateway->run('http', ['url' => 'https://example.com/slow'], 2);
            self::fail('Expected unclaimed job timeout.');
        } catch (RuntimeException $exception) {
            self::assertSame('Nenhum worker externo disponível atendeu a chamada a tempo.', $exception->getMessage());
        }

        // 2. Claimed job that never reports back produces uncertain outcome message.
        $claimedTimeoutGateway = new EgressGateway(
            db: $db,
            workers: $workers,
            cipher: $cipher,
            independentPdoResolver: static fn () => $sharedPdo,
            pollSleeper: static function () use ($workerClaimer, $workerId, &$clock): void {
                $workerClaimer->claim($workerId);
                $clock += 100.0;
            },
            microtime: static function () use (&$clock): float {
                return $clock;
            },
            purgeProbabilityDenominator: 1000,
        );

        try {
            $claimedTimeoutGateway->run('http', ['url' => 'https://example.com/hang'], 2);
            self::fail('Expected claimed job timeout.');
        } catch (RuntimeException $exception) {
            self::assertSame('O worker externo não confirmou o resultado da chamada a tempo.', $exception->getMessage());
        }
    }

    public function testIndependentPdoCommitsVisiblyOutsideCallerTransactionOnPostgreSql(): void
    {
        $db = $this->app->make(DatabaseManager::class);
        if ($db->connection()->getDriverName() !== 'pgsql') {
            $gateway = new EgressGateway($db, new ExternalWorkerRepository($db));
            self::assertSame($db->connection()->getPdo(), $gateway->independentPdo());

            return;
        }

        $cipher = new EgressPayloadCipher(configuredKey: '', production: false);
        $gateway = new EgressGateway($db, new ExternalWorkerRepository($db), $cipher);
        $independent = $gateway->independentPdo();

        self::assertNotSame($db->connection()->getPdo(), $independent);

        // Even while RefreshDatabase holds an open transaction on the primary connection,
        // writes on independentPdo commit immediately on their own PostgreSQL session.
        $insert = $independent->prepare(
            'INSERT INTO egress_jobs (kind, payload_ciphertext, expires_at) VALUES (:kind, :payload, :expires) RETURNING id'
        );
        $insert->execute([
            'kind' => 'http',
            'payload' => $cipher->encrypt('{}'),
            'expires' => gmdate('Y-m-d H:i:sP', time() + 60),
        ]);
        $jobId = (int) $insert->fetchColumn();

        try {
            $visibleFromPrimary = DB::table('egress_jobs')->where('id', $jobId)->exists();
            self::assertTrue($visibleFromPrimary);
        } finally {
            $independent->prepare('DELETE FROM egress_jobs WHERE id = :id')->execute(['id' => $jobId]);
        }
    }

    public function testDefaultAuditRecorderPersistsSecurityAuditLogAndCipherInteroperatesWithPersonalData(): void
    {
        $owner = User::factory()->create(['email' => 'audit-owner@example.test']);
        DB::table('organizations')->insert([
            'owner_user_id' => $owner->id,
            'name' => 'Audit Org',
        ]);

        $repository = $this->app->make(ExternalWorkerRepository::class);
        $pairing = $repository->createPairing('Worker Auditado', $owner->id);
        $repository->setAllowDirectFallback(true, $owner->id);
        $repository->revoke($pairing['id'], $owner->id);

        $events = DB::table('security_audit_log')
            ->where('user_id', $owner->id)
            ->orderBy('id')
            ->pluck('event_name')
            ->all();

        self::assertSame([
            'external_worker_pairing_created',
            'external_worker_fallback_changed',
            'external_worker_revoked',
        ], $events);

        $nullRecorder = new NullWorkerAuditRecorder();
        $nullRecorder->record('ignored_event', $owner->id);

        $rawKey = str_repeat('k', 32);
        config(['grupizo.personal_data_key' => $rawKey]);
        $personalData = $this->app->make(PersonalData::class);
        $egressCipher = new EgressPayloadCipher();

        $fromEgress = $egressCipher->encrypt('{"secret":"value"}');
        self::assertSame('{"secret":"value"}', $personalData->decrypt($fromEgress));

        $fromPersonalData = $personalData->encrypt('{"token":"abc"}');
        self::assertSame('{"token":"abc"}', $egressCipher->decrypt($fromPersonalData));
    }
}
