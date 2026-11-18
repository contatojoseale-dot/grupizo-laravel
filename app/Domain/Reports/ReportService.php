<?php

declare(strict_types=1);

namespace App\Domain\Reports;

use App\Domain\WhatsApp\WhatsAppAccountRepository;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\DatabaseManager;
use LogicException;
use PDO;
use Throwable;

/**
 * Consolidates metrics prior to rendering. Every query starts from the client_id
 * already authorized by ReportRepository and narrows to campaign_id when scoped,
 * preserving strict multi-tenant isolation.
 */
final class ReportService
{
    private DateTimeZone $localTimezone;

    public function __construct(
        private readonly DatabaseManager $db,
        private readonly WhatsAppAccountRepository $accounts,
        ?string $timezone = null,
    ) {
        $this->localTimezone = new DateTimeZone(self::resolveTimezoneName($timezone));
    }

    /**
     * @param array<string, mixed> $report
     * @return array<string, mixed>
     */
    public function generate(array $report): array
    {
        $clientId = (int) $report['client_id'];
        $userId = (int) $report['user_id'];
        $campaignId = isset($report['campaign_id']) ? (int) $report['campaign_id'] : null;
        $period = $this->window((string) $report['period_start'], (string) $report['period_end']);
        $sections = ReportRepository::sections($report);

        $summary = $this->coreMetrics($clientId, $campaignId, $period['start_utc'], $period['end_utc'], $userId);
        $previous = $this->coreMetrics($clientId, $campaignId, $period['previous_start_utc'], $period['start_utc'], $userId);
        foreach (['new_members', 'contacts_captured', 'messages_sent'] as $metric) {
            $summary[$metric . '_change'] = self::percentageChange((int) $summary[$metric], (int) $previous[$metric]);
        }

        $growth = $this->growth($clientId, $campaignId, $period);
        $communities = $this->communities($clientId, $campaignId, $period);
        $contacts = $this->contacts($clientId, $campaignId, $period, (int) $summary['new_members']);
        $broadcasts = $this->broadcasts($clientId, $campaignId, $period);
        $summary['average_community_occupancy'] = $communities['average_occupancy'];
        $summary['near_capacity_communities'] = $communities['near_capacity_count'];
        $summary['available_community_capacity'] = $communities['available_capacity'];
        $summary['average_members_per_community'] = (int) $summary['communities'] > 0
            ? round((int) $summary['current_members'] / (int) $summary['communities'], 1)
            : null;

        $analysis = [
            'retention_rate' => $summary['retention_rate'],
            'evasion_rate' => $summary['evasion_rate'],
            'capture_rate' => $contacts['capture_rate'],
            'send_rate' => $broadcasts['send_rate'],
            'average_community_occupancy' => $communities['average_occupancy'],
        ];
        $automations = $campaignId === null
            ? $this->automations($clientId, $period)
            : ['items' => [], 'executions' => 0, 'succeeded' => 0, 'failed' => 0, 'success_rate' => null];
        $health = $this->health($summary, $communities, $broadcasts, $automations);
        $incidents = $this->incidents($clientId, $campaignId, $period);
        $insights = $this->insights($summary, $growth, $communities, $contacts, $broadcasts);

        return [
            'meta' => [
                'id' => (int) $report['id'],
                'title' => (string) $report['title'],
                'client_name' => (string) $report['client_name'],
                'campaign_name' => ($report['campaign_name'] ?? null) ?: __('reports.service.all_campaigns'),
                'period_start' => (string) $report['period_start'],
                'period_end' => (string) $report['period_end'],
                'created_at' => (string) $report['created_at'],
            ],
            'selected_sections' => $sections,
            'summary' => $summary,
            'analysis' => $analysis,
            'growth' => $growth,
            'communities' => $communities,
            'contacts' => $contacts,
            'broadcasts' => $broadcasts,
            'automations' => $automations,
            'health' => $health,
            'incidents' => $incidents,
            'insights' => $insights,
            'availability' => [
                'summary' => true,
                'analysis' => count(array_filter($analysis, static fn (mixed $value): bool => $value !== null)) > 0,
                'growth' => array_sum($growth['members']) + array_sum($growth['exits']) + array_sum($growth['contacts']) > 0,
                'communities' => $communities['items'] !== [],
                'contacts' => (int) $contacts['captured'] > 0,
                'broadcasts' => (int) $broadcasts['processed'] > 0,
                'automations' => (int) $automations['executions'] > 0,
                'health' => true,
                'incidents' => $incidents !== [],
                'insights' => $insights !== [],
            ],
        ];
    }

