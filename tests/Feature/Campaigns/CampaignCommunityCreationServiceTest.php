<?php

declare(strict_types=1);

namespace Tests\Feature\Campaigns;

use App\Domain\Campaigns\CampaignCommunityCreationService;
use InvalidArgumentException;
use RuntimeException;
use Tests\Support\TruncatesDatabase;
use Tests\TestCase;

/**
 * Porte de tests/campaign_community_creation_service_smoke.php do original.
 */
final class CampaignCommunityCreationServiceTest extends TestCase
{
    use TruncatesDatabase;

    public function testOriginalScenario(): void
    {
        $key = str_repeat('a', 32);
        $payload = ['creationKey' => $key, 'communityName' => 'Teste'];
        $posts = 0;
        $gets = 0;
        $immediate = new CampaignCommunityCreationService(
            static function () use (&$posts): array {
                $posts++;
                return ['status' => 'created', 'communityId' => '12345678@g.us'];
            },
            static function () use (&$gets): ?array {
                $gets++;
                return null;
            },
        );
        if ($immediate->createAndConfirm('test', $payload)['communityId'] !== '12345678@g.us' || $posts !== 1 || $gets !== 0) {
            throw new RuntimeException('Confirmação imediata não foi preservada.');
        }
        $lostResponse = new CampaignCommunityCreationService(
            static function () use (&$posts): ?array {
                $posts++;
                throw new RuntimeException('Resposta perdida');
            },
            static function () use (&$gets): array {
                $gets++;
                return ['status' => 'created', 'communityId' => '87654321@g.us'];
            },
        );
        if ($lostResponse->createAndConfirm('test', $payload)['communityId'] !== '87654321@g.us' || $posts !== 2 || $gets !== 1) {
            throw new RuntimeException('GET não reconciliou uma criação confirmada.');
        }
        $partial = new CampaignCommunityCreationService(
            static function () use (&$posts): ?array {
                $posts++;
                return ['status' => 'external_created', 'communityId' => null];
            },
            static function () use (&$gets): array {
                $gets++;
                return ['status' => 'external_created', 'externalCommunityId' => '23456789@g.us'];
            },
        );
        $pending = $partial->createAndConfirm('test', $payload);
        if ($pending['status'] !== 'pending_confirmation' || $pending['communityId'] !== null
            || $pending['externalCommunityId'] !== '23456789@g.us' || $posts !== 3 || $gets !== 2) {
            throw new RuntimeException('Criação parcialmente configurada foi apresentada como concluída.');
        }
        $unknown = new CampaignCommunityCreationService(
            static function () use (&$posts): ?array {
                $posts++;
                return null;
            },
            static function () use (&$gets): ?array {
                $gets++;
                throw new RuntimeException('GET indisponível');
            },
        );
        if ($unknown->createAndConfirm('test', $payload)['status'] !== 'pending_confirmation' || $posts !== 4 || $gets !== 3) {
            throw new RuntimeException('Resultado incerto não permaneceu pendente.');
        }
        if ($lostResponse->inspectCreation('test', $key)['communityId'] !== '87654321@g.us'
            || $partial->inspectCreation('test', $key)['status'] !== 'pending_confirmation'
            || $posts !== 4 || $gets !== 5) {
            throw new RuntimeException('Consulta de criação repetiu o POST ou confirmou uma criação parcial.');
        }
        try {
            $unknown->createAndConfirm('test', ['creationKey' => 'invalid']);
            throw new RuntimeException('Chave inválida aceita.');
        } catch (InvalidArgumentException) {
        }
        // Cada etapa acima lança RuntimeException se o comportamento do original não se mantiver.
        $this->addToAssertionCount(1);
    }
}
