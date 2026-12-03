<?php

declare(strict_types=1);

namespace Tests\Feature\Campaigns;

use App\Domain\Campaigns\CampaignWelcomeService;
use LogicException;
use Tests\Support\TruncatesDatabase;
use Tests\TestCase;

/**
 * Porte de tests/campaign_welcome_service_smoke.php do original.
 */
final class CampaignWelcomeServiceTest extends TestCase
{
    use TruncatesDatabase;

    public function testOriginalScenario(): void
    {
        $expectLogicException = static function (callable $callback, string $expectedMessage, string $message): void {
            try {
                $callback();
            } catch (LogicException $exception) {
                self::assertTrue($exception->getMessage() === $expectedMessage, $message . ' (mensagem inesperada)');
                return;
            }
            self::assertTrue(false, $message);
        };

        $calls = [];
        $updatedArguments = [];
        $connectorPayloads = [];
        $audits = [];
        $effectiveAutomations = [['campaignId' => 10, 'connectionId' => 'connection-test']];
        $service = new CampaignWelcomeService(
            function (...$arguments) use (&$calls, &$updatedArguments): bool {
                $calls[] = 'update';
                $updatedArguments[] = $arguments;
                return true;
            },
            function (int $campaignId, int $userId) use (&$calls): array {
                $calls[] = 'find';
                return ['id' => $campaignId, 'user_id' => $userId, 'whatsapp_connection_id' => 'connection-test'];
            },
            function (int $campaignId, int $userId) use (&$calls): array {
                $calls[] = 'instances';
                return [['id' => 30, 'campaign_id' => $campaignId, 'user_id' => $userId]];
            },
            function (string $connectionId) use (&$calls, &$effectiveAutomations): array {
                $calls[] = 'automations';
                return $effectiveAutomations;
            },
            function (string $connectionId, array $automations) use (&$calls, &$connectorPayloads): array {
                $calls[] = 'connector';
                $connectorPayloads[] = [$connectionId, $automations];
                return ['configured' => count($automations)];
            },
            function (string $action, int $userId, array $metadata) use (&$calls, &$audits): bool {
                $calls[] = 'audit';
                $audits[] = [$action, $userId, $metadata];
                return true;
            },
        );

        $service->updateAutomation(10, 20, 'Privada', 'Lotação', '/stored/private.webp', '/stored/full.webp', true, true, true);
        self::assertTrue($calls === ['update', 'find', 'instances', 'automations', 'connector', 'audit'], 'A ordem original de persistência, sincronização e auditoria mudou.');
        self::assertTrue($updatedArguments[0] === [10, 20, 'Privada', 'Lotação', '/stored/private.webp', '/stored/full.webp', true, true, true], 'Textos, imagens ou opções mudaram antes da persistência.');
        self::assertTrue($connectorPayloads === [['connection-test', [['campaignId' => 10, 'connectionId' => 'connection-test']]]], 'O contrato enviado ao conector mudou.');
        self::assertTrue($audits === [['campaign_welcome_automation_updated', 20, ['private' => true, 'on_full' => true]]], 'A auditoria de sucesso mudou.');

        $calls = [];
        $updatedArguments = [];
        $connectorPayloads = [];
        $audits = [];
        $effectiveAutomations = [];
        $service->updateAutomation(10, 20, '', '', '/stored/private.webp', '/stored/full.webp', false, false, true);
        self::assertTrue($calls === ['update', 'find', 'instances', 'automations', 'connector', 'audit'], 'A desativação deixou de sincronizar o conector.');
        self::assertTrue($connectorPayloads === [['connection-test', []]], 'A desativação não enviou a lista efetiva vazia ao conector.');
        self::assertTrue($updatedArguments[0][6] === false && $updatedArguments[0][7] === false && $updatedArguments[0][8] === true, 'Os sinalizadores de desativação foram alterados.');
        self::assertTrue($updatedArguments[0][4] === '/stored/private.webp' && $updatedArguments[0][5] === '/stored/full.webp', 'As imagens existentes não foram preservadas.');

        $failureCalls = [];
        $failureAudits = [];
        $failingService = new CampaignWelcomeService(
            function () use (&$failureCalls): bool {
                $failureCalls[] = 'update';
                return true;
            },
            function () use (&$failureCalls): array {
                $failureCalls[] = 'find';
                return ['whatsapp_connection_id' => 'connection-test'];
            },
            function () use (&$failureCalls): array {
                $failureCalls[] = 'instances';
                return [['id' => 1]];
            },
            function () use (&$failureCalls): array {
                $failureCalls[] = 'automations';
                return [['campaignId' => 10]];
            },
            function () use (&$failureCalls): ?array {
                $failureCalls[] = 'connector';
                return null;
            },
            function (...$arguments) use (&$failureCalls, &$failureAudits): bool {
                $failureCalls[] = 'audit';
                $failureAudits[] = $arguments;
                return true;
            },
        );
        $expectLogicException(
            static fn (): mixed => $failingService->updateAutomation(10, 20, 'Privada', 'Lotação', null, null, true, true, false),
            __('campaigns.detail.feedback.nao_foi_possivel_ativar_a_automacao_de_boas_vindas_no_conect'),
            'A falha do conector não foi propagada.',
        );
        self::assertTrue($failureCalls === ['update', 'find', 'instances', 'automations', 'connector'], 'A falha parcial mudou a ordem ou duplicou operações.');
        self::assertTrue($failureAudits === [], 'Uma falha do conector foi auditada como sucesso.');

        $noDestinationCalls = [];
        $noDestinationService = new CampaignWelcomeService(
            function () use (&$noDestinationCalls): bool {
                $noDestinationCalls[] = 'update';
                return true;
            },
            function () use (&$noDestinationCalls): array {
                $noDestinationCalls[] = 'find';
                return ['whatsapp_connection_id' => 'connection-test'];
            },
            function () use (&$noDestinationCalls): array {
                $noDestinationCalls[] = 'instances';
                return [];
            },
            function () use (&$noDestinationCalls): array {
                $noDestinationCalls[] = 'automations';
                return [];
            },
            function () use (&$noDestinationCalls): array {
                $noDestinationCalls[] = 'connector';
                return [];
            },
            function () use (&$noDestinationCalls): bool {
                $noDestinationCalls[] = 'audit';
                return true;
            },
        );
        $noDestinationService->updateAutomation(10, 20, 'Privada', '', null, null, true, false, false);
        self::assertTrue($noDestinationCalls === ['update', 'find', 'instances', 'audit'], 'O conector foi chamado sem comunidades, ou a auditoria deixou de ocorrer.');

        $deniedCalls = [];
        $deniedService = new CampaignWelcomeService(
            function (int $campaignId, int $userId) use (&$deniedCalls): bool {
                $deniedCalls[] = ['update', $campaignId, $userId];
                return false;
            },
            function () use (&$deniedCalls): false {
                $deniedCalls[] = ['find'];
                return false;
            },
            function (): array {
                return [];
            },
            function (): array {
                return [];
            },
            function (): array {
                return [];
            },
            function (): bool {
                return true;
            },
        );
        $expectLogicException(
            static fn (): mixed => $deniedService->updateAutomation(10, 999, 'Privada', '', null, null, true, false, false),
            __('campaigns.detail.feedback.nao_foi_possivel_atualizar_a_automacao_de_boas_vindas'),
            'A falha de permissão/persistência não foi preservada.',
        );
        self::assertTrue($deniedCalls === [['update', 10, 999]], 'Uma falha de escopo executou operações posteriores.');

        $statusWrites = 0;
        $desiredRules = [[
            'campaignId' => 10, 'privateMessage' => ' Boas-vindas ', 'fullMessage' => '',
            'privateImagePath' => null, 'fullImagePath' => null, 'sendPrivate' => true,
            'sendOnFull' => false, 'disableFullReplies' => false, 'capacity' => 200,
            'communityIds' => ['12345678@g.us'],
        ]];
        $remoteRules = [[...$desiredRules[0], 'privateMessage' => 'Boas-vindas']];
        $statusService = new CampaignWelcomeService(
            static fn (): bool => true,
            static fn (): array => [],
            static fn (): array => [],
            static fn (): array => $desiredRules,
            static function () use (&$statusWrites): array {
                $statusWrites++;
                return [];
            },
            static fn (): bool => true,
            static function () use (&$remoteRules): array {
                return ['automations' => $remoteRules];
            },
        );
        self::assertTrue(
            $statusService->isConnectionSynchronized('connection-test') && $statusWrites === 0,
            'Consulta de sincronização modificou o conector ou ignorou normalização de texto.'
        );
        $remoteRules = [];
        self::assertTrue(
            !$statusService->isConnectionSynchronized('connection-test') && $statusWrites === 0,
            'Consulta aceitou configuração remota divergente.'
        );

        $gate = new \App\Domain\Campaigns\WelcomeConfigurationGate();
        $phpRootRule = [[...$desiredRules[0], 'privateImagePath' => '/var/www/grupizo/storage/app/managed-media/campaign-message-uploads/abc.jpg']];
        $nodeRootRule = [[...$desiredRules[0], 'privateImagePath' => '/app/storage/app/managed-media/campaign-message-uploads/abc.jpg']];
        self::assertSame($gate->fingerprint($phpRootRule), $gate->fingerprint($nodeRootRule));
    }
}
