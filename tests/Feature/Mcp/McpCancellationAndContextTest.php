<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Domain\Automations\AutomationWebhookFiles;
use App\Domain\Mcp\McpAuthorizationRepository;
use App\Domain\Mcp\McpScheduleCancellation;
use App\Domain\Mcp\McpScopes;
use App\Domain\Mcp\McpTokenContext;
use App\Support\LegacyDb;
use DomainException;
use Illuminate\Support\Facades\DB;
use Tests\Support\CampaignFixtures;
use Tests\Support\TruncatesDatabase;
use Tests\TestCase;

/**
 * Contexto do token MCP, reconciliação de cancelamentos de agendamento (antes McpScheduleCancellation) e as partes dos
 * arquivos de webhook que não dependem de upload.
 */
final class McpCancellationAndContextTest extends TestCase
{
    use CampaignFixtures;
    use TruncatesDatabase;

    /** @return array{0: array<string, mixed>, 1: int, 2: McpAuthorizationRepository} */
    private function grant(): array
    {
        $workspace = $this->campaignWorkspace('mcp-cancelamento');
        $userId = (int) $workspace['owner']->id;
        DB::table('users')->where('id', $userId)->update(['email_verified_at' => now()]);
        $authorizations = new McpAuthorizationRepository(LegacyDb::connection());
        $grant = $authorizations->create($userId, 'https://cliente.example/mcp', 'Cliente', [$workspace['client']], [McpScopes::READ_CAMPAIGNS, McpScopes::READ_SCHEDULES]);

        return [$workspace, $grant, $authorizations];
    }

    public function testTokenContextLimitsClientsAndScopes(): void
    {
        [$workspace, $grant, $authorizations] = $this->grant();
        $userId = (int) $workspace['owner']->id;

        $context = new McpTokenContext($userId, $grant, $authorizations, [McpScopes::READ_CAMPAIGNS], 'cliente-oauth');
        self::assertSame($userId, $context->userId());
        self::assertSame($grant, $context->authorizationId());
        self::assertSame('cliente-oauth', $context->oauthClientId());
        self::assertTrue($context->hasScope(McpScopes::READ_CAMPAIGNS));
        self::assertFalse($context->hasScope(McpScopes::READ_SCHEDULES), 'O token não traz este escopo, mesmo que a autorização traga.');
        self::assertSame([$workspace['client']], $context->clientIds(McpScopes::READ_CAMPAIGNS));
        $context->requireClient($workspace['client'], McpScopes::READ_CAMPAIGNS);

        foreach ([
            fn () => $context->requireClient($workspace['foreignClient'], McpScopes::READ_CAMPAIGNS),
            fn () => $context->clientIds(McpScopes::READ_SCHEDULES),
            fn () => (new McpTokenContext($userId, $grant + 999, $authorizations))->clientIds(McpScopes::READ_CAMPAIGNS),
        ] as $index => $call) {
            try {
                $call();
                self::fail('Acesso indevido aceito no caso ' . $index . '.');
            } catch (DomainException) {
                $this->addToAssertionCount(1);
            }
        }
        self::assertTrue($authorizations->revoke($grant, $userId));
        self::assertFalse($context->hasScope(McpScopes::READ_CAMPAIGNS));
    }

    public function testCancellationIsConfirmedOnlyByTheConnectorState(): void
    {
        [$workspace, $grant] = $this->grant();
        $userId = (int) $workspace['owner']->id;
        ['campaign' => $campaignId] = $this->activeCommunityCampaign($workspace);
        $cancellations = app(McpScheduleCancellation::class);
        $job = '11111111-1111-4111-8111-111111111111';

        self::assertTrue($cancellations->dispatchAllowed('broadcast', self::PRIMARY_CONNECTION, $job));
        self::assertFalse($cancellations->dispatchAllowed('outro', self::PRIMARY_CONNECTION, $job));
        self::assertFalse($cancellations->hasBlockingIntent(self::PRIMARY_CONNECTION, $job));
        self::assertSame([], $cancellations->pending());
        self::assertFalse($cancellations->byApproval('inexistente'));

        $insert = static function (string $approval) use ($grant, $userId, $workspace, $campaignId, $job): void {
            DB::table('mcp_schedule_cancellations')->insert([
                'approval_id' => $approval, 'authorization_id' => $grant, 'user_id' => $userId, 'client_id' => $workspace['client'],
                'campaign_id' => $campaignId, 'schedule_type' => 'broadcast', 'schedule_id' => crc32($approval), 'connection_id' => self::PRIMARY_CONNECTION,
                'connector_job_id' => substr($job, 0, 34) . $approval, 'expected_scheduled_for' => now()->addDay(), 'status' => 'pending',
            ]);
        };

        // O conector confirma o cancelamento depois do DELETE.
        $insert('a1');
        self::assertFalse($cancellations->dispatchAllowed('broadcast', self::PRIMARY_CONNECTION, substr($job, 0, 34) . 'a1'), 'Um cancelamento pendente precisa barrar o envio.');
        self::assertCount(1, $cancellations->pending());
        $states = ['scheduled', 'cancelled'];
        $result = $cancellations->reconcile('a1', static fn (): array => ['cancelled' => true], static function () use (&$states): array {
            return ['status' => array_shift($states)];
        });
        self::assertSame('cancelled', $result['status']);
        self::assertSame(['status' => 'cancelled', 'connector_status' => 'cancelled'], $cancellations->reconcile('a1', static fn () => null, static fn () => null));

        // O envio começou antes: o cancelamento é recusado.
        $insert('a2');
        $refused = $cancellations->reconcile('a2', static fn () => null, static fn (): array => ['status' => 'sending']);
        self::assertSame('not_cancelled', $refused['status']);
        self::assertSame('not_cancelled', $cancellations->reconcile('a2', static fn () => null, static fn () => null)['status']);

        // Sem resposta do conector, o cancelamento continua pendente (nunca é tido como feito).
        $insert('a3');
        $unknown = $cancellations->reconcile('a3', static fn () => null, static fn () => null);
        self::assertSame('pending_confirmation', $unknown['status']);

        $this->expectException(DomainException::class);
        $cancellations->reconcile('inexistente', static fn () => null, static fn () => null);
    }

    public function testWebhookFilesLookupsWithoutUploads(): void
    {
        $files = app(AutomationWebhookFiles::class);

        self::assertFalse($files->findOwned(999999, 1));
        self::assertSame([], $files->storageKeysForAutomation(999999, 1));
        $files->unlinkStorageKeys([]);
        self::assertSame(0, $files->purgeExpired(gmdate('Y-m-d H:i:s')));
        self::assertNull($files->absolutePath('../fora/do/armazenamento'));
        self::assertSame([], $files->stage([], 1, 1));
    }
}
