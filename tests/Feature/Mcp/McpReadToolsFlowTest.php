<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Domain\Campaigns\CampaignRepository;
use App\Domain\Mcp\McpAuthorizationRepository;
use App\Domain\Mcp\McpReadTools;
use App\Domain\Mcp\McpScopes;
use App\Domain\Mcp\McpTokenContext;
use App\Support\LegacyDb;
use DomainException;
use Illuminate\Support\Facades\DB;
use Mcp\Exception\ToolCallException;
use Tests\Support\CampaignFixtures;
use Tests\Support\TruncatesDatabase;
use Tests\TestCase;
use Throwable;

/**
 * Ferramentas de leitura do MCP (antes McpReadTools do original) com uma autorização de leitura completa.
 */
final class McpReadToolsFlowTest extends TestCase
{
    use CampaignFixtures;
    use TruncatesDatabase;

    public function testAccountLoadsOnlyConsentedClientsInOneQuery(): void
    {
        $workspace = $this->campaignWorkspace('mcp-account-batch');
        $userId = (int) $workspace['owner']->id;
        $secondClient = (int) DB::table('clients')->insertGetId([
            'user_id' => $userId,
            'name' => 'Segundo cliente',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('clients')->insert([
            'user_id' => $userId,
            'name' => 'Cliente sem consentimento',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $authorizations = new McpAuthorizationRepository(LegacyDb::connection());
        $grant = $authorizations->create(
            $userId,
            'https://cliente.example/mcp',
            'Cliente sintético',
            [$secondClient, $workspace['client']],
            [McpScopes::READ_ACCOUNT],
        );
        $tools = new McpReadTools(new McpTokenContext($userId, $grant, $authorizations));

        DB::enableQueryLog();
        try {
            self::assertSame(['clients' => [
                ['id' => $workspace['client'], 'name' => 'Cliente Campanhas'],
                ['id' => $secondClient, 'name' => 'Segundo cliente'],
            ]], $tools->account());
            self::assertCount(1, DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
    }

    public function testEveryReadToolAnswersForTheAuthorizedClient(): void
    {
        $workspace = $this->campaignWorkspace('mcp-leitura');
        $userId = (int) $workspace['owner']->id;
        $clientId = $workspace['client'];
        DB::table('users')->where('id', $userId)->update(['email_verified_at' => now()]);
        ['campaign' => $campaignId, 'instance' => $instanceId] = $this->activeCommunityCampaign($workspace);
        $instances = app(CampaignRepository::class)->activeCommunityInstancesForBroadcast($campaignId, $userId, [$instanceId]);
        $pollId = app(CampaignRepository::class)->createPollBroadcast($campaignId, $userId, 'Horário?', ['Manhã', 'Tarde'], 1, 'now', 'sending', null, $instances);
        $draftId = app(CampaignRepository::class)->createBroadcast($campaignId, $userId, 'Rascunho', null, 'draft', 'draft', null, $instances);

        $authorizations = new McpAuthorizationRepository(LegacyDb::connection());
        $grant = $authorizations->create($userId, 'https://cliente.example/mcp', 'Cliente de teste', [$clientId], app(McpScopes::class)->allRead());
        $tools = new McpReadTools(new McpTokenContext($userId, $grant, $authorizations));

        self::assertNotEmpty($tools->account());
        self::assertNotEmpty($tools->campaigns($clientId));
        $calls = [
            'campaignIndicators' => fn () => $tools->campaignIndicators($clientId, $campaignId),
            'campaignSettings' => fn () => $tools->campaignSettings($clientId, $campaignId),
            'campaignCommunities' => fn () => $tools->campaignCommunities($clientId, $campaignId),
            'campaignContactsSettings' => fn () => $tools->campaignContactsSettings($clientId, $campaignId),
            'campaignNumbers' => fn () => $tools->campaignNumbers($clientId, $campaignId),
            'contacts' => fn () => $tools->contacts($clientId),
            'groups' => fn () => $tools->groups($clientId),
            'connections' => fn () => $tools->connections($clientId),
            'automations' => fn () => $tools->automations($clientId),
            'reports' => fn () => $tools->reports($clientId),
            'campaignLinks' => fn () => $tools->campaignLinks($clientId),
            'campaignReports' => fn () => $tools->campaignReports($clientId, $campaignId),
            'blocklist' => fn () => $tools->blocklist(),
            'blocklistCheck' => fn () => $tools->blocklistCheck('5511999990000'),
            'polls' => fn () => $tools->polls($clientId, $campaignId),
            'pollResults' => fn () => $tools->pollResults($clientId, $campaignId, $pollId),
            'campaignEngagement' => fn () => $tools->campaignEngagement($clientId, $campaignId),
            'engagementContacts' => fn () => $tools->engagementContacts($clientId, $campaignId),
            'schedules' => fn () => $tools->schedules($clientId, $campaignId),
            'automationExecutions' => fn () => $tools->automationExecutions($clientId, 999999),
            'drafts' => fn () => $tools->drafts($clientId, $campaignId),
            'draft' => fn () => $tools->draft($clientId, $campaignId, 'broadcast', $draftId),
        ];
        foreach ($calls as $name => $call) {
            self::assertIsArray($call(), $name . ' não respondeu.');
        }

        // Pedidos fora do consentimento ou de registros inexistentes viram erro para o agente, sem vazar dados.
        foreach ([
            fn () => $tools->campaigns($workspace['foreignClient']),
            fn () => $tools->campaignSettings($clientId, 999999),
            fn () => $tools->blocklistEntry(999999),
            fn () => $tools->campaignLink($clientId, 999999),
            fn () => $tools->reportDownload($clientId, $campaignId, 999999),
            fn () => $tools->schedule($clientId, $campaignId, 'broadcast', 999999),
        ] as $index => $call) {
            try {
                $call();
                self::fail('Leitura indevida aceita no caso ' . $index . '.');
            } catch (ToolCallException|DomainException) {
                self::addToAssertionCount(1);
            } catch (Throwable $exception) {
                self::fail('Erro inesperado no caso ' . $index . ': ' . $exception::class . ' ' . $exception->getMessage());
            }
        }
    }
}
