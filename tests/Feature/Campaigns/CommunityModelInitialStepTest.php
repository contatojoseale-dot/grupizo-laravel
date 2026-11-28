<?php

declare(strict_types=1);

namespace Tests\Feature\Campaigns;

use Tests\TestCase;

/**
 * Modal "Configure o seu modelo" em campanha sem Comunidades: o atributo que marca a etapa inicial
 * precisa sair como atributo HTML literal, e não como texto escapado com aspas.
 */
final class CommunityModelInitialStepTest extends TestCase
{
    public function testTheInitialStepAttributeIsRenderedAsARealHtmlAttribute(): void
    {
        $html = $this->renderModel(hasCommunity: false);

        self::assertMatchesRegularExpression(
            '/<section class="community-model-step" data-community-model-step="1" data-community-model-initial-step="1"/',
            $html,
        );
        self::assertStringNotContainsString('&quot;', $html);
    }

    public function testTheInitialStepAttributeIsAbsentWhenTheCampaignAlreadyHasCommunities(): void
    {
        $html = $this->renderModel(hasCommunity: true);

        self::assertStringNotContainsString('data-community-model-initial-step="1"', $html);
        self::assertStringNotContainsString('&quot;', $html);
    }

    private function renderModel(bool $hasCommunity): string
    {
        return view('campaigns.partials.community-model', [
            'campaign' => ['name' => 'Campanha sintética'],
            'hasCommunity' => $hasCommunity,
            'hasCommunityCover' => false,
            'communityCapacity' => 200,
            'communityInstances' => [],
            'communityTemplateName' => '',
            'communityTemplateDescription' => '',
            'communitySettings' => [
                'locked' => false,
                'joinApproval' => false,
                'memberAddMode' => 'all',
                'groupCreationMode' => 'all',
                'generalChatEnabled' => true,
            ],
        ])->render();
    }
}
