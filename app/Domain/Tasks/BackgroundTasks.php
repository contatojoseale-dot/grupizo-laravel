<?php

declare(strict_types=1);

namespace App\Domain\Tasks;

use App\Domain\Campaigns\CampaignOperationalState;
use App\Domain\Campaigns\OperationProgress;
use App\Support\LegacyDb;
use PDO;
use Throwable;

/**
 * Central de tarefas: operações longas do usuário que rodam fora da requisição (hoje, disparos e enquetes enviados
 * pelo conector), com o progresso que o backend registra. Só leitura. Mostra apenas campanhas de clientes que o
 * usuário acessa (effective_client_access) e, havendo cliente selecionado, só as dele.
 *
 * @phpstan-type Task array{id: string, kind: string, state: string, status: string, campaign_id: int, campaign_name: string, total: int, processed: int, succeeded: int, failed: int, unconfirmed: int, scheduled_for: ?string, updated_at: string}
 */
final class BackgroundTasks
{
    public const LIMIT = 20;

    /** Disparos que ainda vão rodar ou estão rodando aparecem sempre; os terminados, por este período. */
    private const RECENT_HOURS = 24;

    /** No máximo estes disparos em andamento consultam o conector ao vivo por chamada (o resto usa o que já foi gravado). */
    private const LIVE_LOOKUPS = 5;

    /** Consulta ao vivo mais lenta que isso indica conector com problema: as seguintes usam o progresso gravado. */
    private const SLOW_LOOKUP_SECONDS = 1.5;

    private const STATE_BY_STATUS = [
        'scheduled' => 'queued',
        'sending' => 'running',
        'retrying' => 'running',
        'completed' => 'completed',
        'partially_sent' => 'issues',
        'unconfirmed' => 'issues',
        'failed' => 'failed',
        'cancelled' => 'failed',
    ];

    public function __construct(
        private readonly OperationProgress $progress,
        private readonly CampaignOperationalState $operationalState,
    ) {
    }

    /**
     * @return list<Task>
     */
    public function recentForUser(int $userId, ?int $clientId): array
    {
        if ($userId < 1) {
            return [];
        }

        $rows = $this->broadcasts($userId, $clientId);
        $counts = $this->targetCounts(array_map(static fn (array $row): int => (int) $row['id'], $rows));

        $tasks = [];
        $liveLookups = 0;
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $status = (string) $row['status'];
            $state = self::STATE_BY_STATUS[$status] ?? 'running';
            $progress = $this->persistedProgress((int) $row['target_count'], $counts[$id] ?? []);
            if ($state === 'running' && $liveLookups < self::LIVE_LOOKUPS) {
                $liveLookups++;
                $startedAt = microtime(true);
                $progress = $this->liveProgress($id, (int) $row['campaign_id'], $userId) ?? $progress;
                if (microtime(true) - $startedAt > self::SLOW_LOOKUP_SECONDS) {
                    $liveLookups = self::LIVE_LOOKUPS;
                }
            }

            $tasks[] = [
                'id' => 'broadcast-' . $id,
                'kind' => (bool) $row['is_poll'] ? 'poll' : 'broadcast',
                'state' => $state,
                'status' => $status,
                'campaign_id' => (int) $row['campaign_id'],
                'campaign_name' => (string) $row['campaign_name'],
                ...$progress,
                'scheduled_for' => is_string($row['scheduled_for'] ?? null) ? $row['scheduled_for'] : null,
                'updated_at' => (string) $row['updated_at'],
            ];
        }

        return $tasks;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function broadcasts(int $userId, ?int $clientId): array
    {
        $parameters = ['user_id' => $userId, 'limit' => self::LIMIT];
        $clientFilter = '';
        if ($clientId !== null) {
            $clientFilter = ' AND campaigns.client_id = :client_id';
            $parameters['client_id'] = $clientId;
        }
        $statement = LegacyDb::connection()->prepare(
            'SELECT b.id, b.campaign_id, campaigns.name AS campaign_name, b.status, b.target_count, '
            . '(b.poll_options_json IS NOT NULL) AS is_poll, b.scheduled_for, b.updated_at '
            . 'FROM campaign_broadcasts b INNER JOIN campaigns ON campaigns.id = b.campaign_id '
            . "WHERE b.status <> 'draft' AND (b.status IN ('scheduled', 'sending', 'retrying') "
            . 'OR b.updated_at >= :since) '
            . 'AND ' . $this->operationalState->sqlPredicate() . $clientFilter
            . ' AND EXISTS (SELECT 1 FROM effective_client_access AS eca WHERE eca.client_id = campaigns.client_id AND eca.user_id = :user_id) '
            . 'ORDER BY b.updated_at DESC, b.id DESC LIMIT :limit'
        );
        foreach ($parameters as $name => $value) {
            $statement->bindValue($name, $value, PDO::PARAM_INT);
        }
        $statement->bindValue('since', gmdate('Y-m-d H:i:sP', time() - self::RECENT_HOURS * 3600));
        $statement->execute();

        /** @var list<array<string, mixed>> $rows */
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);

        return $rows;
    }

    /**
     * Uma consulta para todos os disparos da lista: quantos destinos em cada status.
     *
     * @param list<int> $broadcastIds
     * @return array<int, array<string, int>>
     */
    private function targetCounts(array $broadcastIds): array
    {
        if ($broadcastIds === []) {
            return [];
        }
        $placeholders = implode(', ', array_fill(0, count($broadcastIds), '?'));
        $statement = LegacyDb::connection()->prepare(
            "SELECT broadcast_id, status, COUNT(*) AS total FROM campaign_broadcast_targets WHERE broadcast_id IN ({$placeholders}) GROUP BY broadcast_id, status"
        );
        $statement->execute($broadcastIds);

        $counts = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $counts[(int) $row['broadcast_id']][(string) $row['status']] = (int) $row['total'];
        }

        return $counts;
    }

    /**
     * @param array<string, int> $statusCounts
     * @return array{total: int, processed: int, succeeded: int, failed: int, unconfirmed: int}
     */
    private function persistedProgress(int $targetCount, array $statusCounts): array
    {
        $result = ['confirmed' => 0, 'failed' => 0, 'unconfirmed' => 0, 'pending' => 0];
        foreach ($statusCounts as $status => $count) {
            $result[OperationProgress::targetResult($status)] += $count;
        }
        $total = max($targetCount, array_sum($result));

        return [
            'total' => $total,
            'processed' => min($total, $result['confirmed'] + $result['failed'] + $result['unconfirmed']),
            'succeeded' => $result['confirmed'],
            'failed' => $result['failed'],
            'unconfirmed' => $result['unconfirmed'],
        ];
    }

    /**
     * Disparo em andamento: o conector sabe o resultado de cada Comunidade antes de ele ser gravado no banco.
     *
     * @return array{total: int, processed: int, succeeded: int, failed: int, unconfirmed: int}|null
     */
    private function liveProgress(int $broadcastId, int $campaignId, int $userId): ?array
    {
        try {
            $live = $this->progress->for('broadcast', (string) $broadcastId, $campaignId, $userId);
        } catch (Throwable) {
            // Conector fora do ar ou disparo removido entre as duas consultas: vale o progresso gravado no banco.
            return null;
        }

        return [
            'total' => $live['total'],
            'processed' => $live['processed'],
            'succeeded' => $live['succeeded'],
            'failed' => $live['failed'],
            'unconfirmed' => $live['unconfirmed'],
        ];
    }
}
