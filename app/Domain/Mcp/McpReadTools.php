<?php

declare(strict_types=1);

namespace App\Domain\Mcp;

use App\Domain\Accounts\AccountService;
use App\Domain\Automations\AutomationRepository;
use App\Domain\Blacklist\BlacklistRepository;
use App\Domain\Campaigns\CampaignEngagementRepository;
use App\Domain\Campaigns\CampaignRepository;
use App\Domain\Campaigns\CampaignScheduleDate;
use App\Domain\Campaigns\CampaignSmartLinkRepository;
use App\Domain\Campaigns\CampaignWhatsAppAccountRepository;
use App\Domain\Clients\ClientService;
use App\Domain\Contacts\ContactRepository;
use App\Domain\Domains\CustomDomainRepository;
use App\Domain\Groups\GroupRepository;
use App\Domain\Reports\ReportRepository;
use App\Domain\WhatsApp\WhatsAppAccountRepository;
use App\Support\LegacyConfig;
use App\Support\LegacyDb;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use InvalidArgumentException;
use PDO;

/** Respostas intencionalmente limitadas a campos públicos de leitura. */
final class McpReadTools
{
    public function __construct(private McpTokenContext $context)
    {
    }

    /** @return array<string,mixed> */
    public function account(): array
    {
        $ids = $this->context->clientIds(McpScopes::READ_ACCOUNT);
        $clients = [];
        foreach ($ids as $id) {
            $row = app(ClientService::class)->findAccessible($id, $this->context->userId());
            if (is_array($row)) {
                $clients[] = ['id' => (int) $row['id'], 'name' => (string) $row['name']];
            }
        }
        return ['clients' => $clients];
    }

    /** @return array<string,mixed> */
    public function campaigns(int $clientId): array
    {
        $this->context->requireClient($clientId, McpScopes::READ_CAMPAIGNS);
        $items = [];
        foreach (app(CampaignRepository::class)->allForUser($this->context->userId()) as $row) {
            if ((int) $row['client_id'] !== $clientId) {
                continue;
            }
            $items[] = [
                'id' => (int) $row['id'],
                'name' => (string) $row['name'],
                'status' => (string) $row['status'],
                'has_cover' => !empty($row['campaign_image_path']),
                'cover_revision' => hash('sha256', (string) ($row['campaign_image_path'] ?? '')),
                'created_at' => (string) $row['created_at'],
            ];
        }
        return ['items' => array_slice($items, 0, 100), 'truncated' => count($items) > 100];
    }

    /** @return array<string,mixed> */
    public function campaignIndicators(int $clientId, int $campaignId, int $days = 30): array
    {
        $this->context->requireClient($clientId, McpScopes::READ_CAMPAIGNS);
        $campaign = app(CampaignRepository::class)->forUser($campaignId, $this->context->userId());
        if (!is_array($campaign) || (int) $campaign['client_id'] !== $clientId) {
            throw new DomainException('Campanha não autorizada.');
        }
        $days = max(1, min(365, $days));
        return [
            'campaign_id' => $campaignId,
            'community_metrics' => app(CampaignRepository::class)->communityLiveMetricsForUser($campaignId, $this->context->userId(), $days),
            'exits' => app(CampaignRepository::class)->memberExitSummaryForUser($campaignId, $this->context->userId(), $days),
        ];
    }

    /** @return array<string,mixed> */
    public function campaignSettings(int $clientId, int $campaignId): array
    {
        $campaign = $this->campaignOwned($clientId, $campaignId, McpScopes::READ_CAMPAIGNS);
        $settings = is_string($campaign['community_settings'] ?? null)
            ? json_decode((string) $campaign['community_settings'], true) : [];
        return [
            'client_id' => $clientId, 'campaign_id' => $campaignId,
            'has_cover' => !empty($campaign['campaign_image_path']),
            'cover_revision' => hash('sha256', (string) ($campaign['campaign_image_path'] ?? '')),
            'community_capacity' => (int) ($campaign['group_capacity'] ?? 200),
            'community_settings' => is_array($settings) ? $settings : [],
            'welcome' => [
                'private_enabled' => (bool) ($campaign['welcome_private_enabled'] ?? false),
                'full_enabled' => (bool) ($campaign['welcome_full_enabled'] ?? false),
                'full_disable_replies' => (bool) ($campaign['welcome_full_disable_replies'] ?? false),
                'private_message' => (string) ($campaign['welcome_private_message'] ?? ''),
                'full_message' => (string) ($campaign['welcome_full_message'] ?? ''),
                'has_private_image' => !empty($campaign['welcome_private_image_path']),
                'has_full_image' => !empty($campaign['welcome_full_image_path']),
            ],
        ];
    }

