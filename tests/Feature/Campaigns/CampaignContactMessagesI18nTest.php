<?php

declare(strict_types=1);

namespace Tests\Feature\Campaigns;

use App\Domain\Clients\ClientContext;
use App\Domain\Contacts\ContactRepository;
use LogicException;
use Tests\Support\CampaignFixtures;
use Tests\Support\TruncatesDatabase;
use Tests\TestCase;

/**
 * Garante que as mensagens de validação de Campanhas em ContactRepository seguem o idioma ativo do usuário.
 */
final class CampaignContactMessagesI18nTest extends TestCase
{
    use CampaignFixtures;
    use TruncatesDatabase;

    public function testCampaignContactValidationMessagesFollowActiveLocale(): void
    {
        $workspace = $this->campaignWorkspace();
        $userId = (int) $workspace['owner']->id;
        $clientId = $workspace['client'];
        ['campaign' => $campaignId, 'instance' => $instanceId] = $this->activeCommunityCampaign($workspace);
        $contacts = app(ContactRepository::class);

        $cases = [
            'pt_BR' => [
                'not_found' => 'Campanha não encontrada.',
                'tag' => 'A tag selecionada não pertence a este cliente.',
                'required' => 'Selecione ao menos uma Comunidade para monitorar.',
                'not_owned' => 'Uma das Comunidades selecionadas não pertence à campanha.',
                'participant' => 'Participante não disponível para esta campanha.',
            ],
            'en_US' => [
                'not_found' => 'Campaign not found.',
                'tag' => 'The selected tag does not belong to this client.',
                'required' => 'Select at least one Community to monitor.',
                'not_owned' => 'One of the selected Communities does not belong to this campaign.',
                'participant' => 'Participant is not available for this campaign.',
            ],
            'es_ES' => [
                'not_found' => 'No se ha encontrado la campaña.',
                'tag' => 'La etiqueta seleccionada no pertenece a este cliente.',
                'required' => 'Selecciona al menos una Comunidad para supervisar.',
                'not_owned' => 'Una de las Comunidades seleccionadas no pertenece a la campaña.',
                'participant' => 'Participante no disponible para esta campaña.',
            ],
        ];

        $previousLocale = app()->getLocale();
        try {
            foreach ($cases as $locale => $expected) {
                app()->setLocale($locale);

                $this->assertLogicExceptionMessage(
                    $expected['not_found'],
                    static fn () => $contacts->saveCampaignConfiguration(999999, $userId, true, 'all', null, []),
                );
                $this->assertLogicExceptionMessage(
                    $expected['tag'],
                    static fn () => $contacts->saveCampaignConfiguration($campaignId, $userId, true, 'all', 999999, []),
                );
                $this->assertLogicExceptionMessage(
                    $expected['required'],
                    static fn () => $contacts->saveCampaignConfiguration($campaignId, $userId, true, 'selected', null, []),
                );
                $this->assertLogicExceptionMessage(
                    $expected['not_owned'],
                    static fn () => $contacts->saveCampaignConfiguration($campaignId, $userId, true, 'selected', null, [999999]),
                );
                $this->assertLogicExceptionMessage(
                    $expected['tag'],
                    static fn () => $contacts->synchronizeCampaign(
                        ['id' => $campaignId, 'client_id' => $clientId, 'user_id' => $userId, 'name' => 'Campanha'],
                        [],
                        999999,
                    ),
                );
                $this->assertLogicExceptionMessage(
                    $expected['participant'],
                    static fn () => $contacts->ensureEngagementContact($clientId, $userId, $campaignId, $instanceId, '123', 'Teste'),
                );
            }
        } finally {
            app()->setLocale($previousLocale);
        }
    }

    public function testCampaignScreenShowsTranslatedContactConfigurationErrorInEnglishAndSpanish(): void
    {
        $workspace = $this->campaignWorkspace();
        ['campaign' => $campaignId] = $this->activeCommunityCampaign($workspace);

        foreach (['en-US' => 'Select at least one Community to monitor.', 'es-ES' => 'Selecciona al menos una Comunidad para supervisar.'] as $locale => $expected) {
            $workspace['owner']->forceFill(['locale' => $locale])->save();

            $this->actingAs($workspace['owner'])
                ->withSession([ClientContext::SESSION_KEY => $workspace['client']])
                ->post('/campaign?campaign=' . $campaignId, [
                    'action' => 'save_campaign_contact_configuration',
                    'automatic_capture' => '1',
                    'monitor_mode' => 'selected',
                ])
                ->assertRedirect()
                ->assertSessionHasErrors(['action' => $expected]);
        }
    }

    /** @param callable(): mixed $callback */
    private function assertLogicExceptionMessage(string $expected, callable $callback): void
    {
        try {
            $callback();
            self::fail('Era esperado LogicException com a mensagem: ' . $expected);
        } catch (LogicException $exception) {
            self::assertSame($expected, $exception->getMessage());
        }
    }
}
