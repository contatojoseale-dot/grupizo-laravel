<?php

declare(strict_types=1);

namespace Tests\Feature\Campaigns;

use App\Domain\Campaigns\CampaignCommunityConfigurationWorkflow;
use DomainException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\Support\CampaignFixtures;
use Tests\Support\TruncatesDatabase;
use Tests\TestCase;

/**
 * Configuração das Comunidades de uma campanha pelo painel (antes CampaignCommunityConfigurationWorkflow): validação,
 * leitura das permissões atuais, preparo, envio da intenção e acompanhamento, com o conector simulado por closures.
 */
final class CampaignCommunityConfigurationTest extends TestCase
{
    use CampaignFixtures;
    use TruncatesDatabase;

    private const SETTINGS = [
        'announce' => true, 'locked' => true, 'generalChatEnabled' => false,
        'memberAddMode' => 'admin_add', 'joinApproval' => 'off', 'groupCreationMode' => 'admins',
    ];

    public function testSettingsAreValidated(): void
    {
        $workflow = app(CampaignCommunityConfigurationWorkflow::class);
        self::assertEquals(self::SETTINGS, $workflow->settings(self::SETTINGS));
        self::assertSame($workflow->hash(['b' => 1, 'a' => 2]), $workflow->hash(['a' => 2, 'b' => 1]));
        foreach ([['announce' => false] + self::SETTINGS, ['memberAddMode' => 'todos'] + self::SETTINGS, array_slice(self::SETTINGS, 0, 5)] as $invalid) {
            try {
                $workflow->settings($invalid);
                self::fail('Configuração inválida aceita.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testPanelConfigurationIsPreparedSubmittedAndObserved(): void
    {
        $workspace = $this->campaignWorkspace('configuracao');
        $userId = (int) $workspace['owner']->id;
        ['campaign' => $campaignId] = $this->activeCommunityCampaign($workspace);
        DB::table('campaigns')->where('id', $campaignId)->update(['community_settings' => json_encode(self::SETTINGS)]);
        $workflow = app(CampaignCommunityConfigurationWorkflow::class);

        $snapshot = $workflow->snapshot($campaignId, $userId);
        self::assertSame(self::PRIMARY_CONNECTION, $snapshot['connection_id']);
        self::assertCount(1, $snapshot['targets']);

        $state = ['announce' => true, 'locked' => false, 'memberAddMode' => 'all_member_add', 'joinApproval' => 'off', 'groupCreationMode' => 'anyone'];
        $read = static fn (array $target): array => ['entityId' => $target['entity_jid'], 'state' => $state, 'operation' => ['stale' => false]];
        $prepared = $workflow->prepare($campaignId, $userId, 500, self::SETTINGS, $read);
        self::assertSame(500, $prepared['capacity']);
        self::assertCount(1, $prepared['targets']);

        try {
            $workflow->prepare($campaignId, $userId, 0, self::SETTINGS, $read);
            self::fail('Capacidade zero aceita.');
        } catch (InvalidArgumentException) {
        }
        try {
            $workflow->prepare($campaignId, $userId, 500, self::SETTINGS, static fn (): ?array => null);
            self::fail('Permissões não observadas foram aceitas.');
        } catch (DomainException) {
        }

        $operationId = str_repeat('c', 48);
        $submitted = $workflow->submit($userId, $prepared, $operationId);
        self::assertNotEmpty($submitted);
        self::assertIsArray($workflow->row($operationId));
        self::assertNotEmpty($workflow->result($operationId));
        self::assertIsArray($workflow->pendingForUser($campaignId, $userId));
        self::assertNotEmpty($workflow->pending());
        self::assertFalse($workflow->dispatchAllowed(self::PRIMARY_CONNECTION, 'alvo-inexistente'));
        self::assertTrue($workflow->hasBlockingJid(self::COMMUNITY_JID));

        // Uma segunda configuração não pode começar enquanto a primeira está em andamento.
        try {
            $workflow->submit($userId, $prepared, str_repeat('d', 48));
            self::fail('Configuração concorrente aceita.');
        } catch (DomainException) {
        }

        $observed = $workflow->observe($operationId, $read, static fn (): ?array => null, static fn (): ?array => null);
        self::assertNotEmpty($observed);
    }
}