    /**
     * @return array{start: string, end: string}
     */
    public static function resolvePeriod(
        string $preset,
        ?string $customStart = null,
        ?string $customEnd = null,
        ?string $timezoneName = null,
    ): array {
        $timezone = new DateTimeZone(self::resolveTimezoneName($timezoneName));
        $today = new DateTimeImmutable('today', $timezone);
        [$start, $end] = match ($preset) {
            'today' => [$today, $today],
            'yesterday' => [$today->modify('-1 day'), $today->modify('-1 day')],
            'last_7_days' => [$today->modify('-6 days'), $today],
            'this_month' => [$today->modify('first day of this month'), $today],
            'previous_month' => [$today->modify('first day of previous month'), $today->modify('last day of previous month')],
            'custom' => [self::parseDate((string) $customStart, $timezone), self::parseDate((string) $customEnd, $timezone)],
            default => [$today->modify('-29 days'), $today],
        };

        if ($start > $end) {
            throw new LogicException(__('reports.service.invalid_date_order'));
        }
        if ((int) $start->diff($end)->days > 731) {
            throw new LogicException(__('reports.service.period_too_long'));
        }
        if ($end > $today) {
            throw new LogicException(__('reports.service.future_end_date'));
        }

        return ['start' => $start->format('Y-m-d'), 'end' => $end->format('Y-m-d')];
    }

    /**
     * @return array<string, int|float|string|null>
     */
    private function coreMetrics(int $clientId, ?int $campaignId, string $start, string $end, int $userId): array
    {
        [$campaignWhere, $campaignParams] = self::campaignScope('campaigns', $campaignId, 'core');
        $base = ['client_id' => $clientId, 'start_at' => $start, 'end_at' => $end] + $campaignParams;

        $newMembers = $this->scalar(
            'SELECT COUNT(*) FROM campaign_community_member_events AS events '
            . 'INNER JOIN campaigns ON campaigns.id = events.campaign_id '
            . "WHERE campaigns.client_id = :client_id AND events.event_type = 'add' "
            . 'AND events.occurred_at >= :start_at AND events.occurred_at < :end_at' . $campaignWhere,
            $base,
        );
        $departures = $this->scalar(
            'SELECT COUNT(*) FROM campaign_community_member_events AS events '
            . 'INNER JOIN campaigns ON campaigns.id = events.campaign_id '
            . "WHERE campaigns.client_id = :client_id AND events.event_type = 'remove' "
            . 'AND events.occurred_at >= :start_at AND events.occurred_at < :end_at' . $campaignWhere,
            $base,
        );
        $contactsCaptured = $this->scalar(
            'SELECT COUNT(DISTINCT links.contact_id) FROM contact_campaigns AS links '
            . 'INNER JOIN campaigns ON campaigns.id = links.campaign_id '
            . 'WHERE campaigns.client_id = :client_id '
            . 'AND links.first_seen_at >= :start_at AND links.first_seen_at < :end_at' . $campaignWhere,
            $base,
        );
        $messagesSent = $this->scalar(
            'SELECT COUNT(*) FROM campaign_broadcast_targets AS targets '
            . 'INNER JOIN campaign_broadcasts AS broadcasts ON broadcasts.id = targets.broadcast_id '
            . 'INNER JOIN campaigns ON campaigns.id = broadcasts.campaign_id '
            . "WHERE campaigns.client_id = :client_id AND targets.status = 'sent' "
            . 'AND targets.sent_at >= :start_at AND targets.sent_at < :end_at' . $campaignWhere,
            $base,
        );
        $failedMessages = $this->scalar(
            'SELECT COUNT(*) FROM campaign_broadcast_targets AS targets '
            . 'INNER JOIN campaign_broadcasts AS broadcasts ON broadcasts.id = targets.broadcast_id '
            . 'INNER JOIN campaigns ON campaigns.id = broadcasts.campaign_id '
            . "WHERE campaigns.client_id = :client_id AND targets.status = 'failed' "
            . 'AND targets.updated_at >= :start_at AND targets.updated_at < :end_at' . $campaignWhere,
            $base,
        );
        $unconfirmedMessages = $this->scalar(
            'SELECT COUNT(*) FROM campaign_broadcast_targets AS targets '
            . 'INNER JOIN campaign_broadcasts AS broadcasts ON broadcasts.id = targets.broadcast_id '
            . 'INNER JOIN campaigns ON campaigns.id = broadcasts.campaign_id '
            . "WHERE campaigns.client_id = :client_id AND targets.status = 'unconfirmed' "
            . 'AND targets.updated_at >= :start_at AND targets.updated_at < :end_at' . $campaignWhere,
            $base,
        );

        $scopeOnly = ['client_scope' => $clientId] + ($campaignId === null ? [] : ['campaign_scope' => $campaignId]);
        $campaignOnly = $campaignId === null ? '' : ' AND campaigns.id = :campaign_scope';
        $communityCount = $this->scalar(
            'SELECT COUNT(*) FROM campaign_community_instances AS instances '
            . 'INNER JOIN campaigns ON campaigns.id = instances.campaign_id '
            . "WHERE campaigns.client_id = :client_scope AND instances.status IN ('active','full')" . $campaignOnly,
            $scopeOnly,
        );
        $communityMembers = $this->scalar(
            'SELECT COALESCE(SUM(instances.member_count), 0) FROM campaign_community_instances AS instances '
            . 'INNER JOIN campaigns ON campaigns.id = instances.campaign_id '
            . "WHERE campaigns.client_id = :client_scope AND instances.status IN ('active','full')" . $campaignOnly,
            $scopeOnly,
        );
        $currentMembers = $communityMembers;
        $evasionBase = $currentMembers + $departures;
        $evasionRate = $evasionBase > 0 ? round(($departures / $evasionBase) * 100, 1) : null;

        // In campaign reports, only the WhatsApp account linked to that campaign participates
        // in operational health so unrelated client numbers do not skew the score.
        if ($campaignId !== null) {
            $accounts = $this->rows(
                'SELECT whatsapp_accounts.connection_status FROM campaigns '
                . 'INNER JOIN whatsapp_accounts ON whatsapp_accounts.id = campaigns.whatsapp_account_id '
                . 'INNER JOIN clients ON clients.id = campaigns.client_id '
                . 'WHERE campaigns.id = :campaign_id AND campaigns.client_id = :client_id '
                . 'AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id) LIMIT 1',
                ['campaign_id' => $campaignId, 'client_id' => $clientId, 'user_id' => $userId],
            );
        } else {
            $accounts = $this->accounts->allForClientOwned($clientId, $userId);
        }

        $connected = count(array_filter(
            $accounts,
            static fn (array $account): bool => ($account['connection_status'] ?? null) === 'connected',
        ));
        $processed = $messagesSent + $failedMessages + $unconfirmedMessages;

        return [
            'new_members' => $newMembers,
            'current_members' => $currentMembers,
            'member_basis' => __('reports.service.active_communities'),
            'departures' => $departures,
            'net_member_growth' => $newMembers - $departures,
            'evasion_rate' => $evasionRate,
            'retention_rate' => $evasionRate === null ? null : round(100 - $evasionRate, 1),
            'contacts_captured' => $contactsCaptured,
            'communities' => $communityCount,
            'messages_sent' => $messagesSent,
            'messages_failed' => $failedMessages,
            'messages_unconfirmed' => $unconfirmedMessages,
            'send_rate' => $processed > 0 ? round(($messagesSent / $processed) * 100, 1) : null,
            'connected_numbers' => $connected,
            'total_numbers' => count($accounts),
        ];
    }

