<?php

declare(strict_types=1);

namespace Tests\Feature\Campaigns;

use App\Domain\Clients\ClientContext;
use Tests\Support\CampaignFixtures;
use Tests\Support\TruncatesDatabase;
use Tests\TestCase;

/**
 * Página própria do engajamento da campanha, que substituiu a janela da tela da campanha.
 */
final class CampaignEngagementPageTest extends TestCase
{
    use CampaignFixtures;
    use TruncatesDatabase;

    public function testGuestsAreSentToLogin(): void
    {
        $this->get(route('campaigns.engagement-page', ['campaign' => 1]))->assertRedirect(route('login'));
    }

    public function testOwnerSeesThePageWithTheEngagementEndpoints(): void
    {
        $workspace = $this->campaignWorkspace();
        $campaign = $this->activeCommunityCampaign($workspace, 'Lançamento VIP');

        $this->asOwner($workspace)->get(route('campaigns.engagement-page', ['campaign' => $campaign['campaign']]))
            ->assertOk()
            ->assertHeader('Cache-Control', 'max-age=0, no-store, private')
            ->assertSee('data-campaign-engagement', false)
            ->assertSee(route('campaigns.engagement', ['campaign' => $campaign['campaign']]), false)
            ->assertSee(route('campaigns.engagement-export', ['campaign' => $campaign['campaign']]), false)
            ->assertSee(route('campaigns.show', ['campaign' => $campaign['campaign']]), false)
            ->assertSee('Lançamento VIP')
            ->assertSee('campaign-engagement.js', false)
            ->assertDontSee('campaign-detail.js', false);
    }

    public function testCampaignOfAnotherClientIsDenied(): void
    {
        $workspace = $this->campaignWorkspace();
        $foreign = $this->activeCommunityCampaign(['client' => $workspace['foreignClient'], 'primary' => $workspace['foreignAccount']], 'Alheia');

        $this->asOwner($workspace)->get(route('campaigns.engagement-page', ['campaign' => $foreign['campaign']]))
            ->assertRedirect(route('campaigns.index'))
            ->assertSessionHasErrors('action');
        $this->asOwner($workspace)->get(route('campaigns.engagement-page', ['campaign' => 'abc']))->assertNotFound();
    }


    /**
     * @param array<string, mixed> $workspace
     */
    private function asOwner(array $workspace): self
    {
        return $this->actingAs($workspace['owner'])->withSession([ClientContext::SESSION_KEY => $workspace['client']]);
    }
}
