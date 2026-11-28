<?php

declare(strict_types=1);

namespace App\Domain\Reports;

use App\Domain\Clients\ClientService;
use Illuminate\Database\DatabaseManager;
use JsonException;
use LogicException;
use PDO;

final class ReportRepository
{
    /** @var list<string> */
    public const SECTIONS = [
        'summary',
        'analysis',
        'growth',
        'communities',
        'contacts',
        'broadcasts',
        'automations',
        'health',
        'incidents',
        'insights',
    ];

    public function __construct(
        private readonly DatabaseManager $db,
        private readonly ClientService $clients,
    ) {
    }

    /**
     * @param list<string> $sections
     */
    public function create(
        int $userId,
        int $clientId,
        ?int $campaignId,
        string $title,
        string $periodStart,
        string $periodEnd,
        array $sections,
    ): int {
        $client = $this->clients->findAccessible($clientId, $userId);
        if ($client === null) {
            throw new LogicException((string) __('reports.service.client_invalid'));
        }

        $campaignName = null;
        if ($campaignId !== null) {
            $campaign = $this->findCampaignOwned($campaignId, $clientId, $userId);
            if ($campaign === null) {
                throw new LogicException((string) __('reports.service.campaign_not_client'));
            }
            $campaignName = (string) $campaign['name'];
        }

        $normalizedSections = self::normalizeSections($sections);
        if ($normalizedSections === []) {
            throw new LogicException((string) __('reports.service.section_required'));
        }

        return (int) $this->db->connection()->table('performance_reports')->insertGetId([
            'public_id' => bin2hex(random_bytes(16)),
            'client_id' => $clientId,
            'campaign_id' => $campaignId,
            'campaign_name_snapshot' => $campaignName,
            'title' => mb_substr(trim($title), 0, 160),
            'period_start' => $periodStart,
            'period_end' => $periodEnd,
            'sections_json' => json_encode($normalizedSections, JSON_THROW_ON_ERROR),
            'status' => 'processing',
            'created_by' => $userId,
        ]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function allForUser(int $userId): array
    {
        $statement = $this->pdo()->prepare(
            'SELECT performance_reports.*, clients.name AS client_name, '
            . 'COALESCE(campaigns.name, performance_reports.campaign_name_snapshot) AS campaign_name '
            . 'FROM performance_reports '
            . 'INNER JOIN clients ON clients.id = performance_reports.client_id '
            . 'LEFT JOIN campaigns ON campaigns.id = performance_reports.campaign_id '
            . 'WHERE EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id) '
            . 'ORDER BY performance_reports.created_at DESC, performance_reports.id DESC LIMIT 100'
        );
        $statement->execute(['user_id' => $userId]);

        /** @var list<array<string, mixed>> $rows */
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);

        return $rows;
    }

    /**
     * History visible in the active client context. Campaign-less reports are
     * omitted here because the commercial hub is always campaign-scoped.
     *
     * @return list<array<string, mixed>>
     */
    public function allForClientOwned(int $clientId, int $userId): array
    {
        $statement = $this->pdo()->prepare(
            'SELECT performance_reports.*, clients.name AS client_name, '
            . 'COALESCE(campaigns.name, performance_reports.campaign_name_snapshot) AS campaign_name '
            . 'FROM performance_reports '
            . 'INNER JOIN clients ON clients.id = performance_reports.client_id '
            . 'INNER JOIN campaigns ON campaigns.id = performance_reports.campaign_id '
            . 'WHERE performance_reports.client_id = :client_id '
            . 'AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id) '
            . 'ORDER BY performance_reports.created_at DESC, performance_reports.id DESC LIMIT 100'
        );
        $statement->execute(['client_id' => $clientId, 'user_id' => $userId]);

        /** @var list<array<string, mixed>> $rows */
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);

        return $rows;
    }

    /**
     * Campanhas ativas (não excluídas) do cliente, as mais novas primeiro: as opções do formulário de relatório.
     *
     * @return list<array{id: int, name: string}>
     */
    public function campaignsForClientOwned(int $clientId, int $userId): array
    {
        $statement = $this->pdo()->prepare(
            'SELECT campaigns.id, campaigns.name FROM campaigns '
            . 'INNER JOIN clients ON clients.id = campaigns.client_id '
            . 'WHERE campaigns.client_id = :client_id AND campaigns.deleted_at IS NULL '
            . 'AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id) '
            . 'ORDER BY campaigns.created_at DESC, campaigns.id DESC'
        );
        $statement->execute(['client_id' => $clientId, 'user_id' => $userId]);

        $campaigns = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $campaigns[] = ['id' => (int) $row['id'], 'name' => (string) $row['name']];
        }

