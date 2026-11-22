<?php

declare(strict_types=1);

namespace App\Domain\Campaigns\Panel;

use App\Domain\Campaigns\CampaignWelcomeService;
use LogicException;

/**
 * Automação de boas-vindas no privado e no canal de avisos (antes includes/campaign/actions/welcome.php).
 */
final class WelcomeActions implements CampaignPanelAction
{
    private const MAX_MESSAGE = 4000;

    public function __construct(private readonly CampaignPanelMedia $media)
    {
    }

    public function actions(): array
    {
        return ['save_welcome_message'];
    }

    public function handle(string $action, CampaignPanelInput $input): CampaignActionResult
    {
        $privateMessage = $input->trimmed('welcome_private_message');
        $fullMessage = $input->trimmed('welcome_full_message');
        $sendPrivate = $input->flag('welcome_private_enabled');
        $sendOnFull = $input->flag('welcome_full_enabled');
        $storedPrivateImage = $this->storedPath($input->campaign['welcome_private_image_path'] ?? null);
        $storedFullImage = $this->storedPath($input->campaign['welcome_full_image_path'] ?? null);

        if (mb_strlen($privateMessage) > self::MAX_MESSAGE || mb_strlen($fullMessage) > self::MAX_MESSAGE) {
            throw new LogicException(__('campaigns.detail.feedback.cada_mensagem_de_boas_vindas_deve_ter_ate_4_000_caracteres'));
        }
        if ($sendPrivate && $privateMessage === '' && !$input->hasFile('welcome_private_image') && $storedPrivateImage === null) {
            throw new LogicException(__('campaigns.detail.feedback.escreva_a_mensagem_ou_envie_uma_imagem_para_o_privado'));
        }
        if ($sendOnFull && $fullMessage === '' && !$input->hasFile('welcome_full_image') && $storedFullImage === null) {
            throw new LogicException(__('campaigns.detail.feedback.escreva_a_mensagem_ou_envie_uma_imagem_para_o_canal_de_aviso'));
        }

        CampaignWelcomeService::production()->updateAutomation(
            $input->campaignId,
            $input->userId,
            $privateMessage,
            $fullMessage,
            $this->media->messageImage($input->file('welcome_private_image')) ?? $storedPrivateImage,
            $this->media->messageImage($input->file('welcome_full_image')) ?? $storedFullImage,
            $sendPrivate,
            $sendOnFull,
            $input->flag('welcome_full_disable_replies'),
        );

        return CampaignActionResult::success(!$sendPrivate && !$sendOnFull
            ? __('campaigns.detail.feedback.automacao_de_boas_vindas_desativada')
            : __('campaigns.detail.feedback.automacao_de_boas_vindas_salva_e_pronta_para_as_proximas_ent'));
    }

    private function storedPath(mixed $path): ?string
    {
        return is_string($path) && $path !== '' ? $path : null;
    }
}