    /**
     * @param array<string, string> $period
     * @return array{
     *     labels: list<string>,
     *     members: list<int>,
     *     exits: list<int>,
     *     contacts: list<int>,
     *     total_members: int,
     *     total_exits: int,
     *     net_growth: int,
     *     daily_average: float,
     *     best_day: ?string,
     *     best_day_members: int
     * }
     */
    private function growth(int $clientId, ?int $campaignId, array $period): array
    {
        [$memberWhere, $memberParams] = self::campaignScope('campaigns', $campaignId, 'growth_members');
        $members = $this->rows(
            'SELECT DATE(events.occurred_at) AS day, COUNT(*) AS total FROM campaign_community_member_events AS events '
            . "INNER JOIN campaigns ON campaigns.id = events.campaign_id WHERE campaigns.client_id = :client_id AND events.event_type = 'add' "
            . 'AND events.occurred_at >= :start_at AND events.occurred_at < :end_at' . $memberWhere . ' GROUP BY DATE(events.occurred_at)',
            ['client_id' => $clientId, 'start_at' => $period['start_utc'], 'end_at' => $period['end_utc']] + $memberParams,
        );
        [$exitWhere, $exitParams] = self::campaignScope('campaigns', $campaignId, 'growth_exits');
        $exits = $this->rows(
            'SELECT DATE(events.occurred_at) AS day, COUNT(*) AS total FROM campaign_community_member_events AS events '
            . "INNER JOIN campaigns ON campaigns.id = events.campaign_id WHERE campaigns.client_id = :client_id AND events.event_type = 'remove' "
            . 'AND events.occurred_at >= :start_at AND events.occurred_at < :end_at' . $exitWhere . ' GROUP BY DATE(events.occurred_at)',
            ['client_id' => $clientId, 'start_at' => $period['start_utc'], 'end_at' => $period['end_utc']] + $exitParams,
        );
        [$contactWhere, $contactParams] = self::campaignScope('campaigns', $campaignId, 'growth_contacts');
        $contacts = $this->rows(
            'SELECT DATE(links.first_seen_at) AS day, COUNT(DISTINCT links.contact_id) AS total FROM contact_campaigns AS links '
            . 'INNER JOIN campaigns ON campaigns.id = links.campaign_id WHERE campaigns.client_id = :client_id '
            . 'AND links.first_seen_at >= :start_at AND links.first_seen_at < :end_at' . $contactWhere . ' GROUP BY DATE(links.first_seen_at)',
            ['client_id' => $clientId, 'start_at' => $period['start_utc'], 'end_at' => $period['end_utc']] + $contactParams,
        );

        $memberMap = self::dayMap($members);
        $exitMap = self::dayMap($exits);
        $contactMap = self::dayMap($contacts);
        $labels = [];
        $memberSeries = [];
        $exitSeries = [];
        $contactSeries = [];
        $cursor = new DateTimeImmutable($period['start_date'], $this->localTimezone);
        $last = new DateTimeImmutable($period['end_date'], $this->localTimezone);
        while ($cursor <= $last) {
            $key = $cursor->format('Y-m-d');
            $labels[] = $cursor->format('d/m');
            $memberSeries[] = $memberMap[$key] ?? 0;
            $exitSeries[] = $exitMap[$key] ?? 0;
            $contactSeries[] = $contactMap[$key] ?? 0;
            $cursor = $cursor->modify('+1 day');
        }
        $bestValue = $memberSeries === [] ? 0 : max($memberSeries);
        $bestIndex = $bestValue > 0 ? array_search($bestValue, $memberSeries, true) : false;
        $days = max(1, count($labels));

        return [
            'labels' => $labels,
            'members' => $memberSeries,
            'exits' => $exitSeries,
            'contacts' => $contactSeries,
            'total_members' => array_sum($memberSeries),
            'total_exits' => array_sum($exitSeries),
            'net_growth' => array_sum($memberSeries) - array_sum($exitSeries),
            'daily_average' => round(array_sum($memberSeries) / $days, 1),
            'best_day' => is_int($bestIndex) ? $labels[$bestIndex] : null,
            'best_day_members' => $bestValue,
        ];
    }

