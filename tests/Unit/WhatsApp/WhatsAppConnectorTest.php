<?php

declare(strict_types=1);

namespace Tests\Unit\WhatsApp;

use App\Domain\WhatsApp\Contracts\CommunityPermissionGuardInterface;
use App\Domain\WhatsApp\Contracts\WelcomeConfigurationGateInterface;
use App\Domain\WhatsApp\WhatsAppConnector;
use App\Domain\Workers\EgressGateway;
use App\Domain\Workers\EgressHttp;
use App\Domain\Workers\ExternalWorkerRepository;
use DomainException;
use Illuminate\Database\DatabaseManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use LogicException;
use Tests\TestCase;

final class WhatsAppConnectorTest extends TestCase
{
    use RefreshDatabase;

    private function makeConnector(
        ?CommunityPermissionGuardInterface $permissionGuard = null,
        ?WelcomeConfigurationGateInterface $welcomeGate = null,
        ?string $baseUrl = 'http://connector.internal:3333',
        ?string $apiToken = 'secret-connector-token',
    ): WhatsAppConnector {
        $db = $this->app->make(DatabaseManager::class);
        $egressHttp = new EgressHttp(new EgressGateway($db, new ExternalWorkerRepository($db)));

        return new WhatsAppConnector(
            http: $this->app->make(HttpFactory::class),
            egressHttp: $egressHttp,
            permissionGuard: $permissionGuard ?? new class () implements CommunityPermissionGuardInterface {
                public function hasBlockingJid(string $communityId): bool
                {
                    return false;
                }
            },
            welcomeGate: $welcomeGate,
            baseUrl: $baseUrl,
            apiToken: $apiToken,
        );
    }

    public function testUnconfiguredConnectorReturnsNullWithoutError(): void
    {
        $connector = $this->makeConnector(baseUrl: '', apiToken: '');

        self::assertNull($connector->workerTunnels());
        self::assertNull($connector->lastError());
    }

    public function testConnectionLifecycleBatchStatusesFallbackAndErrorEnvelope(): void
    {
        Http::fake([
            'http://connector.internal:3333/connections' => Http::response(['status' => 'awaiting_qr'], 200),
            'http://connector.internal:3333/worker-tunnels' => Http::response(['workers' => [], 'assignments' => []], 200),
            'http://connector.internal:3333/worker-tunnels/assignments' => Http::response(['assigned' => true], 200),
            'http://connector.internal:3333/connections/conn-1/diagnostics' => Http::response(['socket' => 'open'], 200),
            'http://connector.internal:3333/connections/conn-1/refresh' => Http::response(['refreshed' => true], 200),
            'http://connector.internal:3333/connections/conn-1/profile' => Http::response(['updated' => true], 200),
            'http://connector.internal:3333/connections/statuses' => Http::sequence()
                ->push(['connections' => ['conn-1' => ['status' => 'connected']]], 200)
                ->push(['error' => 'Not implemented'], 404),
            'http://connector.internal:3333/connections/conn-1' => Http::sequence()
                ->push(['status' => 'connected', 'authenticated' => true], 200)
                ->push(['deleted' => true], 200),
            'http://connector.internal:3333/connections/rate-limited' => Http::response([
                'error' => "Limite atingido\naguarde",
                'retryable' => true,
                'retryAfterMs' => 4000,
            ], 429),
            'http://connector.internal:3333/connections/down' => static function (): never {
                throw new ConnectionException('Connection refused');
            },
        ]);

        $connector = $this->makeConnector();

        self::assertSame(['status' => 'awaiting_qr'], $connector->startConnection('conn-1', true));
        self::assertSame(['workers' => [], 'assignments' => []], $connector->workerTunnels());
        self::assertSame(['assigned' => true], $connector->assignWorker('conn-1', 7));
        self::assertSame(['socket' => 'open'], $connector->connectionDiagnostics('conn-1'));
        self::assertSame(['refreshed' => true], $connector->refreshConnectionQr('conn-1'));
        self::assertSame(['updated' => true], $connector->updateProfile('conn-1', 'Grupizo', '/tmp/a.jpg', true));

        self::assertSame([], $connector->connectionStatuses(['invalid spaces']));
        self::assertSame(['conn-1' => ['status' => 'connected']], $connector->connectionStatuses(['conn-1', 'conn-1']));
        // Second call exercises per-connection fallback when /connections/statuses returns 404.
        self::assertSame(
            ['conn-1' => ['status' => 'connected', 'authenticated' => true]],
            $connector->connectionStatuses(['conn-1']),
        );
        self::assertTrue($connector->deleteConnection('conn-1'));

        self::assertNull($connector->connectionStatus('rate-limited'));
        self::assertSame([
            'code' => 'WHATSAPP_RATE_LIMIT',
            'message' => 'Limite atingido aguarde',
            'retryable' => true,
            'status_code' => 429,
            'retry_after_ms' => 4000,
        ], $connector->lastError());

        self::assertNull($connector->connectionStatus('down'));
        self::assertSame([
            'code' => 'WHATSAPP_OPERATION_FAILED',
            'message' => 'Não foi possível concluir a operação no WhatsApp.',
            'retryable' => false,
            'status_code' => 0,
            'retry_after_ms' => null,
        ], $connector->lastError());
    }