    /** @return array{client_id:int,campaign_id:int,items:list<array<string,mixed>>} */
    public function campaignCommunities(int $clientId, int $campaignId): array
    {
        $this->campaignOwned($clientId, $campaignId, McpScopes::READ_CAMPAIGNS);
        $items = array_map(static function (array $row): array {
            $status = (string) ($row['status'] ?? '');
            $jid = trim((string) ($row['community_jid'] ?? ''));
            $progress = (string) ($row['import_progress'] ?? '');
            return [
                'community_instance_id' => (int) $row['id'],
                'name' => (string) ($row['community_name'] ?? ''),
                'sequence' => (int) ($row['community_sequence'] ?? 0),
                'status' => $status,
                'member_count' => (int) ($row['member_count'] ?? 0),
                'eligible_for_message_draft' => in_array($status, ['active', 'full'], true)
                    && $jid !== '' && ($progress === '' || $progress === 'completed'),
            ];
        }, app(CampaignRepository::class)->communityInstancesForMcpTargets($campaignId, $this->context->userId()));
        return ['client_id' => $clientId, 'campaign_id' => $campaignId, 'items' => $items];
    }

    /** @return array<string,mixed> */
    public function campaignContactsSettings(int $clientId, int $campaignId): array
    {
        $this->campaignOwned($clientId, $campaignId, McpScopes::READ_CONTACTS);
        return ['client_id' => $clientId, 'campaign_id' => $campaignId,
            ...app(ContactRepository::class)->captureConfiguration($campaignId, $this->context->userId())];
    }

    /** @return array{client_id:int,campaign_id:int,items:list<array<string,mixed>>} */
    public function campaignNumbers(int $clientId, int $campaignId): array
    {
        $this->campaignOwned($clientId, $campaignId, McpScopes::READ_CAMPAIGNS);
        $items = array_map(static fn (array $row): array => [
            'whatsapp_account_id' => (int) $row['whatsapp_account_id'],
            'connection_id' => (string) $row['connection_id'],
            'name' => (string) $row['display_name'],
            'phone' => (string) $row['phone_number'],
            'connection_status' => (string) $row['connection_status'],
            'provisioning_status' => (string) $row['provisioning_status'],
            'execution_weight' => (int) $row['execution_weight'],
            'is_primary' => (bool) $row['is_primary'],
        ], app(CampaignWhatsAppAccountRepository::class)->allForCampaign($campaignId, $this->context->userId()));
        return ['client_id' => $clientId, 'campaign_id' => $campaignId, 'items' => $items,
            'distribution_mode' => app(CampaignWhatsAppAccountRepository::class)->distributionMode($items)];
    }

