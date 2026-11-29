<?php

declare(strict_types=1);

namespace App\Domain\Campaigns\Panel;

use App\Domain\Accounts\InstallationPolicy;
use App\Domain\Campaigns\CampaignRepository;
use App\Domain\Campaigns\PanelCommunityQueue;
use App\Domain\WhatsApp\WhatsAppConnector;
use App\Domain\Workers\WorkerRuntime;
use LogicException;

/**
 * Grupo de entrada das campanhas de grupos: criar o primeiro ou adicionar um grupo que o número já administra (antes
 * includes/campaign/actions/groups.php). A criação é reservada no banco e feita pelo worker; uma falha ao avisar o
 * worker não desfaz a reserva, porque ele também varre a fila persistente.
 */
final class GroupActions implements CampaignPanelAction
{
    public function __construct(
        private readonly CampaignRepository $campaigns,
        private readonly CampaignPanelMedia $media,
        private readonly CampaignPanelConnections $connections,
        private readonly WhatsAppConnector $connector,
        private readonly WorkerRuntime $workers,
    ) {
    }

    public function actions(): array
    {
        return ['create_group', 'add_existing_group'];
    }

    public function handle(string $action, CampaignPanelInput $input): CampaignActionResult
    {
        $reservation = $action === 'create_group' ? $this->create($input) : $this->addExisting($input);
        $this->workers->signal(PanelCommunityQueue::NAME, $reservation['creation_key']);

        return CampaignActionResult::pending(__('public.join.preparing_next_group'));
    }

    /** @return array<mixed> */
    private function create(CampaignPanelInput $input): array
    {
        $name = $input->trimmed('group_name');
        $description = $input->trimmed('group_description');
        $accessMode = $input->text('group_access_mode') !== '' ? $input->text('group_access_mode') : 'private';
        $capacity = filter_var($input->text('group_capacity'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 10, 'max_range' => 1000]]);
        if (!InstallationPolicy::allows('campaigns')) {
            throw new LogicException(__('campaigns.detail.feedback.a_criacao_de_grupos_esta_disponivel_somente_no_plano_plus'));
        }
        if (is_string($input->campaign['community_jid'] ?? null) && $input->campaign['community_jid'] !== '') {
            throw new LogicException(__('campaigns.detail.feedback.esta_campanha_usa_comunidades_o_whatsapp_ja_cria_o_grupo_pad'));
        }
        if (mb_strlen($name) < 2 || mb_strlen($name) > 120 || preg_match('/[\p{C}]/u', $name) === 1) {
            throw new LogicException(__('campaigns.detail.feedback.de_ao_grupo_um_nome_entre_2_e_120_caracteres'));
        }
        if (mb_strlen($description) > 1000 || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', $description) === 1) {
            throw new LogicException(__('campaigns.detail.feedback.a_descricao_do_grupo_deve_ter_ate_1_000_caracteres'));
        }
        if (!in_array($accessMode, ['private', 'open'], true) || !is_int($capacity)) {
            throw new LogicException(__('campaigns.detail.feedback.revise_as_configuracoes_e_o_limite_do_grupo'));
        }
        if ($input->text('compliance_ack') !== 'accepted') {
            throw new LogicException(__('campaigns.detail.feedback.confirme_que_voce_possui_consentimento_para_falar_com_esse_p'));
        }

        return $this->campaigns->beginInitialGroupCreation($input->campaignId, $input->userId, [
            'group_name' => $name,
            'group_description' => $description,
            'access_mode' => $accessMode,
            'admin_only' => $input->flag('group_admin_only'),
            'group_capacity' => $capacity,
            'group_image_path' => $this->media->groupImage($input->file('group_image')),
        ]);
    }

    /** @return array<mixed> */
    private function addExisting(CampaignPanelInput $input): array
    {
        $groupId = $input->trimmed('existing_group_id');
        if (!InstallationPolicy::allows('campaigns')) {
            throw new LogicException(__('campaigns.detail.feedback.adicionar_grupos_existentes_esta_disponivel_somente_no_plano'));
        }
        if (preg_match('/^[0-9-]{8,96}@g\.us$/', $groupId) !== 1) {
            throw new LogicException(__('campaigns.detail.feedback.selecione_um_grupo_valido_do_whatsapp'));
        }
        $connectionId = $this->connections->forCampaign($input->campaign, $input->userId);
        $available = array_map(
            static fn (mixed $group): string => is_array($group) && is_string($group['groupId'] ?? null) ? $group['groupId'] : '',
            $this->connector->availableGroups($connectionId) ?? [],
        );
        if (!in_array($groupId, $available, true)) {
            throw new LogicException(__('campaigns.detail.feedback.este_grupo_nao_esta_disponivel_neste_whatsapp_atualize_a_lis'));
        }

        return $this->campaigns->reserveExistingGroup($input->campaignId, $input->userId, $groupId);
    }
}
