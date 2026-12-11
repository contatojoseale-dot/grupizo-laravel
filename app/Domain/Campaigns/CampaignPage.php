<?php

declare(strict_types=1);

namespace App\Domain\Campaigns;

use App\Domain\Accounts\InstallationPolicy;
use App\Domain\Contacts\ContactRepository;
use App\Domain\WhatsApp\WhatsAppConnectionSynchronizer;
use App\Support\LegacyDb;
use LogicException;

/**
 * Tudo o que a tela da campanha mostra, carregado depois de qualquer ação do formulário. Porte de
 * includes/campaign/data.php do original; as chaves do array são as variáveis que os templates usam.
 */
final class CampaignPage
{
    public function __construct(
        private readonly CampaignRepository $campaigns,
        private readonly CampaignWhatsAppAccountRepository $campaignAccounts,
        private readonly CampaignSmartLinkRepository $links,
        private readonly CampaignCommunityConfigurationWorkflow $configurations,
        private readonly ContactRepository $contacts,
        private readonly WhatsAppConnectionSynchronizer $synchronizer,
    ) {
    }

    /**
     * @param array<string, mixed> $campaign linha de CampaignRepository::forUser
     * @return array<string, mixed>
     */
    public function build(array $campaign, int $userId, string $requestedNumberOperation): array
    {
        $campaignId = (int) $campaign['id'];
        $welcomeMessage = (string) $campaign['message_text'];
        $hasCommunity = is_string($campaign['community_jid'] ?? null) && $campaign['community_jid'] !== '';
        $hasGroup = is_string($campaign['active_group_jid'] ?? null) && $campaign['active_group_jid'] !== '';
        $isActive = (string) ($campaign['status'] ?? '') === 'active';
        $groupTemplateName = CampaignStructureName::base((string) ($campaign['group_name'] ?? ''));
        $isStandaloneGroupCampaign = !$hasCommunity && (string) ($campaign['structure_type'] ?? '') === 'group';
        $isCommunityCampaign = (string) ($campaign['structure_type'] ?? '') === 'community';
        // Campanhas de Comunidades levam o link público direto para a próxima Comunidade com vaga
        // (CampaignSmartLinkRepository::publicTarget); não exigem grupo de entrada.
        $hasLinkTarget = $hasGroup || ($isCommunityCampaign && $hasCommunity);
        $canAddExistingGroup = $isStandaloneGroupCampaign && $isActive && mb_strlen($groupTemplateName) >= 2;
        $communityTemplateName = trim((string) ($campaign['community_name'] ?? ''));
        $savedCommunitySettings = is_string($campaign['community_settings'] ?? null) ? json_decode($campaign['community_settings'], true) : [];

        $communityInstances = $this->campaigns->communityInstancesForUser($campaignId, $userId);
        if ($hasCommunity && $communityInstances === []) {
            $communityInstances[] = [
                'community_sequence' => 1,
                'community_name' => CampaignStructureName::numbered($communityTemplateName !== '' ? $communityTemplateName : (string) $campaign['name'], 1),
                'status' => 'active',
            ];
        }
        $lastCommunity = $communityInstances === [] ? 0 : max(array_map(static fn (array $community): int => (int) $community['community_sequence'], $communityInstances));
        $pendingSchedules = $this->campaigns->pendingSchedulesForUser($campaignId, $userId);
        $accounts = $this->campaignAccounts($campaignId, $userId);
        $campaignLink = $this->links->primaryForCampaign($campaignId);

        return [
            'campaignId' => $campaignId,
            'campaign' => $campaign,
            'statusLabels' => [
                'draft' => __('campaigns.status.draft'), 'creating' => __('campaigns.status.creating'), 'active' => __('campaigns.detail.interaction.ativo'),
                'scheduled' => __('campaigns.status.scheduled'), 'running' => __('campaigns.status.running'), 'paused' => __('campaigns.status.paused'),
                'completed' => __('campaigns.status.completed'), 'failed' => __('campaigns.status.failed'),
            ],
            'welcomePrivateEnabled' => (int) ($campaign['welcome_private_enabled'] ?? 0) === 1,
            'welcomeFullEnabled' => (int) ($campaign['welcome_full_enabled'] ?? 0) === 1,
            'welcomeFullDisableReplies' => (int) ($campaign['welcome_full_disable_replies'] ?? 0) === 1,
            'welcomePrivateMessage' => (string) (($campaign['welcome_private_message'] ?? null) ?: $welcomeMessage),
            'welcomeFullMessage' => (string) (($campaign['welcome_full_message'] ?? null) ?: $welcomeMessage),
            'welcomePrivateImagePath' => $this->nonEmptyString($campaign['welcome_private_image_path'] ?? null),
            'welcomeFullImagePath' => $this->nonEmptyString($campaign['welcome_full_image_path'] ?? null),
            'hasCommunity' => $hasCommunity,
            'hasGroup' => $hasGroup,
            'groupTemplateName' => $groupTemplateName,
            'hasLinkTarget' => $hasLinkTarget,
            'canAddExistingGroup' => $canAddExistingGroup,
            'nextGroupSequence' => $canAddExistingGroup ? $this->campaigns->nextGroupSequenceForUser($campaignId, $userId) : 1,
            'communityTemplateName' => $communityTemplateName,
            'communityTemplateDescription' => trim((string) ($campaign['community_description'] ?? '')),
            'hasCommunityTemplate' => $communityTemplateName !== '',
            'canAddExistingCommunity' => $isCommunityCampaign && $hasCommunity && $communityTemplateName !== '' && $isActive && InstallationPolicy::allows('campaigns'),
            'hasCommunityCover' => $this->nonEmptyString($campaign['community_image_path'] ?? null) !== null,
            'communitySettings' => is_array($savedCommunitySettings) ? $savedCommunitySettings : [],
            'communityCapacity' => max(10, min(10_000, (int) ($campaign['group_capacity'] ?? 200))),
            'communityInstances' => $communityInstances,
            'communityInstanceCount' => count($communityInstances),
            'nextCommunitySequence' => max(1, $lastCommunity + 1),
            'pendingCommunityCreations' => CampaignCommunityCreationWorkflow::pendingForCampaign($campaignId, $userId),
            'pendingCommunityImports' => CampaignCommunityImportWorkflow::pendingForCampaign($campaignId, $userId),
            'contactSummary' => $this->contacts->summaryForCampaign($campaignId, $userId),
            'contactTags' => $this->contacts->tagsForClient((int) $campaign['client_id'], $userId),
            'monitoredContactCommunityIds' => $this->contacts->monitoredCommunityIds($campaignId),
            'broadcastDrafts' => $this->campaigns->broadcastDraftsForUser($campaignId, $userId),
            'draftEntries' => $this->draftEntries($campaignId, $userId),
            'pendingSchedules' => $pendingSchedules,
            'pendingScheduleCount' => count($pendingSchedules),
            ...$accounts,
            'numberProgressId' => $this->numberProgressId($campaignId, $userId, $requestedNumberOperation),
            'campaignLinkHostname' => $this->links->hostnameForClient((int) $campaign['client_id']),
            'campaignLinkSlug' => $this->linkSlug($campaign, $campaignLink),
            'smartLink' => $hasLinkTarget && $isActive && is_array($campaignLink) ? $this->links->url($campaignLink) : null,
            'configurationProgress' => $this->configurations->pendingForUser($campaignId, $userId),
            'hasPendingModelTransition' => CampaignModelWorkflow::hasPendingForUser($campaignId, $userId),
            'latestModelApplicationWasRejected' => CampaignModelWorkflow::latestApplicationWasRejected($campaignId, $userId),
        ];
    }