    /** @return array<string,mixed> */
    public function contacts(int $clientId, int $page = 1): array
    {
        $this->context->requireClient($clientId, McpScopes::READ_CONTACTS);
        $result = app(ContactRepository::class)->paginateForClient($clientId, $this->context->userId(), [
            'page' => max(1, min(1000, $page)), 'per_page' => 25,
        ]);
        $tags = app(ContactRepository::class)->tagsForContactPage(
            $clientId,
            $this->context->userId(),
            array_map(static fn (array $row): int => (int)$row['id'], $result['items'])
        );
        $items = array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'name' => $row['name'],
            'email' => $row['email'],
            'phone' => $row['phone'],
            'created_at' => $row['created_at'],
            'tags' => $tags[(int)$row['id']] ?? [],
        ], $result['items']);
        return ['items' => $items, 'total' => $result['total'], 'page' => $result['page']];
    }

    /** @return array<string,mixed> */
    public function groups(int $clientId, int $page = 1): array
    {
        $this->context->requireClient($clientId, McpScopes::READ_GROUPS);
        $result = app(GroupRepository::class)->paginateForClient($clientId, $this->context->userId(), [
            'page' => max(1, min(1000, $page)), 'per_page' => 24,
        ]);
        $items = array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'name' => (string) $row['group_name'],
            'description' => (string) ($row['group_description'] ?? ''),
            'type' => (string) $row['entity_type'],
            'members' => (int) $row['member_count'],
            'status' => (string) $row['availability_status'],
        ], $result['items']);
        return ['items' => $items, 'total' => $result['total'], 'page' => $result['page']];
    }

    /** @return array<string,mixed> */
    public function connections(int $clientId): array
    {
        $this->context->requireClient($clientId, McpScopes::READ_CONNECTIONS);
        $items = array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'connection_id' => (string) $row['connection_id'],
            'name' => (string) $row['display_name'],
            'phone' => $row['phone_number'],
            'status' => (string) $row['connection_status'],
        ], app(WhatsAppAccountRepository::class)->allForClientOwned($clientId, $this->context->userId()));
        return ['items' => $items];
    }

    /** @return array<string,mixed> */
    public function automations(int $clientId, int $page = 1): array
    {
        $this->context->requireClient($clientId, McpScopes::READ_AUTOMATIONS);
        $result = app(AutomationRepository::class)->paginateForClient(
            $clientId,
            $this->context->userId(),
            page: max(1, min(1000, $page)),
            perPage: 25
        );
        $items = array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'name' => (string) $row['name'],
            'status' => $row['status'] ?? null,
            'published_version' => (int) ($row['published_version'] ?? 0),
            'updated_at' => $row['updated_at'] ?? null,
        ], $result['items']);
        return ['items' => $items, 'total' => $result['total'], 'page' => $result['page']];
    }

    /** @return array<string,mixed> */
    public function automationExecutions(int $clientId, int $automationId): array
    {
        $this->context->requireClient($clientId, McpScopes::READ_AUTOMATIONS);
        $rows = app(AutomationRepository::class)->recentExecutionsReadOnly($automationId, $clientId, $this->context->userId(), 25);
        $items = array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'status' => (string) $row['status'],
            'started_at' => $row['started_at'],
            'finished_at' => $row['finished_at'],
        ], $rows);
        return ['items' => $items];
    }

    /** @return array<string,mixed> */
    public function reports(int $clientId): array
    {
        $this->context->requireClient($clientId, McpScopes::READ_REPORTS);
        $rows = app(ReportRepository::class)->allForClientOwned($clientId, $this->context->userId());
        $items = array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'title' => (string) $row['title'],
            'campaign_name' => $row['campaign_name'] ?? null,
            'status' => $row['status'] ?? null,
            'created_at' => $row['created_at'],
        ], $rows);
        return ['items' => $items];
    }

    /** @return array<string,mixed> */
    public function campaignLink(int $clientId, int $campaignId): array
    {
        $campaign = $this->campaignOwned($clientId, $campaignId, McpScopes::READ_CAMPAIGNS);
        $link = app(CampaignSmartLinkRepository::class)->primaryForCampaign($campaignId);
        if (!is_array($link)) {
            return ['campaign_id' => $campaignId, 'client_id' => $clientId, 'name' => $campaign['name'], 'link' => null];
        }
        $domain = app(CustomDomainRepository::class)->primaryForClient($clientId);
        $hostname = (string) $link['hostname'];
        $isDefaultDomain = $hostname === app(CampaignSmartLinkRepository::class)->defaultHostname();
        $domainStatus = !$isDefaultDomain && is_array($domain) && (string) $domain['hostname'] === $hostname ? (string) $domain['status'] : null;
        return [
            'campaign_id' => $campaignId, 'client_id' => $clientId, 'name' => $campaign['name'],
            'link' => [
                'hostname' => $hostname, 'slug' => (string) $link['slug'],
                'url' => app(CampaignSmartLinkRepository::class)->url($link), 'status' => (string) $link['status'],
                'custom_domain_status' => $domainStatus, 'campaign_status' => (string) $campaign['status'],
                'available' => (string) $link['status'] === 'active' && (string) $campaign['status'] === 'active'
                    && ($isDefaultDomain || $domainStatus === 'active'),
            ],
        ];
    }

    /** @return array<string,mixed> */
    public function campaignLinks(int $clientId, int $page = 1): array
    {
        $this->context->requireClient($clientId, McpScopes::READ_CAMPAIGNS);
        $page = max(1, min(1000, $page));
        $where = ' FROM campaign_smart_links l INNER JOIN campaigns c ON c.id = l.campaign_id '
            . "WHERE c.client_id = :client_id AND l.is_primary = TRUE AND l.status <> 'retired' "
            . 'AND EXISTS (SELECT 1 FROM effective_client_access eca WHERE eca.client_id = c.client_id AND eca.user_id = :user_id)';
        $params = ['client_id' => $clientId, 'user_id' => $this->context->userId()];
        $count = LegacyDb::connection()->prepare('SELECT COUNT(*)' . $where);
        $count->execute($params);
        $total = (int) $count->fetchColumn();
        $query = LegacyDb::connection()->prepare('SELECT l.campaign_id, c.name, c.status AS campaign_status, l.hostname, l.slug, l.status'
            . $where . ' ORDER BY c.created_at DESC, c.id DESC LIMIT 25 OFFSET ' . (($page - 1) * 25));
        $query->execute($params);
        $domain = app(CustomDomainRepository::class)->primaryForClient($clientId);
        $items = array_map(static function (array $row) use ($clientId, $domain): array {
            $hostname = (string) $row['hostname'];
            $default = $hostname === app(CampaignSmartLinkRepository::class)->defaultHostname();
            $domainStatus = !$default && is_array($domain) && (string) $domain['hostname'] === $hostname ? (string) $domain['status'] : null;
            return [
                'campaign_id' => (int) $row['campaign_id'], 'client_id' => $clientId, 'name' => $row['name'],
                'hostname' => $hostname, 'slug' => $row['slug'], 'url' => app(CampaignSmartLinkRepository::class)->url($row),
                'status' => $row['status'], 'custom_domain_status' => $domainStatus, 'campaign_status' => $row['campaign_status'],
                'available' => (string) $row['status'] === 'active' && (string) $row['campaign_status'] === 'active'
                    && ($default || $domainStatus === 'active'),
            ];
        }, $query->fetchAll());
        return ['items' => $items, 'total' => $total, 'page' => $page];
    }

    /** @return array<string,mixed> */
    public function campaignReports(int $clientId, int $campaignId, int $page = 1): array
    {
        $this->historicalReportCampaign($clientId, $campaignId);
        $page = max(1, min(1000, $page));
        $result = app(ReportRepository::class)->paginateForCampaignOwned($clientId, $campaignId, $this->context->userId(), $page);
        $items = array_map(static fn (array $row): array => [
            'id' => (int) $row['id'], 'title' => (string) $row['title'],
            'status' => (string) $row['status'], 'created_at' => (string) $row['created_at'],
            'period_start' => $row['period_start'], 'period_end' => $row['period_end'],
        ], $result['items']);
        return ['items' => $items, 'page' => $page, 'total' => $result['total']];
    }

    /** @return array<string,mixed> */
    public function reportDownload(int $clientId, int $campaignId, int $reportId): array
    {
        $this->historicalReportCampaign($clientId, $campaignId);
        $report = app(ReportRepository::class)->findOwned($reportId, $this->context->userId());
        if (!is_array($report) || (int) $report['client_id'] !== $clientId || (int) $report['campaign_id'] !== $campaignId) {
            throw new DomainException('Relatório não autorizado.');
        }
        $completed = (string) $report['status'] === 'completed';
        return [
            'report_id' => $reportId, 'campaign_id' => $campaignId, 'status' => (string) $report['status'],
            'format' => 'pdf', 'download_url' => $completed ? LegacyConfig::appUrl() . '/mcp-report-pdf.php?client=' . $clientId . '&report=' . $reportId : null,
            'authentication' => 'Bearer MCP OAuth token in Authorization header; URL alone grants no access',
            'generated_on_authenticated_download' => true,
        ];
    }

    /** @return array<string,mixed> */
    public function blocklist(int $page = 1, string $search = ''): array
    {
        $this->requireWholeAccount(McpScopes::READ_BLOCKLIST);
        $result = app(BlacklistRepository::class)->paginate($this->context->userId(), $search, max(1, min(1000, $page)), 25);
        return ['items' => array_map(static fn (array $row): array => [
            'id' => (int) $row['id'], 'name' => $row['name'], 'phone' => $row['phone'],
            'reason' => $row['reason'], 'created_at' => $row['created_at'],
        ], $result['items']), 'total' => $result['total'], 'page' => $result['page']];
    }

    /** @return array<string,mixed> */
    public function blocklistEntry(int $entryId): array
    {
        $this->requireWholeAccount(McpScopes::READ_BLOCKLIST);
        $entry = app(BlacklistRepository::class)->findForUser($this->context->userId(), $entryId);
        if (!is_array($entry)) {
            throw new DomainException('Bloqueio não encontrado.');
        }
        return $entry;
    }

    /** @return array<string,mixed> */
    public function blocklistCheck(string $phone): array
    {
        $this->requireWholeAccount(McpScopes::READ_BLOCKLIST);
        $entry = app(BlacklistRepository::class)->findPhoneForUser($this->context->userId(), $phone);
        return ['blocked' => is_array($entry), 'entry' => is_array($entry) ? $entry : null];
    }

    /** @return array<string,mixed> */
    public function polls(int $clientId, int $campaignId, int $page = 1): array
    {
        $this->campaignOwned($clientId, $campaignId, McpScopes::READ_CAMPAIGNS);
        return app(CampaignRepository::class)->pollsForUser($campaignId, $this->context->userId(), max(1, min(1000, $page)), 5);
    }

    /** @return array<string,mixed> */
    public function pollResults(int $clientId, int $campaignId, int $pollId): array
    {
        $this->campaignOwned($clientId, $campaignId, McpScopes::READ_CAMPAIGNS);
        $poll = app(CampaignRepository::class)->pollDetailsForUser($pollId, $campaignId, $this->context->userId());
        if (!is_array($poll)) {
            throw new DomainException('Enquete não encontrada.');
        }
        $poll['participation_rate'] = null;
        $poll['participation_rate_reason'] = 'O total de destinatários da enquete não representa necessariamente o total de membros alcançados.';
        return $poll;
    }

    /** @return array<string,mixed> */
    public function campaignEngagement(int $clientId, int $campaignId, ?int $communityId = null): array
    {
        $this->campaignOwned($clientId, $campaignId, McpScopes::READ_CAMPAIGNS);
        $result = app(CampaignEngagementRepository::class)->forUser($campaignId, $this->context->userId(), $communityId, null, 1, 1);
        if (!is_array($result)) {
            throw new DomainException('Engajamento não encontrado.');
        }
        if ($communityId !== null && !in_array($communityId, array_map(static fn (array $row): int => (int) $row['id'], $result['communities']), true)) {
            throw new DomainException('Comunidade não encontrada nesta campanha.');
        }
        return [
            'campaign_id' => $campaignId, 'community_id' => $communityId,
            'summary' => $result['summary'], 'period' => 'acumulado_disponivel',
            'history_available' => false,
        ];
    }

    /** @return array<string,mixed> */
    public function engagementContacts(int $clientId, int $campaignId, ?int $communityId = null, ?string $classification = null, int $page = 1): array
    {
        $this->campaignOwned($clientId, $campaignId, McpScopes::READ_CAMPAIGNS);
        $this->context->requireClient($clientId, McpScopes::READ_CONTACTS);
        if ($classification !== null && !in_array($classification, ['high', 'medium', 'low'], true)) {
            throw new InvalidArgumentException('Classificação inválida.');
        }
        $result = app(CampaignEngagementRepository::class)->forUser($campaignId, $this->context->userId(), $communityId, $classification, max(1, min(1000, $page)), 25);
        if (!is_array($result)) {
            throw new DomainException('Engajamento não encontrado.');
        }
        if ($communityId !== null && !in_array($communityId, array_map(static fn (array $row): int => (int) $row['id'], $result['communities']), true)) {
            throw new DomainException('Comunidade não encontrada nesta campanha.');
        }
        $items = array_map(static fn (array $row): array => [
            'contact_id' => isset($row['contact_id']) ? (int) $row['contact_id'] : null,
            'name' => $row['contact_name'] ?: $row['participant_name'],
            'phone' => $row['participant_phone'], 'community_id' => (int) $row['community_instance_id'],
            'classification' => $row['engagement_classification'], 'score' => (float) $row['engagement_score'],
        ], $result['items']);
        return ['items' => $items, 'total' => $result['total'], 'page' => $result['page'], 'summary' => $result['summary']];
    }

    /** @return array<string,mixed> */
    public function schedules(int $clientId, ?int $campaignId = null, ?string $status = null, ?string $from = null, ?string $to = null, int $page = 1): array
    {
        $this->context->requireClient($clientId, McpScopes::READ_SCHEDULES);
        if ($campaignId !== null) {
            $this->campaignOwned($clientId, $campaignId, McpScopes::READ_SCHEDULES);
        }
        $allowed = ['scheduled', 'retrying', 'sending', 'completed', 'partially_sent', 'partially_completed', 'unconfirmed', 'failed', 'cancelled', 'superseded'];
        if ($status !== null && !in_array($status, $allowed, true)) {
            throw new InvalidArgumentException('Status de agendamento inválido.');
        }
        $zone = new DateTimeZone('America/Sao_Paulo');
        $params = ['client_id_b' => $clientId, 'client_id_m' => $clientId, 'user_id' => $this->context->userId()];
        $where = ['schedules.scheduled_for IS NOT NULL',
            'EXISTS (SELECT 1 FROM effective_client_access eca WHERE eca.client_id = c.client_id AND eca.user_id = :user_id)'];
        if ($campaignId !== null) {
            $where[] = 'schedules.campaign_id = :campaign_id';
            $params['campaign_id'] = $campaignId;
        }
        if ($status !== null) {
            $where[] = 'schedules.status = :status';
            $params['status'] = $status;
        }
        foreach (['from' => $from, 'to' => $to] as $key => $value) {
            if ($value === null) {
                continue;
            }
            $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, $zone);
            if (!$date || $date->format('Y-m-d') !== $value) {
                throw new InvalidArgumentException('Data inválida; use AAAA-MM-DD.');
            }
            if ($key === 'to') {
                $date = $date->modify('+1 day');
            }
            $where[] = 'schedules.scheduled_for ' . ($key === 'to' ? '<' : '>=') . ' :' . $key . '_date';
            $params[$key . '_date'] = app(CampaignScheduleDate::class)->campaignScheduleStorageDate($date);
        }
        if ($from !== null && $to !== null && $from > $to) {
            throw new InvalidArgumentException('Intervalo de datas inválido.');
        }
        $source = 'SELECT b.id, b.campaign_id, c.name AS campaign_name, b.status, b.scheduled_for, b.created_at, b.completed_at, '
            . "CASE WHEN b.poll_options_json IS NULL THEN 'broadcast' ELSE 'poll' END AS schedule_type, b.target_count "
            . 'FROM campaign_broadcasts b INNER JOIN campaigns c ON c.id = b.campaign_id '
            . "WHERE c.client_id = :client_id_b AND b.delivery_mode = 'scheduled' "
            . 'UNION ALL SELECT m.id, m.campaign_id, c.name AS campaign_name, m.status, m.scheduled_for, m.created_at, m.completed_at, '
            . "'model_update' AS schedule_type, m.target_count "
            . 'FROM campaign_community_model_updates m INNER JOIN campaigns c ON c.id = m.campaign_id WHERE c.client_id = :client_id_m';
        $filtered = ' FROM (' . $source . ') schedules INNER JOIN campaigns c ON c.id = schedules.campaign_id WHERE ' . implode(' AND ', $where);
        $count = LegacyDb::connection()->prepare('SELECT COUNT(*)' . $filtered);
        $count->execute($params);
        $page = max(1, min(1000, $page));
        $statement = LegacyDb::connection()->prepare('SELECT schedules.id, schedules.campaign_id, schedules.campaign_name, schedules.status, '
            . 'schedules.scheduled_for, schedules.created_at, schedules.completed_at, schedules.schedule_type, schedules.target_count'
            . $filtered . ' ORDER BY schedules.scheduled_for DESC, schedules.id DESC LIMIT 25 OFFSET ' . (($page - 1) * 25));
        $statement->execute($params);
        $items = array_map(static fn (array $row): array => [
            'id' => (int) $row['id'], 'campaign_id' => (int) $row['campaign_id'], 'campaign_name' => $row['campaign_name'],
            'type' => $row['schedule_type'], 'status' => $row['status'], 'scheduled_for' => app(CampaignScheduleDate::class)->campaignScheduleDate((string) $row['scheduled_for'], DATE_ATOM),
            'timezone' => 'America/Sao_Paulo', 'target_count' => (int) $row['target_count'],
            'created_at' => $row['created_at'], 'completed_at' => $row['completed_at'],
        ], $statement->fetchAll());
        return ['items' => $items, 'total' => (int) $count->fetchColumn(), 'page' => $page, 'timezone' => 'America/Sao_Paulo'];
    }

    /** @return array<string,mixed> */
    public function schedule(int $clientId, int $campaignId, string $type, int $scheduleId): array
    {
        if (!in_array($type, ['broadcast', 'poll', 'model_update'], true)) {
            throw new InvalidArgumentException('Tipo de agendamento inválido.');
        }
        $this->campaignOwned($clientId, $campaignId, McpScopes::READ_SCHEDULES);
        $table = $type === 'model_update' ? 'campaign_community_model_updates' : 'campaign_broadcasts';
        $extra = $type === 'model_update' ? '' : " AND delivery_mode = 'scheduled' AND poll_options_json IS " . ($type === 'poll' ? 'NOT NULL' : 'NULL');
        $statement = LegacyDb::connection()->prepare('SELECT id, campaign_id, status, scheduled_for, created_at, completed_at, target_count FROM ' . $table
            . ' WHERE id = :id AND campaign_id = :campaign_id AND scheduled_for IS NOT NULL' . $extra . ' LIMIT 1');
        $statement->execute(['id' => $scheduleId, 'campaign_id' => $campaignId]);
        $row = $statement->fetch();
        if (!is_array($row)) {
            throw new DomainException('Agendamento não encontrado.');
        }
        return ['id' => (int) $row['id'], 'campaign_id' => $campaignId, 'type' => $type, 'status' => $row['status'],
            'scheduled_for' => app(CampaignScheduleDate::class)->campaignScheduleDate((string) $row['scheduled_for'], DATE_ATOM),
            'timezone' => 'America/Sao_Paulo', 'target_count' => (int) $row['target_count'],
            'created_at' => $row['created_at'], 'completed_at' => $row['completed_at']];
    }

    /** @return array<string,mixed> */
    public function drafts(int $clientId, ?int $campaignId = null, ?string $type = null, int $page = 1): array
    {
        $this->context->requireClient($clientId, McpScopes::READ_CAMPAIGNS);
        if ($campaignId !== null) {
            $this->campaignOwned($clientId, $campaignId, McpScopes::READ_CAMPAIGNS);
        }
        if ($type !== null && !in_array($type, ['campaign', 'broadcast', 'model_update'], true)) {
            throw new InvalidArgumentException('Tipo de rascunho inválido.');
        }
        $source = "SELECT c.id, c.id AS campaign_id, c.name AS campaign_name, c.name AS title, c.created_at, c.updated_at, 'campaign' AS draft_type FROM campaigns c WHERE c.status = 'draft' "
            . "UNION ALL SELECT b.id, b.campaign_id, c.name, SUBSTR(b.message_text, 1, 160), b.created_at, b.updated_at, 'broadcast' FROM campaign_broadcasts b INNER JOIN campaigns c ON c.id = b.campaign_id WHERE b.status = 'draft' "
            . "UNION ALL SELECT m.id, m.campaign_id, c.name, m.model_name, m.created_at, m.updated_at, 'model_update' FROM campaign_community_model_updates m INNER JOIN campaigns c ON c.id = m.campaign_id WHERE m.status = 'draft'";
        $where = ['c.client_id = :client_id', 'EXISTS (SELECT 1 FROM effective_client_access eca WHERE eca.client_id = c.client_id AND eca.user_id = :user_id)'];
        $params = ['client_id' => $clientId, 'user_id' => $this->context->userId()];
        if ($campaignId !== null) {
            $where[] = 'd.campaign_id = :campaign_id';
            $params['campaign_id'] = $campaignId;
        }
        if ($type !== null) {
            $where[] = 'd.draft_type = :type';
            $params['type'] = $type;
        }
        $filtered = ' FROM (' . $source . ') d INNER JOIN campaigns c ON c.id = d.campaign_id WHERE ' . implode(' AND ', $where);
        $count = LegacyDb::connection()->prepare('SELECT COUNT(*)' . $filtered);
        $count->execute($params);
        $total = (int) $count->fetchColumn();
        $page = max(1, min(1000, $page));
        $statement = LegacyDb::connection()->prepare('SELECT d.id, d.campaign_id, d.campaign_name, d.title, d.created_at, d.updated_at, d.draft_type'
            . $filtered . ' ORDER BY d.updated_at DESC, d.id DESC LIMIT 25 OFFSET ' . (($page - 1) * 25));
        $statement->execute($params);
        return ['items' => $statement->fetchAll(), 'total' => $total, 'page' => $page];
    }

    /** @return array<string,mixed> */
    public function draft(int $clientId, int $campaignId, string $type, int $draftId): array
    {
        $campaign = $this->campaignOwned($clientId, $campaignId, McpScopes::READ_CAMPAIGNS);
        $value = match ($type) {
            'campaign' => $draftId === $campaignId && (string) $campaign['status'] === 'draft' ? [
                'name' => $campaign['name'], 'description' => $campaign['description'] ?? null,
                'created_at' => $campaign['created_at'], 'updated_at' => $campaign['updated_at'],
            ] : false,
            'broadcast' => app(CampaignRepository::class)->draftBroadcastForUser($draftId, $campaignId, $this->context->userId()),
            'model_update' => app(CampaignRepository::class)->communityTemplateDraftForUser($draftId, $campaignId, $this->context->userId()),
            default => throw new InvalidArgumentException('Tipo de rascunho inválido.'),
        };
        if (!is_array($value)) {
            throw new DomainException('Rascunho não encontrado.');
        }
        if ($type === 'broadcast') {
            $value['has_image'] = !empty($value['image_path']);
            $value['has_audio'] = !empty($value['audio_path']);
            $options = json_decode((string) ($value['poll_options_json'] ?? 'null'), true);
            $value['content_type'] = is_array($options) ? 'poll'
                : ($value['has_image'] ? 'image' : ($value['has_audio'] ? 'audio' : 'text'));
            if (is_array($options)) {
                $value['question'] = $value['message_text'];
                $value['options'] = $options;
                $value['selectable_count'] = (int) $value['poll_selectable_count'];
            }
            unset($value['poll_options_json'], $value['poll_selectable_count']);
            unset($value['image_path'], $value['audio_path']);
        } elseif ($type === 'model_update') {
            $value['has_image'] = !empty($value['model_image_path']);
            unset($value['model_image_path']);
        }
        return ['id' => $draftId, 'campaign_id' => $campaignId, 'type' => $type, 'content' => $value];
    }

    private function requireAccountScope(string $scope): void
    {
        if ($this->context->clientIds($scope) === []) {
            throw new DomainException('Nenhum cliente autorizado para esta integração.');
        }
    }

    private function requireWholeAccount(string $scope): void
    {
        $this->requireAccountScope($scope);
        $userId = $this->context->userId();
        $membership = app(AccountService::class)->membershipForUser($userId);
        $ownerId = $userId;
        if (is_array($membership)) {
            if ((string) $membership['status'] !== 'active'
                || ((string) $membership['role'] !== 'owner' && !(bool) $membership['all_clients'])) {
                throw new DomainException('Somente o proprietário ou membros com acesso a todos os clientes podem consultar a lista global pelo MCP.');
            }
            $ownerId = (int) $membership['owner_user_id'];
        }
        $query = LegacyDb::connection()->prepare('SELECT id FROM clients WHERE user_id = :user_id ORDER BY id');
        $query->execute(['user_id' => $ownerId]);
        $all = array_map('intval', $query->fetchAll(PDO::FETCH_COLUMN));
        $granted = $this->context->clientIds($scope);
        sort($granted, SORT_NUMERIC);
        if ($all === [] || $all !== $granted) {
            throw new DomainException('Autorize explicitamente todos os clientes da conta para consultar a lista global.');
        }
    }

    private function historicalReportCampaign(int $clientId, int $campaignId): void
    {
        $this->context->requireClient($clientId, McpScopes::READ_REPORTS);
        $campaign = app(CampaignRepository::class)->historicalForUser($campaignId, $this->context->userId());
        if (!is_array($campaign) || (int)$campaign['client_id'] !== $clientId) {
            throw new \Mcp\Exception\ToolCallException('Campanha histórica não autorizada para consultar relatórios.');
        }
    }

    /** @return array<mixed> */
    private function campaignOwned(int $clientId, int $campaignId, string $scope): array
    {
        $this->context->requireClient($clientId, $scope);
        $campaign = app(CampaignRepository::class)->forUser($campaignId, $this->context->userId());
        if (!is_array($campaign) || (int) $campaign['client_id'] !== $clientId) {
            throw new DomainException('Campanha não autorizada.');
        }
        return $campaign;
    }
}
