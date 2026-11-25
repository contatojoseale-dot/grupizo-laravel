<?php

declare(strict_types=1);

namespace Tests\Feature\Campaigns;

use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * Garante que os formulários nativos das telas de Campanhas delegam o estado ocupado e o bloqueio de
 * envio duplicado para public/assets/js/feedback.js, sem travar botões nem cancelar o próprio submit.
 */
final class CampaignFormSubmitContractTest extends TestCase
{
    public function testEveryCampaignSubmitButtonHasBusyLabelIncludingParameterizedTranslations(): void
    {
        $missing = [];
        $files = (new Finder())->files()->in(resource_path('views/campaigns'))->name('*.blade.php');
        foreach ($files as $file) {
            $source = $file->getContents();
            preg_match_all('/<button\b([^>]*)>(.*?)<\/button>/s', $source, $buttons, PREG_SET_ORDER);
            foreach ($buttons as [, $attributes, $inner]) {
                if (!str_contains($attributes, 'type="submit"') || str_contains($attributes, 'data-busy-label')) {
                    continue;
                }
                if (preg_match("/__\\('([a-zA-Z0-9_.]+)'(?:\\s*,|\\))/", $inner, $key) !== 1) {
                    continue;
                }
                if ($key[1] !== 'common.cancel') {
                    $missing[] = $file->getRelativePathname() . ': ' . $key[1];
                }
            }
        }

        self::assertSame([], $missing);
    }

    public function testNativeCampaignFormsDoNotCollideWithFeedbackJsSubmittingFlag(): void
    {
        $campaignDetail = (string) file_get_contents(public_path('assets/js/campaign-detail.js'));
        $campaigns = (string) file_get_contents(public_path('assets/js/campaigns.js'));

        // Somente o formulário de inclusão via fetch (que chama event.preventDefault()) controla dataset.submitting.
        preg_match_all('/(\w+)\.dataset\.submitting\s*=\s*[\'"]true[\'"]/', $campaignDetail, $matches);
        self::assertSame(['campaignWhatsappAddForm'], $matches[1]);

        // Nenhum listener nativo de Campanhas deve desabilitar manualmente o botão submit antes do feedback.js.
        self::assertStringNotContainsString('campaignSubmitButton.disabled = true', $campaigns);
        self::assertStringNotContainsString('editCampaignSubmit.disabled = true', $campaigns);
        self::assertStringNotContainsString("campaigns.detail.interaction.sincronizando", $campaignDetail);
        self::assertStringNotContainsString("campaigns.detail.interaction.tentando_novamente_2", $campaignDetail);
        self::assertStringNotContainsString("campaigns.detail.interaction.criando_comunidade", $campaignDetail);
    }
}