    /**
     * @param array<string, string> $period
     * @return array{
     *     items: list<array<string, mixed>>,
     *     top_growth: ?array<string, mixed>,
     *     top_contacts: ?array<string, mixed>,
     *     near_capacity: ?array<string, mixed>,
     *     hidden_count: int,
     *     average_occupancy: ?float,
     *     near_capacity_count: int,
     *     available_capacity: int,
     *     failed_count: int
     * }
     */
    private function communities(int $clientId, ?int $campaignId, array $period): array
    {
        $campaignCondition = $campaignId === null ? '' : ' AND campaigns.id = :campaign_id';
        $params = [
            'event_start' => $period['start_utc'],
            'event_end' => $period['end_utc'],
            'contact_start' => $period['start_utc'],
            'contact_end' => $period['end_utc'],
            'client_id' => $clientId,
        ];
        if ($campaignId !== null) {
            $params['campaign_id'] = $campaignId;
        }

        $all = $this->rows(
            'SELECT instances.id, instances.community_name AS name, instances.member_count AS members, instances.status, campaigns.group_capacity AS capacity, '
            . 'COALESCE(member_totals.new_members, 0) AS new_members, COALESCE(member_totals.departures, 0) AS departures, COALESCE(contact_totals.contacts, 0) AS contacts '
            . 'FROM campaign_community_instances AS instances INNER JOIN campaigns ON campaigns.id = instances.campaign_id '
            . "LEFT JOIN (SELECT community_instance_id, SUM(CASE WHEN event_type = 'add' THEN 1 ELSE 0 END) AS new_members, SUM(CASE WHEN event_type = 'remove' THEN 1 ELSE 0 END) AS departures FROM campaign_community_member_events "
            . 'WHERE occurred_at >= :event_start AND occurred_at < :event_end GROUP BY community_instance_id) AS member_totals ON member_totals.community_instance_id = instances.id '
            . 'LEFT JOIN (SELECT community_instance_id, COUNT(DISTINCT contact_id) AS contacts FROM contact_communities '
            . 'WHERE first_seen_at >= :contact_start AND first_seen_at < :contact_end GROUP BY community_instance_id) AS contact_totals ON contact_totals.community_instance_id = instances.id '
            . 'WHERE campaigns.client_id = :client_id' . $campaignCondition . ' ORDER BY new_members DESC, members DESC, instances.id ASC',
            $params,
        );
        foreach ($all as &$item) {
            $item['net_growth'] = (int) $item['new_members'] - (int) $item['departures'];
            $capacity = max(1, (int) $item['capacity']);
            $item['occupancy'] = min(100.0, round(((int) $item['members'] / $capacity) * 100, 1));
        }
        unset($item);

        $items = array_slice($all, 0, 10);
        $topGrowth = $items[0] ?? null;
        if (is_array($topGrowth) && (int) $topGrowth['new_members'] === 0) {
            $topGrowth = null;
        }
        $byContacts = $all;
        usort($byContacts, static fn (array $a, array $b): int => ((int) $b['contacts']) <=> ((int) $a['contacts']));
        $topContacts = $byContacts[0] ?? null;
        if (is_array($topContacts) && (int) $topContacts['contacts'] === 0) {
            $topContacts = null;
        }
        $operational = array_values(array_filter(
            $all,
            static fn (array $item): bool => in_array((string) $item['status'], ['active', 'full'], true),
        ));
        $nearCapacity = $operational;
        usort($nearCapacity, static fn (array $a, array $b): int => ((float) $b['occupancy']) <=> ((float) $a['occupancy']));
        $averageOccupancy = $operational === []
            ? null
            : round(array_sum(array_map(static fn (array $item): float => (float) $item['occupancy'], $operational)) / count($operational), 1);
        $availableCapacity = array_sum(array_map(
            static fn (array $item): int => max(0, (int) $item['capacity'] - (int) $item['members']),
            $operational,
        ));
        $nearCapacityCount = count(array_filter(
            $operational,
            static fn (array $item): bool => (float) $item['occupancy'] >= 90,
        ));
        $failedCount = count(array_filter(
            $all,
            static fn (array $item): bool => (string) $item['status'] === 'failed',
        ));

        return [
            'items' => $items,
            'top_growth' => $topGrowth,
            'top_contacts' => $topContacts,
            'near_capacity' => $nearCapacity[0] ?? null,
            'hidden_count' => max(0, count($all) - 10),
            'average_occupancy' => $averageOccupancy,
            'near_capacity_count' => $nearCapacityCount,
            'available_capacity' => $availableCapacity,
            'failed_count' => $failedCount,
        ];
    }

