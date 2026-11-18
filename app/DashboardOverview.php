<?php

declare(strict_types=1);

/** Read-only, client-scoped data for the operational dashboard. */
final class DashboardOverview
{
    /** @return array<string, mixed> */
    public static function load(int $clientId, int $userId, string $plan, array $input): array
    {
        if (!is_array(ClientRepository::findOwned($clientId, $userId))) {
            throw new LogicException('Client access denied.');
        }

        // ClientOnboarding::forClient has already synchronized connection states.
        $accounts = WhatsAppAccountRepository::allForClientOwned($clientId, $userId);
        $campaigns = self::campaigns($clientId, $userId);
        $requestedId = filter_var($input['campaign'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $selected = null;
        foreach ($campaigns as $campaign) {
            if ((int) $campaign['id'] === $requestedId) {
                $selected = $campaign;
                break;
            }
        }
        $selected ??= $campaigns[0] ?? null;

        $period = self::period($input, $userId);
        $summary = CampaignRepository::summaryForUser($userId, $clientId);
        $automations = AutomationRepository::summaryForClient($clientId, $userId, $plan);
        $communityCount = self::scalar(
            'SELECT COUNT(DISTINCT catalog.group_jid) FROM whatsapp_group_catalog AS catalog '
            . 'INNER JOIN whatsapp_accounts AS account ON account.id = catalog.whatsapp_account_id '
            . "WHERE account.client_id = :client_id AND catalog.entity_type = 'community' AND catalog.availability_status = 'active'",
            ['client_id' => $clientId]
        );

        return [
            'accounts' => $accounts,
            'campaigns' => $campaigns,
            'selected' => $selected,
            'period' => $period,
            'general' => [
                'connected' => count(array_filter($accounts, static fn (array $row): bool => ($row['connection_status'] ?? null) === 'connected')),
                'accounts' => count($accounts),
                'campaigns' => (int) $summary['active'],
                'communities' => $communityCount,
                'automations' => (int) $automations['active'],
            ],
            'analytics' => $selected !== null ? self::analytics((int) $selected['id'], $clientId, $userId, $period) : null,
            'notifications' => self::notifications($accounts, $clientId),
            'activity' => self::activity($clientId),
        ];
    }

    /** @return list<array<string, mixed>> */
    private static function campaigns(int $clientId, int $userId): array
    {
        $cutoff = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify('-30 days')->format('Y-m-d H:i:sP');
        $statement = Database::connection()->prepare(
            'SELECT campaigns.id, campaigns.name, campaigns.status, campaigns.created_at, '
            . 'COUNT(DISTINCT community.id) AS community_count, '
            . "COALESCE(SUM(CASE WHEN community.status IN ('active','full') THEN community.member_count ELSE 0 END), 0) AS member_count, "
            . 'COALESCE(MAX(exits.departures), 0) AS departures_30d, '
            . 'SUM(CASE WHEN engagement.participant_count > 0 THEN engagement.average_score * engagement.participant_count ELSE 0 END) '
            . '/ NULLIF(SUM(COALESCE(engagement.participant_count, 0)), 0) AS engagement_score '
            . 'FROM campaigns LEFT JOIN campaign_community_instances AS community ON community.campaign_id = campaigns.id '
            . 'LEFT JOIN campaign_engagement_community_aggregates AS engagement ON engagement.community_instance_id = community.id AND engagement.campaign_id = campaigns.id '
            . "LEFT JOIN (SELECT events.campaign_id, COUNT(*) AS departures FROM campaign_community_member_events AS events INNER JOIN campaign_community_instances AS counted_community ON counted_community.id = events.community_instance_id AND counted_community.status IN ('active','full') WHERE events.event_type = 'remove' AND events.occurred_at >= :cutoff GROUP BY events.campaign_id) AS exits ON exits.campaign_id = campaigns.id "
            . 'WHERE campaigns.client_id = :client_id AND EXISTS '
            . '(SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = campaigns.client_id AND eca.user_id = :user_id) '
            . 'GROUP BY campaigns.id, campaigns.name, campaigns.status, campaigns.created_at '
            . "ORDER BY CASE WHEN campaigns.status = 'active' THEN 0 ELSE 1 END, campaigns.created_at DESC, campaigns.id DESC"
        );
        $statement->execute(['client_id' => $clientId, 'user_id' => $userId, 'cutoff' => $cutoff]);
        return $statement->fetchAll();
    }

    /** @return array<string, mixed> */
    public static function period(array $input, int $userId): array
    {
        $timezoneStatement = Database::connection()->prepare('SELECT timezone FROM user_settings WHERE user_id = :user_id');
        $timezoneStatement->execute(['user_id' => $userId]);
        $timezoneName = (string) ($timezoneStatement->fetchColumn() ?: 'America/Sao_Paulo');
        try {
            $timezone = new DateTimeZone($timezoneName);
        } catch (Throwable) {
            $timezone = new DateTimeZone('America/Sao_Paulo');
        }
        $today = new DateTimeImmutable('today', $timezone);
        $choice = is_string($input['period'] ?? null) ? $input['period'] : '30';
        if (!in_array($choice, ['7', '30', '90', 'custom'], true)) {
            $choice = '30';
        }
        $start = $today->modify('-' . ((int) ($choice === 'custom' ? 30 : $choice) - 1) . ' days');
        $end = $today;
        $invalid = false;
        if ($choice === 'custom') {
            $from = self::parseLocalDate($input['from'] ?? null, $timezone);
            $to = self::parseLocalDate($input['to'] ?? null, $timezone);
            if ($from !== null && $to !== null && $from <= $to && $to <= $today && $from >= $today->modify('-365 days')) {
                $start = $from;
                $end = $to;
            } else {
                $choice = '30';
                $invalid = true;
            }
        }
        return [
            'choice' => $choice,
            'invalid' => $invalid,
            'from' => $start->format('Y-m-d'),
            'to' => $end->format('Y-m-d'),
            'utc_from' => $start->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:sP'),
            'utc_to' => $end->modify('+1 day')->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:sP'),
            'timezone' => $timezone->getName(),
        ];
    }

    private static function parseLocalDate(mixed $value, DateTimeZone $timezone): ?DateTimeImmutable
    {
        if (!is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return null;
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, $timezone);
        return $date instanceof DateTimeImmutable && $date->format('Y-m-d') === $value ? $date : null;
    }

    /** @param array<string, mixed> $period @return array<string, mixed> */
    private static function analytics(int $campaignId, int $clientId, int $userId, array $period): array
    {
        $driver = Database::driver();
        $dayExpression = $driver === 'pgsql'
            ? 'DATE(events.occurred_at AT TIME ZONE :timezone)'
            : ($driver === 'mysql' ? 'DATE(CONVERT_TZ(events.occurred_at, \'+00:00\', :timezone))' : 'DATE(events.occurred_at)');
        $statement = Database::connection()->prepare(
            'SELECT ' . $dayExpression . ' AS event_day, events.event_type, COUNT(*) AS event_count '
            . 'FROM campaign_community_member_events AS events '
            . 'INNER JOIN campaign_community_instances AS community ON community.id = events.community_instance_id AND community.campaign_id = events.campaign_id '
            . 'INNER JOIN campaigns ON campaigns.id = events.campaign_id '
            . "WHERE events.campaign_id = :campaign_id AND campaigns.client_id = :client_id AND community.status IN ('active','full') "
            . 'AND events.occurred_at >= :utc_from AND events.occurred_at < :utc_to '
            . 'AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = campaigns.client_id AND eca.user_id = :user_id) '
            . 'GROUP BY event_day, events.event_type ORDER BY event_day'
        );
        $params = [
            'campaign_id' => $campaignId, 'client_id' => $clientId, 'user_id' => $userId,
            'utc_from' => $period['utc_from'], 'utc_to' => $period['utc_to'],
        ];
        if ($driver !== 'sqlite') {
            $params['timezone'] = $period['timezone'];
        }
        $statement->execute($params);
        $byDay = [];
        foreach ($statement->fetchAll() as $row) {
            $day = (string) $row['event_day'];
            if ($day !== '') {
                $byDay[$day][(string) $row['event_type']] = (int) $row['event_count'];
            }
        }
        $days = [];
        $entrances = 0;
        $exits = 0;
        $best = null;
        $worst = null;
        for ($cursor = new DateTimeImmutable($period['from']); $cursor <= new DateTimeImmutable($period['to']); $cursor = $cursor->modify('+1 day')) {
            $day = $cursor->format('Y-m-d');
            $add = (int) ($byDay[$day]['add'] ?? 0);
            $remove = (int) ($byDay[$day]['remove'] ?? 0);
            $days[] = ['date' => $day, 'add' => $add, 'remove' => $remove, 'members' => null];
            $entrances += $add;
            $exits += $remove;
            if ($add > 0 && ($best === null || $add > $best['count'])) {
                $best = ['date' => $day, 'count' => $add];
            }
            if ($remove > 0 && ($worst === null || $remove > $worst['count'])) {
                $worst = ['date' => $day, 'count' => $remove];
            }
        }
        $currentMembers = self::scalar(
            'SELECT COALESCE(SUM(community.member_count), 0) FROM campaign_community_instances AS community '
            . 'WHERE community.campaign_id = :campaign_id AND community.status IN (\'active\',\'full\')',
            ['campaign_id' => $campaignId]
        );
        // Match the existing campaign denominator: current participations + departures.
        $evasionBase = $currentMembers + $exits;
        $contacts = self::scalar(
            'SELECT COUNT(DISTINCT contact_campaigns.contact_id) FROM contact_campaigns '
            . 'INNER JOIN contacts ON contacts.id = contact_campaigns.contact_id '
            . 'WHERE contact_campaigns.source_campaign_id = :campaign_id AND contacts.client_id = :client_id '
            . 'AND contact_campaigns.first_seen_at >= :utc_from AND contact_campaigns.first_seen_at < :utc_to',
            ['campaign_id' => $campaignId, 'client_id' => $clientId, 'utc_from' => $period['utc_from'], 'utc_to' => $period['utc_to']]
        );
        return [
            'days' => $days, 'entrances' => $entrances, 'exits' => $exits, 'net' => $entrances - $exits,
            'members_now' => $currentMembers, 'evasion' => $evasionBase > 0 ? 100 * $exits / $evasionBase : 0.0,
            'best' => $best, 'worst' => $worst, 'contacts' => $contacts,
            'member_history_available' => false,
        ];
    }

    /** @param list<array<string,mixed>> $accounts @return list<array<string,mixed>> */
    private static function notifications(array $accounts, int $clientId): array
    {
        $notices = [];
        $disconnects = Database::connection()->prepare(
            "SELECT events.whatsapp_account_id, MAX(events.recorded_at) AS disconnected_at FROM whatsapp_connection_events AS events "
            . 'INNER JOIN whatsapp_accounts AS account ON account.id = events.whatsapp_account_id '
            . "WHERE account.client_id = :client_id AND events.status = 'disconnected' GROUP BY events.whatsapp_account_id"
        );
        $disconnects->execute(['client_id' => $clientId]);
        $disconnectedAt = [];
        foreach ($disconnects->fetchAll() as $row) {
            $disconnectedAt[(int) $row['whatsapp_account_id']] = (string) $row['disconnected_at'];
        }
        foreach ($accounts as $account) {
            if (($account['connection_status'] ?? null) === 'disconnected') {
                $notices[] = ['kind' => 'account', 'name' => (string) $account['display_name'], 'at' => $disconnectedAt[(int) $account['id']] ?? '', 'url' => '/numbers.php'];
            }
        }
        $statement = Database::connection()->prepare("SELECT id, name, updated_at FROM automations WHERE client_id = :client_id AND status = 'error' ORDER BY updated_at DESC LIMIT 4");
        $statement->execute(['client_id' => $clientId]);
        foreach ($statement->fetchAll() as $row) {
            $notices[] = ['kind' => 'automation', 'name' => (string) $row['name'], 'at' => (string) $row['updated_at'], 'url' => '/automation.php?automation=' . (int) $row['id']];
        }
        $statement = Database::connection()->prepare("SELECT id, name, updated_at FROM campaigns WHERE client_id = :client_id AND status = 'failed' ORDER BY updated_at DESC LIMIT 4");
        $statement->execute(['client_id' => $clientId]);
        foreach ($statement->fetchAll() as $row) {
            $notices[] = ['kind' => 'campaign', 'name' => (string) $row['name'], 'at' => (string) $row['updated_at'], 'url' => '/campaign.php?campaign=' . (int) $row['id']];
        }
        usort($notices, static fn (array $a, array $b): int => strcmp($b['at'], $a['at']));
        return array_slice($notices, 0, 5);
    }

    /** @return list<array<string,mixed>> */
    private static function activity(int $clientId): array
    {
        $statement = Database::connection()->prepare(
            "SELECT 'campaign' AS kind, id, name, created_at AS event_at FROM campaigns WHERE client_id = :campaign_client "
            . "UNION ALL SELECT 'automation' AS kind, id, name, created_at AS event_at FROM automations WHERE client_id = :automation_client "
            . "UNION ALL SELECT 'account' AS kind, id, display_name AS name, connected_at AS event_at FROM whatsapp_accounts WHERE client_id = :account_client AND connected_at IS NOT NULL "
            . "UNION ALL SELECT 'report' AS kind, id, title AS name, completed_at AS event_at FROM performance_reports WHERE client_id = :report_client AND status = 'completed' AND completed_at IS NOT NULL "
            . 'ORDER BY event_at DESC LIMIT 5'
        );
        $statement->execute(['campaign_client' => $clientId, 'automation_client' => $clientId, 'account_client' => $clientId, 'report_client' => $clientId]);
        return $statement->fetchAll();
    }

    /** @param array<string, int|string> $params */
    private static function scalar(string $sql, array $params): int
    {
        $statement = Database::connection()->prepare($sql);
        $statement->execute($params);
        return (int) ($statement->fetchColumn() ?: 0);
    }
}
