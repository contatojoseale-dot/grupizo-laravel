<?php

declare(strict_types=1);

namespace App\Domain\Groups;

use App\Domain\WhatsApp\Contracts\CommunityPermissionGuardInterface;
use Illuminate\Database\DatabaseManager;
use PDO;

/**
 * Queries active ledger and workflow fences so panel and API mutations never race
 * in-flight group metadata, photo, community permission, or group provisioning operations.
 */
final class GroupOperationGuard implements CommunityPermissionGuardInterface
{
    public function __construct(
        private readonly DatabaseManager $db,
    ) {
    }

    public function hasBlockingMetadataIntent(int $catalogId): bool
    {
        $query = $this->pdo()->prepare(
            'SELECT 1 FROM mcp_group_metadata_edits WHERE catalog_id = :id '
            . "AND status IN ('pending','dispatching','uncertain') LIMIT 1"
        );
        $query->execute(['id' => $catalogId]);

        return $query->fetchColumn() !== false;
    }

    public function hasBlockingPhotoIntent(int $catalogId): bool
    {
        $query = $this->pdo()->prepare(
            'SELECT 1 FROM mcp_group_photo_edits WHERE active_catalog_id = :id LIMIT 1'
        );
        $query->execute(['id' => $catalogId]);

        return $query->fetchColumn() !== false;
    }

    public function hasBlockingPhotoJid(string $jid): bool
    {
        $query = $this->pdo()->prepare(
            'SELECT 1 FROM mcp_group_photo_edits WHERE entity_jid = :jid '
            . 'AND active_catalog_id IS NOT NULL LIMIT 1'
        );
        $query->execute(['jid' => $jid]);

        return $query->fetchColumn() !== false;
    }

    public function hasBlockingJid(string $communityId): bool
    {
        return $this->hasBlockingCommunityPermissionJid($communityId);
    }

    public function hasBlockingCommunityPermissionJid(string $jid): bool
    {
        $query = $this->pdo()->prepare(
            'SELECT 1 FROM mcp_community_permission_edits WHERE active_entity_jid = :jid LIMIT 1'
        );
        $query->execute(['jid' => $jid]);

        return $query->fetchColumn() !== false;
    }

    public function hasBlockingGroupProvisionJid(string $jid): bool
    {
        $query = $this->pdo()->prepare(
            'SELECT 1 FROM campaign_group_provision_operations AS o '
            . 'LEFT JOIN campaign_group_instances AS i ON i.id = o.instance_id '
            . "WHERE o.status <> 'completed' AND (o.external_group_jid = :external_jid OR i.group_jid = :group_jid) LIMIT 1"
        );
        $query->execute(['external_jid' => $jid, 'group_jid' => $jid]);

        return $query->fetchColumn() !== false;
    }

    public function hasBlockingCatalogMutation(int $catalogId, string $jid): bool
    {
        return $this->hasBlockingMetadataIntent($catalogId)
            || $this->hasBlockingPhotoJid($jid)
            || $this->hasBlockingCommunityPermissionJid($jid)
            || $this->hasBlockingGroupProvisionJid($jid);
    }

    private function pdo(): PDO
    {
        return $this->db->connection()->getPdo();
    }
}