    public function testGroupCommunityBroadcastAndDirectEndpointsPreserveWireContracts(): void
    {
        Http::fake(static fn (ClientRequest $request) => match (true) {
            str_ends_with($request->url(), '/groups') && $request->method() === 'GET'
                => Http::response(['groups' => [['groupId' => '1@g.us', 'name' => 'G1', 'description' => '', 'memberCount' => 10]]], 200),
            str_ends_with($request->url(), '/entities')
                => Http::response(['groups' => [['id' => '1@g.us']], 'communities' => [['id' => '2@g.us']], 'operation' => ['id' => 'op-1']], 200),
            str_ends_with($request->url(), '/communities') && $request->method() === 'GET'
                => Http::response(['communities' => [['communityId' => '2@g.us', 'name' => 'C1', 'description' => '', 'memberCount' => 5, 'pictureUrl' => null]]], 200),
            default => Http::response(['ok' => true, 'method' => $request->method(), 'url' => $request->url()], 200),
        });

        $welcomeGate = new class () implements WelcomeConfigurationGateInterface {
            public function prepareConnectorPayload(
                string $connectionId,
                array $automations,
                ?string $mcpApprovalId = null,
                ?string $configurationOperationId = null,
            ): array {
                return [
                    'automations' => $automations,
                    'configurationRevision' => 3,
                    'configurationHash' => str_repeat('f', 64),
                ];
            }
        };

        $connector = $this->makeConnector(welcomeGate: $welcomeGate);

        self::assertSame(['ok' => true], array_intersect_key((array) $connector->createGroup('c1', [
            'groupName' => 'G',
            'description' => 'D',
            'accessMode' => 'private',
            'adminOnly' => true,
            'picturePath' => null,
            'creationKey' => 'k1',
        ]), ['ok' => true]));
        self::assertNotNull($connector->groupProvision('c1', 'op1', 'create', ['name' => 'G']));
        self::assertNotNull($connector->groupProvisionStatus('c1', 'op1'));
        self::assertCount(1, (array) $connector->availableGroups('c1'));
        self::assertArrayHasKey('operation', (array) $connector->availableGroupEntities('c1'));
        self::assertNotNull($connector->applyGroupTemplate('c1', '1@g.us', 'G', 'D', '/tmp/g.png'));
        self::assertNotNull($connector->leaveGroup('c1', '1@g.us'));
        self::assertNotNull($connector->groupInvite('c1', '1@g.us'));
        self::assertNotNull($connector->groupMetadata('c1', '1@g.us'));
        self::assertNotNull($connector->sendGroupMessage('c1', '1@g.us', 'Oi', '/tmp/m.jpg', 'image', 'm.jpg', 'op-msg-1'));

        self::assertNotNull($connector->createCommunity('c1', ['communityName' => 'C', 'creationKey' => 'ck1']));
        self::assertNotNull($connector->communityCreationStatus('c1', 'ck1'));
        self::assertNotNull($connector->communityCreationReconcile('c1', 'ck1'));
        self::assertCount(1, (array) $connector->availableCommunities('c1'));
        self::assertNotNull($connector->updateCommunity('c1', '2@g.us', 'C', 'D', '/tmp/c.png'));
        self::assertNotNull($connector->updateEntityPhoto('c1', '2@g.us', 'community', '/tmp/c.png', str_repeat('a', 64), 'op-photo'));
        self::assertNotNull($connector->entityPhotoStatus('c1', 'op-photo'));
        self::assertNotNull($connector->importCommunityUpdate('c1', '2@g.us', 'op-imp', 'C', 'D', '/tmp/c.png'));
        self::assertNotNull($connector->communityImportStatus('c1', '2@g.us', 'op-imp', true));
        self::assertNotNull($connector->sendCommunityAnnouncement('c1', '2@g.us', 'Aviso', '/tmp/a.jpg', 'image', 'a.jpg', 'op-ann-1'));
        self::assertNotNull($connector->createCommunityGroup('c1', '2@g.us', [
            'groupName' => 'Sub',
            'description' => '',
            'accessMode' => 'private',
            'adminOnly' => false,
            'picturePath' => null,
            'creationKey' => 'ck2',
        ]));
        self::assertNotNull($connector->communityMetadata('c1', '2@g.us'));
        self::assertNotNull($connector->communityMembers('c1', '2@g.us'));
        self::assertNotNull($connector->communityInvite('c1', '2@g.us'));
        self::assertNotNull($connector->communityPermissionState('c1', '2@g.us'));
        self::assertNotNull($connector->applyCommunityPermissions('c1', '2@g.us', 'op-perm', ['announce' => false], ['announce' => true]));
        self::assertNotNull($connector->communityPermissionOperation('c1', 'op-perm'));
        self::assertNotNull($connector->fenceAbsentCommunityPermission('c1', 'op-fence', '2@g.us', str_repeat('b', 64)));
        self::assertNotNull($connector->updateCommunitySettings('c1', '2@g.us', [
            'announce' => true,
            'locked' => true,
            'memberAddMode' => 'admin_add',
            'joinApproval' => 'off',
            'generalChatEnabled' => false,
            'groupCreationMode' => 'admin_only',
        ]));

        self::assertNotNull($connector->provisionCampaignNumber('c1', 'c2', '5511999999999', [
            ['type' => 'community', 'id' => '2@g.us', 'inviteUrl' => null],
        ]));
        self::assertNotNull($connector->campaignParticipantStatus('c1', 'c2', '5511999999999', 'community', '2@g.us'));
        self::assertNotNull($connector->configureWelcomeAutomations('c1', []));
        self::assertNotNull($connector->welcomeAutomationsStatus('c1'));

        self::assertNotNull($connector->scheduleCommunityBroadcast('c1', ['2@g.us'], 'Msg', null, '2026-12-01T12:00:00Z'));
        self::assertNotNull($connector->scheduleCommunityPoll('c1', ['2@g.us'], 'Pergunta?', ['Sim', 'Não'], 1, '2026-12-01T12:00:00Z'));
        self::assertNotNull($connector->rescheduleCommunityBroadcast('c1', 'job-1', '2026-12-02T12:00:00Z'));
        self::assertNotNull($connector->editScheduledCommunityBroadcast(
            'c1',
            'job-1',
            'edit-op-1',
            1,
            '2026-12-02T12:00:00Z',
            'Edited',
            false,
            ['2@g.us'],
            [['communityId' => '2@g.us', 'connectionId' => 'c1']],
            ['kind' => 'text'],
            'rev-1',
        ));
        self::assertNotNull($connector->cancelCommunityBroadcast('c1', 'job-1'));
        self::assertNotNull($connector->queueCommunityBroadcast('c1', ['2@g.us'], 'Agora'));
        self::assertNotNull($connector->queueCommunityPoll('c1', ['2@g.us'], 'Enquete?', ['A', 'B'], 1));
        self::assertNotNull($connector->sendContactBroadcast('c1', ['5511999999999', '5511999999999'], 'Olá', 'op-direct-1'));
        self::assertNotNull($connector->sendDirectMessage('c1', '5511999999999', 'Legenda', '/tmp/f.jpg', 'image', 'f.jpg', 'op-dm-1'));
        self::assertNotNull($connector->directSendOperationStatus('c1', 'op-dm-1234'));
        self::assertNotNull($connector->queueContactBroadcast('c1', ['5511999999999'], 'Fila', 'op-q-1234'));
        self::assertNotNull($connector->queueBlacklistEnforcement(['c1'], '5511999999999@s.whatsapp.net', 'op-bl-1'));
        self::assertNotNull($connector->blacklistEnforcementStatus('op-bl-1'));
        self::assertNotNull($connector->broadcastStatus('c1', 'job-1'));
        self::assertNotNull($connector->communityModelUpdateStatus('c1', 'job-m-1'));
        self::assertNotNull($connector->revokeMessages('c1', [['chatId' => '2@g.us', 'messageId' => 'm-1']]));
        self::assertNotNull($connector->broadcastOperationStatus('c1', 'op-bc-1234'));
        self::assertNotNull($connector->scheduleCommunityModelUpdate('c1', [['communityId' => '2@g.us', 'communityName' => 'C']], 'Desc', null, '2026-12-03T00:00:00Z'));
        self::assertNotNull($connector->communityModelOperationStatus('c1', 'op-model-1'));
        self::assertNotNull($connector->rescheduleCommunityModelUpdate('c1', 'job-m-1', '2026-12-04T00:00:00Z'));
        self::assertNotNull($connector->cancelCommunityModelUpdate('c1', 'job-m-1'));
    }

