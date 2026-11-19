<?php

declare(strict_types=1);

namespace Tests\Feature\Automations;

use App\Domain\Automations\AutomationCatalog;
use App\Domain\Automations\AutomationFolderRepository;
use App\Domain\Automations\AutomationRepository;
use App\Domain\Automations\AutomationSchedule;
use App\Domain\Automations\AutomationTemplates;
use App\Domain\Automations\AutomationWebhook;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\Support\CampaignFixtures;
use Tests\Support\TruncatesDatabase;
use Tests\TestCase;

/**
 * Ciclo de vida das automações e pastas no repositório portado (antes app/AutomationRepository.php e
 * app/AutomationFolderRepository.php), no PostgreSQL.
 */
final class AutomationRepositoryFlowTest extends TestCase
{
    use CampaignFixtures;
    use TruncatesDatabase;

    public function testAutomationLifecycleFromATemplate(): void
    {
        $workspace = $this->campaignWorkspace('automacoes');
        $userId = (int) $workspace['owner']->id;
        $clientId = $workspace['client'];
        $repository = app(AutomationRepository::class);
        $templates = app(AutomationTemplates::class)->all();
        self::assertArrayHasKey('welcome', $templates);
        self::assertNotSame([], app(AutomationCatalog::class)->nodes());
        self::assertNotSame([], app(AutomationCatalog::class)->templates());

        $automationId = $repository->create($clientId, $userId, 'Boas-vindas', 'Novo membro', $templates['blank']['workflow']);
        $automation = $repository->findOwned($automationId, $clientId, $userId);
        self::assertIsArray($automation);
        self::assertSame('Boas-vindas', $automation['name']);

        self::assertTrue($repository->saveDraft($automationId, $clientId, $userId, 'Boas-vindas editada', 'Descrição', $templates['welcome']['workflow']));
        $version = $repository->publish($automationId, $clientId, $userId);
        self::assertGreaterThan(0, $version);
        $repository->setActive($automationId, $clientId, $userId, true);
        self::assertSame('active', DB::table('automations')->where('id', $automationId)->value('status'));
        $repository->setActive($automationId, $clientId, $userId, false);

        $copy = $repository->duplicate($automationId, $clientId, $userId);
        self::assertNotSame($automationId, $copy);
        self::assertCount(2, $repository->allForClient($clientId, $userId));
        self::assertNotEmpty($repository->paginateForClient($clientId, $userId, 'editada'));
        self::assertNotEmpty($repository->summaryForClient($clientId, $userId, 'free'));
        self::assertSame([], $repository->recentExecutions($automationId, $clientId, $userId));
        self::assertSame([], $repository->recentExecutionsReadOnly($automationId, $clientId, $userId));

        $executionId = $repository->queueManualTest($copy, $clientId, $userId, ['origem' => 'teste']);
        self::assertGreaterThan(0, $executionId);
        self::assertIsArray($repository->executionOwned($executionId, $copy, $clientId, $userId));
        self::assertIsArray($repository->nodeExecutionsOwned($executionId, $clientId, $userId));
        self::assertTrue($repository->cancelExecution($executionId, $clientId, $userId));
        self::assertIsArray($repository->purgeExpiredRuntimeData(30));

        self::assertTrue($repository->delete($copy, $clientId, $userId));
        self::assertFalse($repository->findOwned($copy, $clientId, $userId));
        self::assertNotSame('', $repository->eventTypeForTrigger('trigger.community_member_joined'));
    }

    public function testNamesAndOwnershipAreValidated(): void
    {
        $workspace = $this->campaignWorkspace('automacoes-regras');
        $userId = (int) $workspace['owner']->id;
        $repository = app(AutomationRepository::class);
        $blank = app(AutomationTemplates::class)->all()['blank']['workflow'];

        foreach ([
            fn () => $repository->create($workspace['client'], $userId, '', 'Sem nome', $blank),
            fn () => $repository->create($workspace['foreignClient'], $userId, 'Cliente alheio', '', $blank),
            fn () => $repository->create($workspace['client'], $userId, 'Pasta alheia', '', $blank, 999999),
        ] as $index => $call) {
            try {
                $call();
                self::fail('Criação inválida aceita no caso ' . $index . '.');
            } catch (LogicException) {
            }
        }
        self::assertSame(0, DB::table('automations')->count());
    }

    public function testFoldersOrganizeAutomations(): void
    {
        $workspace = $this->campaignWorkspace('automacoes-pastas');
        $userId = (int) $workspace['owner']->id;
        $clientId = $workspace['client'];
        $folders = app(AutomationFolderRepository::class);
        $repository = app(AutomationRepository::class);

        $folderId = $folders->create($clientId, $userId, 'Comunidades');
        self::assertIsArray($folders->findOwned($folderId, $clientId, $userId));
        self::assertTrue($folders->rename($folderId, $clientId, $userId, 'Comunidades VIP'));
        self::assertSame('Comunidades VIP', $folders->allForClient($clientId, $userId)[0]['name'] ?? null);

        $automationId = $repository->create($clientId, $userId, 'Na pasta', '', app(AutomationTemplates::class)->all()['blank']['workflow'], $folderId);
        self::assertTrue($folders->moveAutomation($automationId, null, $clientId, $userId));
        self::assertTrue($folders->moveAutomation($automationId, $folderId, $clientId, $userId));
        self::assertTrue($folders->delete($folderId, $clientId, $userId));
        self::assertFalse($folders->findOwned($folderId, $clientId, $userId));
        self::assertIsArray($repository->findOwned($automationId, $clientId, $userId));
    }

    public function testWebhookTokensAndScheduleExpressions(): void
    {
        $webhook = app(AutomationWebhook::class);
        $token = $webhook->token(42);
        self::assertTrue($webhook->verify(42, $token));
        self::assertFalse($webhook->verify(43, $token));
        self::assertTrue($webhook->verifyTest(42, $webhook->testToken(42)));
        self::assertStringContainsString((string) 42, $webhook->url(42) . $webhook->productionUrl(42) . $webhook->testUrl(42));

        $schedule = app(AutomationSchedule::class);
        $monday = new DateTimeImmutable('2026-11-16 09:30:00', new DateTimeZone('UTC'));
        self::assertTrue($schedule->matches('30 9 * * *', $monday));
        self::assertFalse($schedule->matches('0 10 * * *', $monday));
        self::assertSame(0, $schedule->enqueueDue($monday));
    }
}
