<?php

declare(strict_types=1);

namespace App\Domain\Campaigns;

use App\Domain\WhatsApp\WhatsAppConnector;
use App\Support\LegacyDb;
use DomainException;
use InvalidArgumentException;
use PDO;
use Throwable;

/**
 * Progresso ao vivo de uma operação feita em várias Comunidades, no formato do modal de progresso: disparos (texto,
 * imagem, áudio e enquetes), edições do modelo e configuração das Comunidades. Só leitura: nunca inicia, repete ou
 * altera uma operação. Porte de app/OperationProgress.php do original.
 *
 * @phpstan-type Progress array{type: string, total: int, processed: int, succeeded: int, failed: int, unconfirmed: int, terminal: bool, status: string}
 */
final class OperationProgress
{
    private const TERMINAL_JOB = ['completed', 'partially_sent', 'unconfirmed', 'failed', 'cancelled'];

    public function __construct(
        private readonly CampaignRepository $campaigns,
        private readonly WhatsAppConnector $connector,
        private readonly CampaignCommunityConfigurationWorkflow $configurations,
    ) {
    }

    /** @return Progress */
    public function for(string $type, string $id, int $campaignId, int $userId): array
    {
        if (!is_array($this->campaigns->forUser($campaignId, $userId))) {
            throw new DomainException('Campanha não autorizada.');
        }

        return match ($type) {
            'broadcast' => $this->broadcast((int) $id, $campaignId),
            'model' => $this->model($id, $campaignId, $userId),
            'configuration' => $this->configuration($id, $campaignId),
            default => throw new InvalidArgumentException('Tipo de operação inválido.'),
        };
    }

    /** @return Progress */
    private function broadcast(int $id, int $campaignId): array
    {
        $query = LegacyDb::connection()->prepare('SELECT b.status, b.target_count, b.retry_operation_id, w.connection_id FROM campaign_broadcasts b '
            . 'LEFT JOIN whatsapp_accounts w ON w.id = b.whatsapp_account_id WHERE b.id = :id AND b.campaign_id = :campaign');
        $query->execute(['id' => $id, 'campaign' => $campaignId]);
        $row = $query->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            throw new DomainException('Disparo não encontrado.');
        }
        $total = (int) $row['target_count'];
        $status = (string) $row['status'];
        $storedTerminal = in_array($status, self::TERMINAL_JOB, true);
        $retryOperationId = is_string($row['retry_operation_id'] ?? null) ? $row['retry_operation_id'] : '';
        $live = null;
        if (is_string($row['connection_id'] ?? null) && trim($row['connection_id']) !== '') {
            // Depois de uma nova tentativa, a operação ao vivo é o reenvio só das Comunidades que falharam.
            try {
                $live = $this->connector->broadcastOperationStatus(rtrim($row['connection_id']), $retryOperationId !== '' ? $retryOperationId : 'campaign-broadcast-' . $id);
            } catch (Throwable) {
                $live = null;
            }
        }
        if (is_array($live)) {
            $liveTotal = is_array($live['communityIds'] ?? null) ? count($live['communityIds']) : 0;
            $total = $retryOperationId !== '' ? max(1, $liveTotal) : max($total, $liveTotal);
            $liveStatus = is_string($live['status'] ?? null) ? $live['status'] : '';

            $progress = $this->fromResults('broadcast', $total, $this->resultList($live['results'] ?? null), $liveStatus, $storedTerminal);
            $progress['terminal'] = $storedTerminal;

            return $progress;
        }
        // Conector fora do ar: vale o resultado de cada Comunidade que o retorno dele já gravou.
        $targets = LegacyDb::connection()->prepare('SELECT status FROM campaign_broadcast_targets WHERE broadcast_id = :id');
        $targets->execute(['id' => $id]);
        $results = array_map(static fn (mixed $status): array => ['status' => self::targetResult((string) $status)], $targets->fetchAll(PDO::FETCH_COLUMN));
        $progress = $this->fromResults('broadcast', $total, $results, $status, $storedTerminal);
        $progress['terminal'] = $storedTerminal;