    public function testDomainGuardsAndValidationFencesRejectUnsafeCalls(): void
    {
        $blockingGuard = new class () implements CommunityPermissionGuardInterface {
            public function hasBlockingJid(string $communityId): bool
            {
                return $communityId === 'blocked@g.us';
            }
        };

        $connector = $this->makeConnector(permissionGuard: $blockingGuard, welcomeGate: null);

        try {
            $connector->updateCommunitySettings('c1', 'blocked@g.us', [
                'announce' => true,
                'locked' => true,
                'memberAddMode' => 'admin_add',
                'joinApproval' => 'off',
                'generalChatEnabled' => false,
                'groupCreationMode' => 'admin_only',
            ]);
            self::fail('Expected blocking permission guard to throw DomainException.');
        } catch (DomainException $exception) {
            self::assertSame('Permissões desta comunidade aguardam confirmação de uma operação MCP.', $exception->getMessage());
        }

        try {
            $connector->sendCommunityBroadcast('c1', ['2@g.us'], 'Legacy');
            self::fail('Expected legacy stateless community broadcast to be forbidden.');
        } catch (LogicException $exception) {
            self::assertStringContainsString('queueCommunityBroadcast', $exception->getMessage());
        }

        try {
            $connector->configureWelcomeAutomations('c1', []);
            self::fail('Expected missing welcome gate to fail closed.');
        } catch (LogicException $exception) {
            self::assertStringContainsString('WelcomeConfigurationGateInterface', $exception->getMessage());
        }

        try {
            $connector->editScheduledCommunityBroadcast('c1', 'job-1', 'op-1', 1, '2026-12-01T00:00:00Z', 'M', false, ['2@g.us'], null);
            self::fail('Expected mismatched communityIds/routes to throw InvalidArgumentException.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Destinos e rotas devem ser alterados juntos.', $exception->getMessage());
        }

        try {
            $connector->directSendOperationStatus('c1', 'short');
            self::fail('Expected short operationId to throw InvalidArgumentException.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Identificador de operação inválido.', $exception->getMessage());
        }

        $this->expectException(InvalidArgumentException::class);
        $connector->broadcastOperationStatus('c1', 'bad id!');
    }
}
