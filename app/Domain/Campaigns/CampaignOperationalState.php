<?php

declare(strict_types=1);

namespace App\Domain\Campaigns;

use App\Domain\Campaigns\Support\CampaignDb;
use DomainException;
use InvalidArgumentException;
use LogicException;
use PDO;

/** Shared persistent campaign fence. Caller must commit the intent/claim while holding it.
 * This class alone does not expose deletion: dependency scans and all operational callers
 * must be integrated before a deletion tool can be registered.
 */
final class CampaignOperationalState
{
    /** Legacy SQLite unit fixtures without the new migration cannot contain tombstones.
     * Production drivers always require the migrated column (missing schema fails closed).
     */
    public function sqlPredicate(string $alias = 'campaigns'): string
    {
        if (!in_array($alias, ['campaigns','c'], true)) {
            throw new InvalidArgumentException('Invalid campaign SQL alias.');
        }
        $pdo = CampaignDb::connection();
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            $columns = $pdo->query('PRAGMA table_info(campaigns)')->fetchAll(PDO::FETCH_ASSOC);
            if (!in_array('deleted_at', array_column($columns, 'name'), true)) {
                return '1=1';
            }
        }
        return $alias.'.deleted_at IS NULL';
    }

    /** @return array<mixed> */
    public function lock(PDO $pdo, int $campaignId): array
    {
        if (!$pdo->inTransaction() || $campaignId < 1) {
            throw new LogicException('Campaign fence requires an active transaction.');
        }
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $q = $pdo->prepare('SELECT * FROM campaigns WHERE id=?'
            . ($driver === 'pgsql' ? ' FOR UPDATE' : ''));
        $q->execute([$campaignId]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row) || !array_key_exists('deleted_at', $row)) {
            throw new DomainException('Campaign unavailable or logical-deletion migration missing.');
        }
        return $row;
    }

    /**
     * Use only for new operational intent/claim, never for receipt observation.
     * @return array<mixed>
     */
    public function requireOperational(PDO $pdo, int $campaignId): array
    {
        $row = $this->lock($pdo, $campaignId);
        if ($row['deleted_at'] !== null) {
            throw new DomainException('A campanha foi excluída do uso operacional.');
        }
        return $row;
    }

    /**
     * Internal historical lookup deliberately includes tombstones; authorization is mandatory.
     * @return array<mixed>|false
     */
    public function historicalForUser(PDO $pdo, int $campaignId, int $userId): array|false
    {
        $q = $pdo->prepare('SELECT c.* FROM campaigns c WHERE c.id=? AND EXISTS '
            . '(SELECT 1 FROM effective_client_access a WHERE a.client_id=c.client_id AND a.user_id=?)');
        $q->execute([$campaignId, $userId]);
        return $q->fetch(PDO::FETCH_ASSOC);
    }
}
