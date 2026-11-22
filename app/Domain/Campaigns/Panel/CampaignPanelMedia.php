<?php

declare(strict_types=1);

namespace App\Domain\Campaigns\Panel;

use App\Domain\Media\ManagedMedia;
use Illuminate\Http\UploadedFile;

/**
 * Arquivos enviados pela tela da campanha, guardados fora da pasta pública (helpers stageCampaign* do original).
 * O conector recebe só o caminho interno já validado, nunca o arquivo nem um caminho vindo do navegador.
 */
final class CampaignPanelMedia
{
    public function __construct(private readonly ManagedMedia $media)
    {
    }

    public function messageImage(?UploadedFile $upload): ?string
    {
        return $this->media->stageUploadedImage($upload, 'campaign-message-uploads', errorMessages: [
            'receive' => __('campaigns.detail.feedback.nao_foi_possivel_receber_a_imagem_da_mensagem_escolha_o_arqu'),
            'invalid' => __('campaigns.detail.feedback.envie_uma_imagem_jpg_png_ou_webp_de_ate_5_mb_e_com_dimensoes'),
        ]);
    }

    public function groupImage(?UploadedFile $upload): ?string
    {
        return $this->media->stageUploadedImage($upload, 'campaign-group-uploads', errorMessages: [
            'receive' => __('campaigns.detail.feedback.nao_foi_possivel_receber_a_foto_do_grupo_escolha_o_arquivo_n'),
            'invalid' => __('campaigns.detail.feedback.envie_uma_imagem_jpg_png_ou_webp_de_ate_5_mb_e_com_dimensoes'),
        ]);
    }

    public function communityImage(?UploadedFile $upload): ?string
    {
        return $this->media->stageUploadedImage($upload, 'campaign-community-uploads', errorMessages: [
            'receive' => __('campaigns.detail.feedback.nao_foi_possivel_receber_a_capa_da_comunidade_escolha_o_arqu'),
            'invalid' => __('campaigns.detail.feedback.envie_uma_capa_jpg_png_ou_webp_de_ate_5_mb_e_com_dimensoes_v'),
        ]);
    }

    public function voiceNote(?UploadedFile $upload): ?string
    {
        return $this->media->stageUploadedVoiceNote($upload, __('campaigns.detail.feedback.audio_da_mensagem'));
    }
}
