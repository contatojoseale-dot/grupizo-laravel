<?php

declare(strict_types=1);

namespace Tests\Feature\Automations;

use App\Domain\Automations\AutomationEngine;
use App\Domain\Automations\AutomationEventBus;
use App\Domain\Automations\AutomationRepository;
use App\Domain\Automations\AutomationTemplates;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\CampaignFixtures;
use Tests\Support\TruncatesDatabase;
use Tests\TestCase;

/**
 * Motor de automações rodando modelos publicados a partir de eventos (antes AutomationEngine e AutomationEventBus do
 * original), com o conector do WhatsApp simulado.
 */
final class AutomationEngineRunTest extends TestCase
{
    use CampaignFixtures;
    use TruncatesDatabase;

    public function testPublishedTemplatesRunFromTheirEvents(): void
    {
        config(['grupizo.whatsapp.connector_url' => 'http://conector.test', 'grupizo.whatsapp.api_token' => str_repeat('t', 40)]);
        Http::fake(['*' => Http::response(['ok' => true, 'messageId' => 'MSG-1', 'status' => 'sent'], 200)]);
        $workspace = $this->campaignWorkspace('motor');
        $userId = (int) $workspace['owner']->id;
        $clientId = $workspace['client'];
        $repository = app(AutomationRepository::class);
        $templates = app(AutomationTemplates::class)->all();

        $ids = [];
        foreach (['welcome', 'monitor', 'blacklist', 'blank'] as $key) {
            $id = $repository->create($clientId, $userId, $templates[$key]['name'], '', $templates[$key]['workflow']);
            $repository->publish($id, $clientId, $userId);
            $repository->setActive($id, $clientId, $userId, true);
            $ids[$key] = $id;
        }

        $bus = app(AutomationEventBus::class);
        self::assertSame($clientId, $bus->clientIdForConnection(self::PRIMARY_CONNECTION));
        $joined = $repository->eventTypeForTrigger('trigger.community_member_joined');
        $bus->publish($clientId, $joined, [
            'participant_phone' => '5511988887777', 'participant_name' => 'Maria', 'community_jid' => self::COMMUNITY_JID,
            'connection_id' => self::PRIMARY_CONNECTION,
        ], 'evento-entrada-1');
        $bus->publish($clientId, $repository->eventTypeForTrigger('trigger.whatsapp_disconnected'), [
            'number_name' => 'Principal', 'connection_id' => self::PRIMARY_CONNECTION,
        ], 'evento-desconexao-1');
        $bus->publishManual($ids['blank'], $clientId, $userId, ['origem' => 'teste']);
        self::assertGreaterThan(0, DB::table('automation_executions')->count());

        $engine = app(AutomationEngine::class);
        for ($round = 0; $round < 20; $round++) {
            $execution = $engine->claimNext();
            if ($execution === null) {
                // Esperas (logic.wait) vencem no futuro; adiantar o relógio libera a continuação.
                DB::table('automation_waits')->where('status', 'pending')->update(['resume_at' => now()->subMinute()]);
                if ($engine->resumeDueWaits() === 0) {
                    break;
                }
                continue;
            }
            $engine->run($execution);
        }

        $statuses = DB::table('automation_executions')->pluck('status')->all();
        self::assertNotEmpty($statuses);
        self::assertNotContains('running', $statuses, 'Uma execução ficou presa.');
        self::assertTrue(DB::table('contacts')->where('client_id', $clientId)->exists(), 'O contato do novo membro não foi salvo.');
        self::assertNotEmpty($repository->recentExecutions($ids['welcome'], $clientId, $userId));
        self::assertSame('Olá, Maria!', $engine->resolveValue('Olá, {{contact.name}}!', ['contact' => ['name' => 'Maria']]));
        self::assertNotSame('segredo', $bus->redact('segredo', 'password'), 'Senha não foi mascarada.');
    }
}