    /**
     * @param array<string, string> $period
     * @return array<string, mixed>
     */
    private function contacts(int $clientId, ?int $campaignId, array $period, int $newMembers): array
    {
        [$scope, $scopeParams] = self::campaignScope('campaigns', $campaignId, 'contacts');
        $params = ['client_id' => $clientId, 'start_at' => $period['start_utc'], 'end_at' => $period['end_utc']] + $scopeParams;
        $captured = $this->scalar(
            'SELECT COUNT(DISTINCT links.contact_id) FROM contact_campaigns AS links INNER JOIN campaigns ON campaigns.id = links.campaign_id '
            . 'WHERE campaigns.client_id = :client_id AND links.first_seen_at >= :start_at AND links.first_seen_at < :end_at' . $scope,
            $params,
        );
        $new = $this->scalar(
            'SELECT COUNT(DISTINCT contacts.id) FROM contacts INNER JOIN contact_campaigns AS links ON links.contact_id = contacts.id '
            . 'INNER JOIN campaigns ON campaigns.id = links.campaign_id WHERE campaigns.client_id = :client_id '
            . 'AND contacts.created_at >= :start_at AND contacts.created_at < :end_at' . $scope,
            $params,
        );
        $origins = $this->rows(
            'SELECT campaigns.name, COUNT(DISTINCT links.contact_id) AS total FROM contact_campaigns AS links '
            . 'INNER JOIN campaigns ON campaigns.id = links.campaign_id WHERE campaigns.client_id = :client_id '
            . 'AND links.first_seen_at >= :start_at AND links.first_seen_at < :end_at' . $scope
            . ' GROUP BY campaigns.id, campaigns.name ORDER BY total DESC LIMIT 8',
            $params,
        );

        return [
            'captured' => $captured,
            'new' => min($captured, $new),
            'existing' => max(0, $captured - $new),
            'capture_rate' => $newMembers > 0 ? min(100.0, round(($captured / $newMembers) * 100, 1)) : null,
            'origins' => $origins,
        ];
    }

