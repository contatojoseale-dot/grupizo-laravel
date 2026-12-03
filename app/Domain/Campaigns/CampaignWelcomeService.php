<?php

declare(strict_types=1);

namespace App\Domain\Campaigns;

use App\Domain\Security\AuditLogger;
use App\Domain\WhatsApp\WhatsAppConnector;
use App\Support\LegacyDb;
use Closure;
use LogicException;

final class CampaignWelcomeService
{
    public function __construct(
        private readonly Closure $persistAutomation,
        private readonly Closure $findCampaign,
        private readonly Closure $communityInstances,
        private readonly Closure $welcomeAutomations,
        private readonly Closure $configureConnector,
        private readonly Closure $recordAudit,
        private readonly ?Closure $connectorStatus = null,
    ) {
    }

    public static function production(): self
    {
        return new self(
            static fn (int $campaignId, int $userId, string $privateMessage, string $fullMessage, ?string $privateImagePath, ?string $fullImagePath, bool $sendPrivate, bool $sendOnFull, bool $disableFullReplies): bool => app(CampaignRepository::class)->updateWelcomeAutomation(
                $campaignId,
                $userId,
                $privateMessage,
                $fullMessage,
                $privateImagePath,
                $fullImagePath,
                $sendPrivate,
                $sendOnFull,
                $disableFullReplies,
            ),
            static fn (int $campaignId, int $userId): array|false => app(CampaignRepository::class)->forUser($campaignId, $userId),
            static fn (int $campaignId, int $userId): array => app(CampaignRepository::class)->communityInstancesForUser($campaignId, $userId),
            static fn (string $connectionId): array => app(CampaignRepository::class)->welcomeAutomationsForConnection($connectionId),
            static function (string $connectionId, array $automations): ?array {
                app(CampaignWhatsAppAccountRepository::class)->assertWelcomeConfigurationAvailable(LegacyDb::connection(), $connectionId);
                return app(WhatsAppConnector::class)->configureWelcomeAutomations($connectionId, $automations);
            },
            static function (string $action, int $userId, array $metadata): void {
                app(AuditLogger::class)->record($action, $userId, $metadata);
            },
            static fn (string $connectionId): ?array => app(WhatsAppConnector::class)->welcomeAutomationsStatus($connectionId),
        );
    }

    public function updateAutomation(
        int $campaignId,
        int $userId,
        string $privateMessage,
        string $fullMessage,
        ?string $privateImagePath,
        ?string $fullImagePath,
        bool $sendPrivate,
        bool $sendOnFull,
        bool $disableFullReplies,
    ): void {
        $updated = ($this->persistAutomation)(
            $campaignId,
            $userId,
            $privateMessage,
            $fullMessage,
            $privateImagePath,
            $fullImagePath,
            $sendPrivate,
            $sendOnFull,
            $disableFullReplies,
        );
        if ($updated !== true) {
            throw new LogicException(__('campaigns.detail.feedback.nao_foi_possivel_atualizar_a_automacao_de_boas_vindas'));
        }

        $campaign = ($this->findCampaign)($campaignId, $userId);
        if (!is_array($campaign)) {
            throw new LogicException(__('campaigns.errors.not_found'));
        }

        $connectionId = (string) ($campaign['whatsapp_connection_id'] ?? '');
        $instances = ($this->communityInstances)($campaignId, $userId);
        if ($connectionId !== '' && $instances !== []) {
            $this->synchronizeConnection($connectionId);
        }

        ($this->recordAudit)('campaign_welcome_automation_updated', $userId, [
            'private' => $sendPrivate,
            'on_full' => $sendOnFull,
        ]);
    }

    public function synchronizeConnection(string $connectionId): void
    {
        $automations = ($this->welcomeAutomations)($connectionId);
        $synced = ($this->configureConnector)($connectionId, $automations);
        if ($synced === null) {
            throw new LogicException(__('campaigns.detail.feedback.nao_foi_possivel_ativar_a_automacao_de_boas_vindas_no_conect'));
        }
    }

    /** Fresh connector read only; never configures or sends a welcome message. */
    public function isConnectionSynchronized(string $connectionId): bool
    {
        if ($this->connectorStatus === null) {
            return false;
        }
        $desired = ($this->welcomeAutomations)($connectionId);
        $remote = ($this->connectorStatus)($connectionId);
        if (!is_array($remote) || !is_array($remote['automations'] ?? null)) {
            return false;
        }
        $normalized = [];
        $remoteNormalized = [];
        foreach ($desired as $automation) {
            if (!is_array($automation)) {
                return false;
            }
            $sendPrivate = ($automation['sendPrivate'] ?? false) === true;
            $sendOnFull = ($automation['sendOnFull'] ?? false) === true;
            $privateImg = $sendPrivate && is_string($automation['privateImagePath'] ?? null) && $automation['privateImagePath'] !== ''
                ? basename($automation['privateImagePath']) : null;
            $fullImg = $sendOnFull && is_string($automation['fullImagePath'] ?? null) && $automation['fullImagePath'] !== ''
                ? basename($automation['fullImagePath']) : null;
            $normalized[] = [
                'campaignId' => (int) ($automation['campaignId'] ?? 0),
                'privateMessage' => $sendPrivate ? trim((string) ($automation['privateMessage'] ?? '')) : '',
                'fullMessage' => $sendOnFull ? trim((string) ($automation['fullMessage'] ?? '')) : '',
                'privateImagePath' => $privateImg,
                'fullImagePath' => $fullImg,
                'sendPrivate' => $sendPrivate,
                'sendOnFull' => $sendOnFull,
                'disableFullReplies' => $sendOnFull && (($automation['disableFullReplies'] ?? false) === true),
                'capacity' => (int) ($automation['capacity'] ?? 0),
                'communityIds' => array_values($automation['communityIds'] ?? []),
            ];
        }
        foreach ($remote['automations'] as $automation) {
            if (!is_array($automation)) {
                return false;
            }
            if (is_string($automation['privateImagePath'] ?? null) && $automation['privateImagePath'] !== '') {
                $automation['privateImagePath'] = basename($automation['privateImagePath']);
            }
            if (is_string($automation['fullImagePath'] ?? null) && $automation['fullImagePath'] !== '') {
                $automation['fullImagePath'] = basename($automation['fullImagePath']);
            }
            $remoteNormalized[] = $automation;
        }
        return $normalized === $remoteNormalized;
    }
}
