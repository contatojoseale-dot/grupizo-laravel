<?php

declare(strict_types=1);

final class ReportRepository
{
    public const SECTIONS = [
        'summary', 'analysis', 'growth', 'communities', 'contacts',
        'broadcasts', 'automations', 'health', 'incidents', 'insights',
    ];

    /** @param list<string> $sections */
    public static function create(
        int $userId,
        int $clientId,
        ?int $campaignId,
        string $title,
        string $periodStart,
        string $periodEnd,
        array $sections,
    ): int {
        $client = ClientRepository::findOwned($clientId, $userId);
        if (!is_array($client)) {
            throw new LogicException('Selecione um cliente válido.');
        }

        $campaignName = null;
        if ($campaignId !== null) {
            $campaign = self::findCampaignOwned($campaignId, $clientId, $userId);
            if (!is_array($campaign)) {
                throw new LogicException('A campanha selecionada não pertence a este cliente.');
            }
            $campaignName = (string) $campaign['name'];
        }

        $sections = self::normalizeSections($sections);
        if ($sections === []) {
            throw new LogicException('Escolha pelo menos uma seção para o relatório.');
        }

        $statement = Database::connection()->prepare(
            'INSERT INTO performance_reports (public_id, client_id, campaign_id, campaign_name_snapshot, title, period_start, period_end, sections_json, status, created_by) '
            . 'VALUES (:public_id, :client_id, :campaign_id, :campaign_name_snapshot, :title, :period_start, :period_end, :sections_json, :status, :created_by)'
        );
        $statement->execute([
            'public_id' => bin2hex(random_bytes(16)),
            'client_id' => $clientId,
            'campaign_id' => $campaignId,
            'campaign_name_snapshot' => $campaignName,
            'title' => mb_substr(trim($title), 0, 160),
            'period_start' => $periodStart,
            'period_end' => $periodEnd,
            'sections_json' => json_encode($sections, JSON_THROW_ON_ERROR),
            'status' => 'processing',
            'created_by' => $userId,
        ]);

        return (int) Database::lastInsertId();
    }

    /** @return list<array<string,mixed>> */
    public static function allForUser(int $userId): array
    {
        $statement = Database::connection()->prepare(
            'SELECT performance_reports.*, clients.name AS client_name, '
            . 'COALESCE(campaigns.name, performance_reports.campaign_name_snapshot) AS campaign_name '
            . 'FROM performance_reports INNER JOIN clients ON clients.id = performance_reports.client_id '
            . 'LEFT JOIN campaigns ON campaigns.id = performance_reports.campaign_id '
            . 'WHERE EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id) ORDER BY performance_reports.created_at DESC, performance_reports.id DESC LIMIT 100'
        );
        $statement->execute(['user_id' => $userId]);
        return $statement->fetchAll();
    }

    /**
     * Histórico visível no contexto do cliente ativo. Relatórios sem campanha
     * não aparecem aqui porque a central comercial é sempre orientada a uma
     * campanha específica.
     *
     * @return list<array<string,mixed>>
     */
    public static function allForClientOwned(int $clientId, int $userId): array
    {
        $statement = Database::connection()->prepare(
            'SELECT performance_reports.*, clients.name AS client_name, '
            . 'COALESCE(campaigns.name, performance_reports.campaign_name_snapshot) AS campaign_name '
            . 'FROM performance_reports INNER JOIN clients ON clients.id = performance_reports.client_id '
            . 'INNER JOIN campaigns ON campaigns.id = performance_reports.campaign_id '
            . 'WHERE performance_reports.client_id = :client_id AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id) '
            . 'ORDER BY performance_reports.created_at DESC, performance_reports.id DESC LIMIT 100'
        );
        $statement->execute(['client_id' => $clientId, 'user_id' => $userId]);
        return $statement->fetchAll();
    }