    /**
     * Números da campanha e números do cliente que ainda podem entrar nela, com o estado de conexão atualizado.
     *
     * @return array{campaignWhatsappAccounts: list<array<string, mixed>>, availableCampaignWhatsappAccounts: list<array<string, mixed>>, activeCampaignWhatsappAccounts: list<array<string, mixed>>, campaignWhatsappWeightTotal: int, campaignWhatsappDistributionMode: string}
     */
    public function campaignAccounts(int $campaignId, int $userId): array
    {
        $campaignAccounts = $this->campaignAccounts->allForCampaign($campaignId, $userId);
        $available = $this->campaignAccounts->availableForCampaign($campaignId, $userId);
        $synchronizedById = [];
        foreach ($this->synchronizer->synchronize([...$campaignAccounts, ...$available]) as $account) {
            $synchronizedById[(int) ($account['id'] ?? 0)] = $account;
        }
        $refresh = static fn (array $account): array => $synchronizedById[(int) $account['id']] ?? $account;
        $campaignAccounts = array_values(array_map($refresh, $campaignAccounts));
        $active = array_values(array_filter($campaignAccounts, static fn (array $account): bool => (string) ($account['provisioning_status'] ?? '') === 'active'));

        return [
            'campaignWhatsappAccounts' => $campaignAccounts,
            'availableCampaignWhatsappAccounts' => array_values(array_map($refresh, $available)),
            'activeCampaignWhatsappAccounts' => $active,
            'campaignWhatsappWeightTotal' => array_sum(array_map(static fn (array $account): int => (int) ($account['execution_weight'] ?? 0), $active)),
            'campaignWhatsappDistributionMode' => $this->campaignAccounts->distributionMode($active),
        ];
    }

    /**
     * Rascunhos de disparo e de atualização do modelo, do mais novo para o mais antigo.
     *
     * @return list<array{type: string, draft: array<mixed>}>
     */
    private function draftEntries(int $campaignId, int $userId): array
    {
        $entries = [
            ...array_map(static fn (array $draft): array => ['type' => 'broadcast', 'draft' => $draft], $this->campaigns->broadcastDraftsForUser($campaignId, $userId)),
            ...array_map(static fn (array $draft): array => ['type' => 'model_update', 'draft' => $draft], $this->campaigns->communityTemplateDraftsForUser($campaignId, $userId)),
        ];
        usort($entries, static fn (array $left, array $right): int => [($right['draft']['created_at'] ?? ''), (int) ($right['draft']['id'] ?? 0)]
            <=> [($left['draft']['created_at'] ?? ''), (int) ($left['draft']['id'] ?? 0)]);

        return $entries;
    }

    /** Inclusão de número pelo painel ainda em andamento (ou a que acabou de ser pedida), para o aviso de progresso. */
    private function numberProgressId(int $campaignId, int $userId, string $requested): string
    {
        $query = LegacyDb::connection()->prepare(
            "SELECT approval_id FROM mcp_campaign_number_additions WHERE campaign_id=:campaign AND user_id=:user AND origin='panel' "
            . "AND (status IN ('queued','reserved','running','uncertain') OR approval_id=:requested) ORDER BY created_at DESC LIMIT 1"
        );
        $query->execute(['campaign' => $campaignId, 'user' => $userId, 'requested' => $requested]);
        $id = $query->fetchColumn();

        return is_string($id) ? $id : '';
    }

    /**
     * @param array<string, mixed> $campaign
     * @param array<mixed>|false $link
     */
    private function linkSlug(array $campaign, array|false $link): string
    {
        try {
            return is_array($link) ? (string) $link['slug'] : $this->links->normalizeSlug((string) $campaign['name']);
        } catch (LogicException) {
            return 'campanha-' . (int) $campaign['id'];
        }
    }

    private function nonEmptyString(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
