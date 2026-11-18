<?php

declare(strict_types=1);

namespace Tests\Feature\Campaigns;

use App\Domain\Campaigns\CampaignCommunityImportService;
use RuntimeException;
use Tests\Support\TruncatesDatabase;
use Tests\TestCase;

/**
 * Porte de tests/campaign_community_import_service_smoke.php do original.
 */
final class CampaignCommunityImportServiceTest extends TestCase
{
    use TruncatesDatabase;

    public function testOriginalScenario(): void
    {
        $reserved = ['community_id' => '12345678@g.us'];
        $updates = 0;
        $invites = 0;
        $complete = new CampaignCommunityImportService(
            static function () use (&$updates): array {
                $updates++;
                return ['communityId' => '12345678@g.us', 'warnings' => []];
            },
            static function () use (&$invites): array {
                $invites++;
                return ['inviteUrl' => 'https://chat.whatsapp.com/Abcdefgh123'];
            },
        );
        if ($complete->confirmRemoteSteps($reserved)['inviteUrl'] !== 'https://chat.whatsapp.com/Abcdefgh123'
            || $updates !== 1 || $invites !== 1) {
            throw new RuntimeException('A importação integral não foi confirmada.');
        }

        foreach ([null, ['communityId' => '99999999@g.us'],
            ['communityId' => '12345678@g.us', 'warnings' => ['picture_failed']]] as $reply) {
            $partial = new CampaignCommunityImportService(
                static function () use (&$updates, $reply): ?array {
                    $updates++;
                    return $reply;
                },
                static function () use (&$invites): array {
                    $invites++;
                    return ['inviteUrl' => 'https://chat.whatsapp.com/Abcdefgh123'];
                },
            );
            try {
                $partial->confirmRemoteSteps($reserved);
                throw new RuntimeException('Uma resposta parcial foi tratada como importação concluída.');
            } catch (RuntimeException $error) {
                if ($error->getMessage() === 'Uma resposta parcial foi tratada como importação concluída.') {
                    throw $error;
                }
            }
        }
        if ($invites !== 1) {
            throw new RuntimeException('Uma resposta parcial não pode iniciar a próxima etapa.');
        }

        $missingInvite = new CampaignCommunityImportService(
            static fn (): array => ['communityId' => '12345678@g.us', 'warnings' => []],
            static fn (): ?array => null,
        );
        try {
            $missingInvite->confirmRemoteSteps($reserved);
            throw new RuntimeException('Um convite ausente foi aceito.');
        } catch (RuntimeException $error) {
            if ($error->getMessage() === 'Um convite ausente foi aceito.') {
                throw $error;
            }
        }

        $durableReserved = $reserved + ['creation_key' => str_repeat('a', 32)];
        $durableUpdates = 0;
        $durableStatus = 0;
        $durableInvites = 0;
        $lostResponse = new CampaignCommunityImportService(
            static function () use (&$durableUpdates): never {
                $durableUpdates++;
                throw new RuntimeException('Resposta perdida após atualização remota.');
            },
            static function () use (&$durableInvites): array {
                $durableInvites++;
                return ['inviteUrl' => 'https://chat.whatsapp.com/Abcdefgh123'];
            },
            static function () use (&$durableStatus): array {
                $durableStatus++;
                return ['status' => 'completed', 'communityId' => '12345678@g.us', 'warnings' => []];
            },
        );
        if ($lostResponse->confirmRemoteSteps($durableReserved)['inviteUrl'] !== 'https://chat.whatsapp.com/Abcdefgh123'
            || $durableUpdates !== 1 || $durableStatus !== 1 || $durableInvites !== 1) {
            throw new RuntimeException('Resposta perdida não foi reconciliada por consulta de estado.');
        }

        $uncertainStatus = new CampaignCommunityImportService(
            static fn (): array => ['status' => 'uncertain', 'communityId' => '12345678@g.us'],
            static function () use (&$durableInvites): array {
                $durableInvites++;
                return ['inviteUrl' => 'https://chat.whatsapp.com/Abcdefgh123'];
            },
            static fn (): array => ['status' => 'uncertain', 'communityId' => '12345678@g.us'],
        );
        try {
            $uncertainStatus->confirmRemoteSteps($durableReserved);
            throw new RuntimeException('Resultado incerto foi aceito.');
        } catch (RuntimeException $error) {
            if ($error->getMessage() === 'Resultado incerto foi aceito.') {
                throw $error;
            }
        }
        if ($durableInvites !== 1) {
            throw new RuntimeException('Resultado incerto iniciou a etapa de convite.');
        }
        $readOnlyUpdates = 0;
        $readOnlyStatus = 0;
        $readOnly = new CampaignCommunityImportService(
            static function () use (&$readOnlyUpdates): array {
                $readOnlyUpdates++;
                throw new RuntimeException('Consulta iniciou atualização remota.');
            },
            static fn (): array => ['inviteUrl' => 'https://chat.whatsapp.com/Abcdefgh123'],
            static function () use (&$readOnlyStatus): array {
                $readOnlyStatus++;
                return ['status' => 'completed', 'communityId' => '12345678@g.us', 'warnings' => []];
            },
        );
        if ($readOnly->inspectRemoteSteps($durableReserved) !== [
            'status' => 'confirmed', 'inviteUrl' => 'https://chat.whatsapp.com/Abcdefgh123']
            || $readOnlyUpdates !== 0 || $readOnlyStatus !== 1) {
            throw new RuntimeException('Reconciliação consultiva iniciou alteração ou não confirmou convite.');
        }
        // Cada etapa acima lança RuntimeException se o comportamento do original não se mantiver.
        $this->addToAssertionCount(1);
    }
}