        return $campaigns;
    }

    /**
     * @return array{items: list<array<string, mixed>>, total: int}
     */
    public function paginateForCampaignOwned(
        int $clientId,
        int $campaignId,
        int $userId,
        int $page,
        int $perPage = 25,
    ): array {
        $page = max(1, $page);
        $perPage = max(1, min(50, $perPage));
        $where = ' FROM performance_reports r INNER JOIN campaigns c ON c.id = r.campaign_id '
            . 'WHERE r.client_id = :client_id AND r.campaign_id = :campaign_id '
            . 'AND EXISTS (SELECT 1 FROM effective_client_access eca WHERE eca.client_id = c.client_id AND eca.user_id = :user_id)';
        $params = ['client_id' => $clientId, 'campaign_id' => $campaignId, 'user_id' => $userId];

        $count = $this->pdo()->prepare('SELECT COUNT(*)' . $where);
        $count->execute($params);

        $offset = ($page - 1) * $perPage;
        $query = $this->pdo()->prepare(
            'SELECT r.id, r.title, r.status, r.created_at, r.period_start, r.period_end'
            . $where
            . ' ORDER BY r.created_at DESC, r.id DESC LIMIT ' . $perPage . ' OFFSET ' . $offset
        );
        $query->execute($params);

        /** @var list<array<string, mixed>> $items */
        $items = $query->fetchAll(PDO::FETCH_ASSOC);

        return ['items' => $items, 'total' => (int) $count->fetchColumn()];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findOwned(int $reportId, int $userId): ?array
    {
        $statement = $this->pdo()->prepare(
            'SELECT performance_reports.*, clients.name AS client_name, clients.user_id, '
            . 'COALESCE(campaigns.name, performance_reports.campaign_name_snapshot) AS campaign_name '
            . 'FROM performance_reports '
            . 'INNER JOIN clients ON clients.id = performance_reports.client_id '
            . 'LEFT JOIN campaigns ON campaigns.id = performance_reports.campaign_id '
            . 'WHERE performance_reports.id = :report_id '
            . 'AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id) '
            . 'LIMIT 1'
        );
        $statement->execute(['report_id' => $reportId, 'user_id' => $userId]);

        /** @var array<string, mixed>|false $row */
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findForSignedRender(int $reportId): ?array
    {
        $statement = $this->pdo()->prepare(
            'SELECT performance_reports.*, clients.name AS client_name, clients.user_id, '
            . 'COALESCE(campaigns.name, performance_reports.campaign_name_snapshot) AS campaign_name '
            . 'FROM performance_reports '
            . 'INNER JOIN clients ON clients.id = performance_reports.client_id '
            . 'LEFT JOIN campaigns ON campaigns.id = performance_reports.campaign_id '
            . 'WHERE performance_reports.id = :report_id AND performance_reports.status = :status '
            . 'LIMIT 1'
        );
        $statement->execute(['report_id' => $reportId, 'status' => 'completed']);

        /** @var array<string, mixed>|false $row */
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    public function markCompleted(int $reportId, int $userId): void
    {
        $this->updateState($reportId, $userId, 'completed', null);
    }

    public function markFailed(int $reportId, int $userId, string $technicalMessage): void
    {
        $this->updateState($reportId, $userId, 'failed', mb_substr($technicalMessage, 0, 240));
    }

    /**
     * @param array<string, mixed> $report
     * @return list<string>
     */
    public static function sections(array $report): array
    {
        $raw = $report['sections_json'] ?? '[]';
        if (is_array($raw)) {
            return self::normalizeSections($raw);
        }

        try {
            $decoded = json_decode((string) $raw, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return [];
        }

        return is_array($decoded) ? self::normalizeSections($decoded) : [];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findCampaignOwned(int $campaignId, int $clientId, int $userId): ?array
    {
        $statement = $this->pdo()->prepare(
            'SELECT campaigns.id, campaigns.name FROM campaigns '
            . 'INNER JOIN clients ON clients.id = campaigns.client_id '
            . 'WHERE campaigns.id = :campaign_id AND campaigns.client_id = :client_id '
            . 'AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = clients.id AND eca.user_id = :user_id) '
            . 'LIMIT 1'
        );
        $statement->execute(['campaign_id' => $campaignId, 'client_id' => $clientId, 'user_id' => $userId]);

        /** @var array<string, mixed>|false $row */
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    private function updateState(int $reportId, int $userId, string $status, ?string $error): void
    {
        $completedAt = $status === 'completed' ? gmdate('Y-m-d H:i:s') : null;
        $statement = $this->pdo()->prepare(
            'UPDATE performance_reports SET status = :status, error_summary = :error_summary, '
            . 'completed_at = :completed_at, updated_at = :updated_at '
            . 'WHERE id = :report_id '
            . 'AND client_id IN (SELECT client_id FROM effective_client_access WHERE user_id = :user_id)'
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

    /**
     * @param array<array-key, mixed> $sections
     * @return list<string>
     */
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

    private function pdo(): PDO
    {
        return $this->db->connection()->getPdo();
    }
}
