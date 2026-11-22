<?php

declare(strict_types=1);

namespace App\Domain\Campaigns\Panel;

use App\Domain\Campaigns\CampaignRepository;
use App\Domain\Contacts\ContactRepository;
use App\Domain\Security\AuditLogger;
use App\Domain\WhatsApp\WhatsAppConnector;
use LogicException;

/**
 * Contatos da campanha: salvar agora os membros das Comunidades e configurar a captura automática (antes
 * includes/campaign/actions/contacts.php).
 */
final class ContactActions implements CampaignPanelAction
{
    public function __construct(
        private readonly CampaignRepository $campaigns,
        private readonly ContactRepository $contacts,
        private readonly CampaignPanelConnections $connections,
        private readonly WhatsAppConnector $connector,
        private readonly AuditLogger $audit,
    ) {
    }

    public function actions(): array
    {
        return ['sync_campaign_contacts', 'save_campaign_contact_configuration'];
    }

    public function handle(string $action, CampaignPanelInput $input): CampaignActionResult
    {
        return $action === 'sync_campaign_contacts' ? $this->synchronize($input) : $this->configure($input);
    }

    private function synchronize(CampaignPanelInput $input): CampaignActionResult
    {
        $campaign = $input->campaign;
        $newTagName = $input->trimmed('new_tag_name');
        $tagId = $newTagName !== ''
            ? $this->contacts->createTag((int) $campaign['client_id'], $input->userId, $newTagName)
            : $input->positiveInt('contact_tag_id');
        $connectionId = $this->connections->forCampaign($campaign, $input->userId);
        $communities = array_values(array_filter(
            $this->campaigns->communityInstancesForUser($input->campaignId, $input->userId),
            static fn (array $community): bool => in_array((string) ($community['status'] ?? ''), ['active', 'full'], true)
                && is_string($community['community_jid'] ?? null) && $community['community_jid'] !== '',
        ));
        if ($communities === []) {
            throw new LogicException(__('campaigns.detail.feedback.esta_campanha_ainda_nao_possui_comunidades_disponiveis_para'));
        }
        $sources = [];
        foreach ($communities as $community) {
            $members = $this->connector->communityMembers($connectionId, (string) $community['community_jid']);
            if (!is_array($members) || !is_array($members['members'] ?? null)) {
                throw new LogicException(__('campaigns.detail.feedback.nao_foi_possivel_obter_os_membros_de_uma_das_comunidades_con'));
            }
            $sources[] = ['community' => $community, 'members' => $members['members']];
        }
        $result = $this->contacts->synchronizeCampaign([...$campaign, 'user_id' => $input->userId], $sources, $tagId);
        $this->audit->record('campaign_contacts_synchronized', $input->userId, ['campaign_id' => $input->campaignId, ...$result]);

        return CampaignActionResult::redirectOnly()->withFlash('contact_sync_result', json_encode($result, JSON_THROW_ON_ERROR));
    }

    private function configure(CampaignPanelInput $input): CampaignActionResult
    {
        $creatingTag = $input->text('automatic_contact_tag_id') === 'new';
        $newTagName = $creatingTag ? $input->trimmed('new_tag_name') : '';
        if ($creatingTag && $newTagName === '') {
            throw new LogicException(__('common.errors.invalid_request'));
        }
        $tagId = $newTagName !== ''
            ? $this->contacts->createTag((int) $input->campaign['client_id'], $input->userId, $newTagName)
            : $input->positiveInt('automatic_contact_tag_id');
        $communityIds = array_values(array_map(static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0, $input->list('monitored_community_ids') ?? []));
        $this->contacts->saveCampaignConfiguration(
            $input->campaignId,
            $input->userId,
            $input->flag('automatic_capture'),
            $input->text('monitor_mode') !== '' ? $input->text('monitor_mode') : 'all',
            $tagId,
            $communityIds,
        );
        $this->audit->record('campaign_contact_capture_configured', $input->userId, ['campaign_id' => $input->campaignId]);

        return CampaignActionResult::success(__('campaigns.detail.feedback.configuracao_de_captura_de_contatos_atualizada'))
            ->withFlash('contact_manager_return', '1');
    }
}