    /**
     * @param array<string, string> $period
     * @return array<string, mixed>
     */
    private function broadcasts(int $clientId, ?int $campaignId, array $period): array
    {
        [$scope, $scopeParams] = self::campaignScope('campaigns', $campaignId, 'broadcasts');
        $params = ['client_id' => $clientId, 'start_at' => $period['start_utc'], 'end_at' => $period['end_utc']] + $scopeParams;
        $row = $this->row(
            "SELECT SUM(CASE WHEN targets.status = 'sent' THEN 1 ELSE 0 END) AS sent, "
            . "SUM(CASE WHEN targets.status = 'failed' THEN 1 ELSE 0 END) AS failed, "
            . "SUM(CASE WHEN targets.status = 'unconfirmed' THEN 1 ELSE 0 END) AS unconfirmed, COUNT(*) AS processed "
            . 'FROM campaign_broadcast_targets AS targets INNER JOIN campaign_broadcasts AS broadcasts ON broadcasts.id = targets.broadcast_id '
            . 'INNER JOIN campaigns ON campaigns.id = broadcasts.campaign_id WHERE campaigns.client_id = :client_id '
            . 'AND COALESCE(targets.sent_at, targets.updated_at) >= :start_at AND COALESCE(targets.sent_at, targets.updated_at) < :end_at' . $scope,
            $params,
        );
        $dailyRows = $this->rows(
            'SELECT DATE(targets.sent_at) AS day, COUNT(*) AS total FROM campaign_broadcast_targets AS targets '
            . 'INNER JOIN campaign_broadcasts AS broadcasts ON broadcasts.id = targets.broadcast_id INNER JOIN campaigns ON campaigns.id = broadcasts.campaign_id '
            . "WHERE campaigns.client_id = :client_id AND targets.status = 'sent' AND targets.sent_at >= :start_at AND targets.sent_at < :end_at" . $scope
            . ' GROUP BY DATE(targets.sent_at) ORDER BY day ASC',
            $params,
        );
        $sent = (int) ($row['sent'] ?? 0);
        $processed = (int) ($row['processed'] ?? 0);

        return [
            'sent' => $sent,
            'failed' => (int) ($row['failed'] ?? 0),
            'unconfirmed' => (int) ($row['unconfirmed'] ?? 0),
            'processed' => $processed,
            'send_rate' => $processed > 0 ? round(($sent / $processed) * 100, 1) : null,
            'daily' => array_map(
                static fn (array $item): array => ['label' => self::shortDate((string) $item['day']), 'value' => (int) $item['total']],
                $dailyRows,
            ),
        ];
    }

    /**
     * @param array<string, string> $period
     * @return array<string, mixed>
     */
    private function automations(int $clientId, array $period): array
    {
        $params = ['client_id' => $clientId, 'start_at' => $period['start_utc'], 'end_at' => $period['end_utc']];
        $items = $this->rows(
            "SELECT automations.name, COUNT(*) AS executions, SUM(CASE WHEN executions.status = 'succeeded' THEN 1 ELSE 0 END) AS succeeded, "
            . "SUM(CASE WHEN executions.status = 'failed' THEN 1 ELSE 0 END) AS failed FROM automation_executions AS executions "
            . 'INNER JOIN automations ON automations.id = executions.automation_id WHERE executions.client_id = :client_id '
            . 'AND executions.created_at >= :start_at AND executions.created_at < :end_at GROUP BY automations.id, automations.name ORDER BY executions DESC LIMIT 10',
            $params,
        );
        $executions = array_sum(array_map(static fn (array $item): int => (int) $item['executions'], $items));
        $succeeded = array_sum(array_map(static fn (array $item): int => (int) $item['succeeded'], $items));
        $failed = array_sum(array_map(static fn (array $item): int => (int) $item['failed'], $items));
        foreach ($items as &$item) {
            $total = max(1, (int) $item['executions']);
            $item['success_rate'] = round(((int) $item['succeeded'] / $total) * 100, 1);
        }
        unset($item);

        return [
            'items' => $items,
            'executions' => $executions,
            'succeeded' => $succeeded,
            'failed' => $failed,
            'success_rate' => $executions > 0 ? round(($succeeded / $executions) * 100, 1) : null,
        ];
    }