        return $progress;
    }

    /** @return Progress */
    private function model(string $operationId, int $campaignId, int $userId): array
    {
        $query = LegacyDb::connection()->prepare('SELECT stage, new_job_id, snapshot_json, receipt_json, last_error FROM campaign_model_transitions '
            . 'WHERE operation_id = :id AND campaign_id = :campaign AND user_id = :user');
        $query->execute(['id' => $operationId, 'campaign' => $campaignId, 'user' => $userId]);
        $row = $query->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            throw new DomainException('Operação não encontrada.');
        }
        $snapshot = $this->decode($row['snapshot_json'] ?? null);
        $total = is_array($snapshot['targets'] ?? null) ? count($snapshot['targets']) : 0;
        $receipt = $this->decode($row['receipt_json'] ?? null);
        $stage = (string) $row['stage'];

        if ($stage === 'failed') {
            if ($row['last_error'] === WhatsAppConnector::MODEL_REJECTED_BEFORE_RESERVATION) {
                return $this->fromResults('model', $total, [], 'rejected_before_reservation', true);
            }

            return $this->fromResults('model', $total, array_fill(0, $total, ['status' => 'failed']), 'failed', true);
        }
        if ($stage === 'completed' && $row['new_job_id'] === null) {
            return $this->fromResults('model', $total, array_fill(0, $total, ['status' => 'confirmed']), $stage, true);
        }

        // Wait for the job receipt saved after the worker synchronizes the campaign and its cards.
        $receiptStatus = (string) ($receipt['status'] ?? $stage);
        if ($stage === 'completed' && in_array($receiptStatus, ['completed', 'partially_completed', 'failed', 'unconfirmed'], true)) {
            return $this->fromResults('model', $total, $this->resultList($receipt['results'] ?? null), $receiptStatus, true);
        }

        $live = null;
        if ($total > 0 && is_string($snapshot['connection_id'] ?? null)) {
            try {
                $live = $this->connector->communityModelOperationStatus($snapshot['connection_id'], $operationId);
            } catch (Throwable) {
                $live = null;
            }
        }

        if (!is_array($live) && $stage === 'create_uncertain' && $receipt === []) {
            return $this->fromResults('model', $total, array_fill(0, $total, ['status' => 'unconfirmed']), $stage, true);
        }

        $progress = $this->fromResults(
            'model',
            $total,
            $this->resultList($live['results'] ?? $receipt['results'] ?? null),
            (string) ($live['status'] ?? $receiptStatus),
            false
        );
        $progress['terminal'] = false;

        return $progress;
    }

    /** @return Progress */
    private function configuration(string $operationId, int $campaignId): array
    {
        $result = $this->configurations->result($operationId);
        if ((int) $result['campaign_id'] !== $campaignId) {
            throw new DomainException('Operação não encontrada.');
        }
        $communities = is_array($result['communities'] ?? null) ? $result['communities'] : [];
        $results = array_values(array_map(static fn (mixed $community): array => ['status' => match (is_array($community) ? ($community['status'] ?? '') : '') {
            'completed' => 'confirmed',
            'conflict' => 'failed',
            default => 'pending',
        }], $communities));
        $status = (string) $result['status'];

        return $this->fromResults('configuration', count($results), $results, $status, in_array($status, ['completed', 'rejected'], true));
    }

    /**
     * Resultado de um destino de disparo gravado no banco, no vocabulário do progresso. Também usado pela central de
     * tarefas (App\Domain\Tasks\BackgroundTasks), para as duas telas contarem do mesmo jeito.
     */
    public static function targetResult(string $status): string
    {
        return match ($status) {
            'sent', 'confirmed' => 'confirmed',
            'failed' => 'failed',
            'unconfirmed', 'unknown' => 'unconfirmed',
            default => 'pending',
        };
    }

    /**
     * @param list<mixed> $results
     * @return Progress
     */
    private function fromResults(string $type, int $total, array $results, string $status, bool $terminal): array
    {
        $succeeded = $failed = $unconfirmed = 0;
        foreach ($results as $result) {
            match (is_array($result) ? ($result['status'] ?? '') : '') {
                'confirmed' => $succeeded++,
                'failed' => $failed++,
                'unconfirmed' => $unconfirmed++,
                default => null, // in_flight, retrying, pending: ainda em andamento
            };
        }
        $processed = min($total, $succeeded + $failed + $unconfirmed);

        return [
            'type' => $type, 'total' => $total, 'processed' => $processed, 'succeeded' => $succeeded,
            'failed' => $failed, 'unconfirmed' => $unconfirmed, 'terminal' => $terminal || ($total > 0 && $processed >= $total),
            'status' => $status,
        ];
    }

    /** @return list<mixed> */
    private function resultList(mixed $results): array
    {
        return is_array($results) ? array_values($results) : [];
    }

    /** @return array<mixed> */
    private function decode(mixed $json): array
    {
        $decoded = is_string($json) && $json !== '' ? json_decode($json, true) : null;

        return is_array($decoded) ? $decoded : [];
    }
}
