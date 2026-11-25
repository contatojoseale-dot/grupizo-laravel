<?php

declare(strict_types=1);

namespace App\Domain\Campaigns;

use App\Support\LegacyDb;
use Closure;
use DomainException;
use LogicException;
use PDO;
use Throwable;

/** Local-only shared deletion transaction. Not registered as an MCP tool until
 * the complete dependency registry and every worker admission fence are validated.
 */
final class CampaignLogicalDeletion
{
    /** @param array<mixed> $campaign */
    public function revision(array $campaign): string
    {
        $fields = ['id','client_id','whatsapp_account_id','name','status','community_template_revision',
            'community_settings','group_capacity','deleted_at'];
        $snapshot = [];
        foreach ($fields as $field) {
            $snapshot[$field] = $campaign[$field] ?? null;
        }
        return hash('sha256', json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /** Authorization/approval and strict audit callbacks must be purely local SQL.
     * Their failure rolls back the tombstone and approval consumption together.
     * @return array<mixed>
     */
    public function apply(
        PDO $pdo,
        int $campaignId,
        int $userId,
        string $operationId,
        string $expectedRevision,
        Closure $authorize,
        Closure $audit
    ): array {
        if ($pdo->inTransaction() || preg_match('/^[a-f0-9]{48}$/D', $operationId) !== 1
            || preg_match('/^[a-f0-9]{64}$/D', $expectedRevision) !== 1) {
            throw new LogicException('Invalid deletion transaction.');
        }
        LegacyDb::begin();
        try {
            $campaign = app(CampaignOperationalState::class)->lock($pdo, $campaignId);
            if (app(CampaignOperationalState::class)->historicalForUser($pdo, $campaignId, $userId) === false) {
                throw new DomainException('Campanha não autorizada.');
            }
            // Revalidate live authorization even for an idempotent replay.
            $authorize($campaign, $campaign['deleted_at'] !== null);
            if ($campaign['deleted_at'] !== null) {
                if ($campaign['deletion_operation_id'] !== $operationId) {
                    throw new DomainException('A campanha foi excluída por outra operação.');
                }
                if (!is_string($campaign['deletion_revision_sha256'] ?? null) || !hash_equals($campaign['deletion_revision_sha256'], $expectedRevision)) {
                    throw new DomainException('Parâmetros da exclusão divergentes.');
                }
                LegacyDb::commit();
                return ['campaign_id' => $campaignId,'deleted' => true,'changed' => false,'deleted_at' => $campaign['deleted_at']];
            }
            if (!hash_equals($this->revision($campaign), $expectedRevision)) {
                throw new DomainException('Campanha alterada; prepare nova aprovação.');
            }
            app(CampaignDeletionBarrier::class)->requireClear($pdo, $campaignId);
            $q = $pdo->prepare('UPDATE campaigns SET deleted_at=CURRENT_TIMESTAMP,deleted_by=?,deletion_operation_id=?,deletion_revision_sha256=? WHERE id=? AND deleted_at IS NULL');
            $q->execute([$userId,$operationId,$expectedRevision,$campaignId]);
            if ($q->rowCount() !== 1) {
                throw new DomainException('Conflito na exclusão da campanha.');
            }
            $audit($campaign, $operationId);
            $deleted = app(CampaignOperationalState::class)->lock($pdo, $campaignId);
            LegacyDb::commit();
            return ['campaign_id' => $campaignId,'deleted' => true,'changed' => true,'deleted_at' => $deleted['deleted_at']];
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                LegacyDb::rollBack();
            }throw $error;
        }
    }
}