    /**
     * @param array<string, mixed> $summary
     * @param array<string, mixed> $communities
     * @param array<string, mixed> $broadcasts
     * @param array<string, mixed> $automations
     * @return array{score: int, indicators: list<array{tone: string, text: string}>}
     */
    private function health(array $summary, array $communities, array $broadcasts, array $automations): array
    {
        $disconnected = max(0, (int) $summary['total_numbers'] - (int) $summary['connected_numbers']);
        $failedCommunities = (int) $communities['failed_count'];
        $score = max(0, 100 - ($disconnected * 15) - ($failedCommunities * 8));
        if ((int) $broadcasts['processed'] > 0) {
            $score -= min(20, (int) round(((int) $broadcasts['failed'] / (int) $broadcasts['processed']) * 100));
        }
        if ((int) $automations['executions'] > 0) {
            $score -= min(15, (int) round(((int) $automations['failed'] / (int) $automations['executions']) * 100));
        }
        $score = max(0, min(100, $score));
        $indicators = [
            [
                'tone' => $disconnected === 0 ? 'good' : 'warning',
                'text' => $disconnected === 0
                    ? trans_choice('reports.service.connected_numbers', (int) $summary['connected_numbers'])
                    : trans_choice('reports.service.numbers_need_attention', $disconnected),
            ],
            [
                'tone' => $failedCommunities === 0 ? 'good' : 'warning',
                'text' => $failedCommunities === 0
                    ? trans_choice('reports.service.available_communities', (int) $summary['communities'])
                    : trans_choice('reports.service.unavailable_communities', $failedCommunities),
            ],
        ];
        if ((int) $broadcasts['processed'] > 0) {
            $indicators[] = [
                'tone' => (float) $broadcasts['send_rate'] >= 95 ? 'good' : 'warning',
                'text' => __('reports.service.confirmed_send_rate', ['rate' => number_format((float) $broadcasts['send_rate'], 1, ',', '.')]),
            ];
        }
        if ((int) $automations['executions'] > 0) {
            $indicators[] = [
                'tone' => (int) $automations['failed'] === 0 ? 'good' : 'warning',
                'text' => (int) $automations['failed'] === 0
                    ? __('reports.service.automations_without_failures')
                    : trans_choice('reports.service.automation_failures', (int) $automations['failed']),
            ];
        }

        return ['score' => $score, 'indicators' => $indicators];
    }

    /**
     * @param array<string, string> $period
     * @return list<array{date: string, title: string, description: string, tone: string}>
     */
    private function incidents(int $clientId, ?int $campaignId, array $period): array
    {
        $campaignCondition = $campaignId === null ? '' : ' AND campaigns.id = :campaign_id';
        $params = ['client_id' => $clientId, 'start_at' => $period['start_utc'], 'end_at' => $period['end_utc']];
        if ($campaignId !== null) {
            $params['campaign_id'] = $campaignId;
        }
        $rows = $this->rows(
            'SELECT broadcasts.updated_at AS happened_at, campaigns.name AS campaign_name, broadcasts.status FROM campaign_broadcasts AS broadcasts '
            . 'INNER JOIN campaigns ON campaigns.id = broadcasts.campaign_id WHERE campaigns.client_id = :client_id '
            . "AND broadcasts.status IN ('failed','partially_sent','unconfirmed') AND broadcasts.updated_at >= :start_at AND broadcasts.updated_at < :end_at"
            // Six incidents keep executive reading concise and avoid trailing alert-only PDF pages.
            . $campaignCondition . ' ORDER BY broadcasts.updated_at DESC LIMIT 6',
            $params,
        );

        return array_map(function (array $row): array {
            $status = (string) $row['status'];

            return [
                'date' => $this->dateTime((string) $row['happened_at']),
                'title' => $status === 'failed'
                    ? __('reports.service.broadcast_failed')
                    : ($status === 'partially_sent' ? __('reports.service.broadcast_partial') : __('reports.service.broadcast_pending')),
                'description' => __('reports.service.campaign_incident', ['campaign' => (string) $row['campaign_name']]),
                'tone' => $status === 'failed' ? 'danger' : 'warning',
            ];
        }, $rows);
    }

    /**
     * @param array<string, mixed> $summary
     * @param array<string, mixed> $growth
     * @param array<string, mixed> $communities
     * @param array<string, mixed> $contacts
     * @param array<string, mixed> $broadcasts
     * @return list<string>
     */
    private function insights(array $summary, array $growth, array $communities, array $contacts, array $broadcasts): array
    {
        $insights = [];
        $top = $communities['top_contacts'];
        if (is_array($top) && (int) $contacts['captured'] > 0 && (int) $top['contacts'] > 0) {
            $share = round(((int) $top['contacts'] / (int) $contacts['captured']) * 100);
            $insights[] = __('reports.service.top_contacts_insight', ['community' => (string) $top['name'], 'share' => $share]);
        }
        if ($growth['best_day'] !== null && (int) $growth['best_day_members'] > 0) {
            $insights[] = trans_choice('reports.service.growth_insight', (int) $growth['best_day_members'], [
                'day' => $growth['best_day'],
                'formatted_count' => number_format((int) $growth['best_day_members'], 0, ',', '.'),
            ]);
        }
        $near = $communities['near_capacity'];
        if (is_array($near) && (float) $near['occupancy'] >= 90) {
            $insights[] = __('reports.service.near_capacity_insight', [
                'community' => (string) $near['name'],
                'rate' => number_format((float) $near['occupancy'], 1, ',', '.'),
            ]);
        }
        if ((int) $broadcasts['processed'] > 0 && $broadcasts['send_rate'] !== null) {
            $insights[] = __('reports.service.send_rate_insight', [
                'rate' => number_format((float) $broadcasts['send_rate'], 1, ',', '.'),
            ]);
        }
        if ($summary['evasion_rate'] !== null) {
            $netGrowth = (int) $summary['net_member_growth'];
            $insights[] = trans_choice('reports.service.evasion_insight', abs($netGrowth), [
                'rate' => number_format((float) $summary['evasion_rate'], 1, ',', '.'),
                'balance' => number_format($netGrowth, 0, ',', '.'),
            ]);
        }
        if ($insights === [] && (int) $summary['new_members'] > 0) {
            $insights[] = trans_choice('reports.service.new_members_insight', (int) $summary['new_members'], [
                'formatted_count' => number_format((int) $summary['new_members'], 0, ',', '.'),
            ]);
        }

        return $insights;
    }

