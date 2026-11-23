<?php

declare(strict_types=1);

namespace Tests\Feature\Automations;

use App\Domain\Automations\AutomationCatalog;
use App\Domain\Automations\AutomationRepository;
use App\Domain\Automations\AutomationWebhook;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use Tests\Support\CampaignFixtures;
use Tests\Support\TruncatesDatabase;
use Tests\TestCase;
use Throwable;

/**
 * Webhook público das automações (antes public/api/automation-webhook.php).
 */
final class AutomationWebhookTest extends TestCase
{
    use CampaignFixtures;
    use TruncatesDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(['*' => Http::response(['error' => 'indisponível'], 503)]);
        try {
            Redis::connection()->command('FLUSHDB');
        } catch (Throwable) {
            // Sem Redis o limite de taxa fica no banco, que o TruncatesDatabase já esvazia.
        }
    }

    public function testInvalidTokenIsNotFound(): void
    {
        [, $automationId] = $this->webhookAutomation();

        $this->postJson('/api/automation-webhook.php?automation=' . $automationId . '&token=errado', ['a' => 1])
            ->assertNotFound()->assertJson(['error' => 'not_found']);
    }

    public function testDraftAutomationDoesNotReceiveProductionCalls(): void
    {
        [, $automationId] = $this->webhookAutomation();

        $this->postJson($this->productionUrl($automationId), ['pedido' => 42])->assertNotFound()->assertJson(['error' => 'not_found']);
    }

    public function testTestWebhookOnlyAnswersWhileListening(): void
    {
        [$workspace, $automationId] = $this->webhookAutomation();
        $testUrl = $this->relative($this->app->make(AutomationWebhook::class)->testUrl($automationId));

        $this->postJson($testUrl, ['pedido' => 42])->assertNotFound()->assertJson(['error' => 'test_webhook_not_listening']);

        $this->app->make(AutomationRepository::class)->startWebhookTest($automationId, $workspace['client'], (int) $workspace['owner']->id);
        $this->postJson($testUrl, ['pedido' => 42, 'password' => 'segredo'], ['X-Api-Key' => 'chave-secreta'])
            ->assertStatus(202)->assertJson(['accepted' => true, 'mode' => 'test']);

        $payload = json_decode((string) DB::table('automation_executions')->where('automation_id', $automationId)->value('trigger_payload_json'), true);
        self::assertIsArray($payload);
        self::assertSame(42, $payload['body']['pedido']);
        $payload = (string) json_encode($payload);
        self::assertStringNotContainsString('segredo', $payload);
        self::assertStringNotContainsString('chave-secreta', $payload);
    }

    public function testPublishedWebhookAutomationQueuesTheEventOnce(): void
    {
        [$workspace, $automationId] = $this->webhookAutomation();
        $repository = $this->app->make(AutomationRepository::class);
        $repository->publish($automationId, $workspace['client'], (int) $workspace['owner']->id);
        $repository->setActive($automationId, $workspace['client'], (int) $workspace['owner']->id, true);

        $this->postJson($this->productionUrl($automationId), ['pedido' => 7], ['X-Idempotency-Key' => 'pedido-0000007'])
            ->assertStatus(202)->assertJson(['accepted' => true, 'mode' => 'production', 'queued' => 1]);
        $this->postJson($this->productionUrl($automationId), ['pedido' => 7], ['X-Idempotency-Key' => 'pedido-0000007'])
            ->assertStatus(202)->assertJson(['queued' => 0]);
        self::assertSame(1, DB::table('automation_executions')->where('automation_id', $automationId)->count());

        $this->call('POST', $this->productionUrl($automationId), [], [], [], ['CONTENT_TYPE' => 'application/json'], '{quebrado')
            ->assertStatus(422)->assertJson(['error' => 'invalid_json']);
    }

    /** @return array{0: array<string, mixed>, 1: int} */
    private function webhookAutomation(): array
    {
        $workspace = $this->campaignWorkspace();
        $template = $this->app->make(AutomationCatalog::class)->templates()['webhook'];
        $automationId = $this->app->make(AutomationRepository::class)->create($workspace['client'], (int) $workspace['owner']->id, 'Webhook', '', (array) $template['workflow']);

        return [$workspace, $automationId];
    }

    private function productionUrl(int $automationId): string
    {
        return $this->relative($this->app->make(AutomationWebhook::class)->productionUrl($automationId));
    }

    private function relative(string $url): string
    {
        $parts = parse_url($url);

        return ($parts['path'] ?? '') . '?' . ($parts['query'] ?? '');
    }
}