    /** @return array{items:list<array<string,mixed>>,total:int} */
    public static function paginateForCampaignOwned(int $clientId, int $campaignId, int $userId, int $page, int $perPage = 25): array
    {
        $page = max(1, $page);
        $perPage = max(1, min(50, $perPage));
        $where = ' FROM performance_reports r INNER JOIN campaigns c ON c.id = r.campaign_id '
            . 'WHERE r.client_id = :client_id AND r.campaign_id = :campaign_id '
            . 'AND EXISTS (SELECT 1 FROM effective_client_access eca WHERE eca.client_id = c.client_id AND eca.user_id = :user_id)';
        $params = ['client_id' => $clientId, 'campaign_id' => $campaignId, 'user_id' => $userId];
        $count = Database::connection()->prepare('SELECT COUNT(*)' . $where);
        $count->execute($params);
        $query = Database::connection()->prepare('SELECT r.id, r.title, r.status, r.created_at, r.period_start, r.period_end'
            . $where . ' ORDER BY r.created_at DESC, r.id DESC LIMIT ' . $perPage . ' OFFSET ' . (($page - 1) * $perPage));
        $query->execute($params);
        return ['items' => $query->fetchAll(), 'total' => (int) $count->fetchColumn()];
    }

    /** @return array<string,mixed>|false */
    public static function findOwned(int $reportId, int $userId): array|false
    {
        $statement = Database::connection()->prepare(
            'SELECT performance_reports.*, clients.name AS client_name, clients.user_id, '
            . 'COALESCE(campaigns.name, performance_reports.campaign_name_snapshot) AS campaign_name '
            . 'FROM performance_reports INNER JOIN clients ON clients.id = performance_reports.client_id '
            . 'LEFT JOIN campaigns ON campaigns.id = performance_reports.campaign_id '
            . 'WHERE performance_reports.id = :report_id AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id) LIMIT 1'
        );
        $statement->execute(['report_id' => $reportId, 'user_id' => $userId]);
        return $statement->fetch();
    }

    /** @return array<string,mixed>|false */
    public static function findForSignedRender(int $reportId): array|false
    {
        $statement = Database::connection()->prepare(
            'SELECT performance_reports.*, clients.name AS client_name, clients.user_id, '
            . 'COALESCE(campaigns.name, performance_reports.campaign_name_snapshot) AS campaign_name '
            . 'FROM performance_reports INNER JOIN clients ON clients.id = performance_reports.client_id '
            . 'LEFT JOIN campaigns ON campaigns.id = performance_reports.campaign_id '
            . 'WHERE performance_reports.id = :report_id AND performance_reports.status = :status LIMIT 1'
        );
        $statement->execute(['report_id' => $reportId, 'status' => 'completed']);
        return $statement->fetch();
    }

    public static function markCompleted(int $reportId, int $userId): void
    {
        self::updateState($reportId, $userId, 'completed', null);
    }

    public static function markFailed(int $reportId, int $userId, string $technicalMessage): void
    {
        self::updateState($reportId, $userId, 'failed', mb_substr($technicalMessage, 0, 240));
    }

    /** @return list<string> */
    public static function sections(array $report): array
    {
        try {
            $decoded = json_decode((string) ($report['sections_json'] ?? '[]'), true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return [];
        }
        return is_array($decoded) ? self::normalizeSections($decoded) : [];
    }

    /** @return array<string,mixed>|false */
    private static function findCampaignOwned(int $campaignId, int $clientId, int $userId): array|false
    {
        $statement = Database::connection()->prepare(
            'SELECT campaigns.id, campaigns.name FROM campaigns INNER JOIN clients ON clients.id = campaigns.client_id '
            . 'WHERE campaigns.id = :campaign_id AND campaigns.client_id = :client_id AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id) LIMIT 1'
        );
        $statement->execute(['campaign_id' => $campaignId, 'client_id' => $clientId, 'user_id' => $userId]);
        return $statement->fetch();
    }

    private static function updateState(int $reportId, int $userId, string $status, ?string $error): void
    {
        $completedAt = $status === 'completed' ? gmdate('Y-m-d H:i:s') : null;
        $statement = Database::connection()->prepare(
            'UPDATE performance_reports SET status = :status, error_summary = :error_summary, completed_at = :completed_at, updated_at = :updated_at '
            . 'WHERE id = :report_id AND client_id IN (SELECT client_id FROM effective_client_access WHERE user_id = :user_id)'
        );
        $statement->execute([
            'status' => $status,
            'error_summary' => $error,
            'completed_at' => $completedAt,
            'updated_at' => gmdate('Y-m-d H:i:s'),
            'report_id' => $reportId,
            'user_id' => $userId,
        ]);
    }

    /** @param array<mixed> $sections @return list<string> */
    private static function normalizeSections(array $sections): array
    {
        $normalized = [];
        foreach ($sections as $section) {
            if (is_string($section) && in_array($section, self::SECTIONS, true) && !in_array($section, $normalized, true)) {
                $normalized[] = $section;
            }
        }
        return $normalized;
    }
}