    /**
     * @return array<string, string>
     */
    private function window(string $startDate, string $endDate): array
    {
        $start = self::parseDate($startDate, $this->localTimezone);
        $end = self::parseDate($endDate, $this->localTimezone);
        if ($start > $end) {
            throw new LogicException(__('reports.service.invalid_period'));
        }
        $endExclusive = $end->modify('+1 day');
        $days = ((int) $start->diff($end)->days) + 1;
        $previousStart = $start->modify('-' . $days . ' days');
        $utc = new DateTimeZone('UTC');

        return [
            'start_date' => $start->format('Y-m-d'),
            'end_date' => $end->format('Y-m-d'),
            'start_utc' => $start->setTimezone($utc)->format('Y-m-d H:i:s'),
            'end_utc' => $endExclusive->setTimezone($utc)->format('Y-m-d H:i:s'),
            'previous_start_utc' => $previousStart->setTimezone($utc)->format('Y-m-d H:i:s'),
        ];
    }

    private static function parseDate(string $value, DateTimeZone $timezone): DateTimeImmutable
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, $timezone);
        $errors = DateTimeImmutable::getLastErrors();
        if (!$date || (is_array($errors) && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) || $date->format('Y-m-d') !== $value) {
            throw new LogicException(__('reports.service.invalid_dates'));
        }

        return $date;
    }

    /**
     * @return array{0: string, 1: array<string, int>}
     */
    private static function campaignScope(string $alias, ?int $campaignId, string $prefix): array
    {
        if ($campaignId === null) {
            return ['', []];
        }
        $key = $prefix . '_campaign_id';

        return [' AND ' . $alias . '.id = :' . $key, [$key => $campaignId]];
    }

    /**
     * @param array<string, int|string> $params
     */
    private function scalar(string $sql, array $params): int
    {
        $statement = $this->pdo()->prepare($sql);
        $statement->execute($params);

        return (int) $statement->fetchColumn();
    }

    /**
     * @param array<string, int|string> $params
     * @return array<string, mixed>
     */
    private function row(string $sql, array $params): array
    {
        $statement = $this->pdo()->prepare($sql);
        $statement->execute($params);

        /** @var array<string, mixed>|false $row */
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : [];
    }

    /**
     * @param array<string, int|string> $params
     * @return list<array<string, mixed>>
     */
    private function rows(string $sql, array $params): array
    {
        $statement = $this->pdo()->prepare($sql);
        $statement->execute($params);

        /** @var list<array<string, mixed>> $rows */
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);

        return $rows;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return array<string, int>
     */
    private static function dayMap(array $rows): array
    {
        $map = [];
        foreach ($rows as $row) {
            $map[(string) $row['day']] = (int) $row['total'];
        }

        return $map;
    }

    private static function percentageChange(int $current, int $previous): ?float
    {
        if ($previous === 0) {
            return $current === 0 ? 0.0 : null;
        }

        return round((($current - $previous) / $previous) * 100, 1);
    }

    private static function shortDate(string $value): string
    {
        try {
            return (new DateTimeImmutable($value))->format('d/m');
        } catch (Throwable) {
            return $value;
        }
    }

    private function dateTime(string $value): string
    {
        try {
            return (new DateTimeImmutable($value, new DateTimeZone('UTC')))
                ->setTimezone($this->localTimezone)
                ->format('d/m/Y · H:i');
        } catch (Throwable) {
            return $value;
        }
    }

    private static function resolveTimezoneName(?string $explicit): string
    {
        if (is_string($explicit) && trim($explicit) !== '') {
            return trim($explicit);
        }

        $configured = config('app.timezone');
        if (is_string($configured) && trim($configured) !== '' && strtoupper(trim($configured)) !== 'UTC') {
            return trim($configured);
        }

        return 'America/Sao_Paulo';
    }

    private function pdo(): PDO
    {
        return $this->db->connection()->getPdo();
    }
}
