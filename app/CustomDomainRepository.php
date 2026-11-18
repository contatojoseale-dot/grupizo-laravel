<?php

declare(strict_types=1);

final class CustomDomainRepository
{
    /** @return list<array<string,mixed>> */
    public static function clientsForOwner(int $userId): array
    {
        $membership = AccountRepository::membershipForUser($userId);
        if (!is_array($membership) || ($membership['role'] ?? '') !== 'owner' || ($membership['status'] ?? '') !== 'active') {
            return [];
        }
        $statement = Database::connection()->prepare(
            'SELECT clients.id, clients.name, primary_domain.id AS domain_id, primary_domain.hostname, primary_domain.provider_hostname_id, '
            . 'primary_domain.status AS domain_status, primary_domain.ssl_status, primary_domain.verification_data, primary_domain.provider_error_message, '
            . 'primary_domain.last_checked_at, primary_domain.verified_at, replacement.id AS replacement_id, replacement.hostname AS replacement_hostname, '
            . 'replacement.status AS replacement_status, replacement.ssl_status AS replacement_ssl_status '
            . 'FROM clients '
            . 'LEFT JOIN client_custom_domains AS primary_domain ON primary_domain.client_id = clients.id AND primary_domain.is_primary = TRUE AND primary_domain.deleted_at IS NULL '
            . 'LEFT JOIN client_custom_domains AS replacement ON replacement.replaces_domain_id = primary_domain.id AND replacement.is_primary = FALSE AND replacement.deleted_at IS NULL '
            . 'WHERE clients.user_id = :owner_user_id ORDER BY clients.created_at ASC, clients.id ASC'
        );
        $statement->execute(['owner_user_id' => (int) $membership['owner_user_id']]);
        return $statement->fetchAll();
    }

    /** @return array<string,mixed>|false */
    public static function primaryForClient(int $clientId): array|false
    {
        $statement = Database::connection()->prepare('SELECT * FROM client_custom_domains WHERE client_id = :client_id AND is_primary = TRUE AND deleted_at IS NULL LIMIT 1');
        $statement->execute(['client_id' => $clientId]);
        return $statement->fetch();
    }

    /** @return array<string,mixed>|false */
    public static function activeForClient(int $clientId): array|false
    {
        $statement = Database::connection()->prepare("SELECT * FROM client_custom_domains WHERE client_id = :client_id AND is_primary = TRUE AND status = 'active' AND deleted_at IS NULL LIMIT 1");
        $statement->execute(['client_id' => $clientId]);
        return $statement->fetch();
    }

    /** @return array<string,mixed>|false */
    public static function ownedById(int $id, int $userId): array|false
    {
        $statement = Database::connection()->prepare(
            'SELECT client_custom_domains.* FROM client_custom_domains INNER JOIN organizations ON organizations.id = client_custom_domains.organization_id '
            . 'WHERE client_custom_domains.id = :id AND organizations.owner_user_id = :user_id AND client_custom_domains.deleted_at IS NULL LIMIT 1'
        );
        $statement->execute(['id' => $id, 'user_id' => $userId]);
        return $statement->fetch();
    }

    /** @return array<string,mixed>|false */
    public static function byId(int $id): array|false
    {
        $statement = Database::connection()->prepare('SELECT * FROM client_custom_domains WHERE id = :id AND deleted_at IS NULL LIMIT 1');
        $statement->execute(['id' => $id]);
        return $statement->fetch();
    }

    /** @return array<string,mixed>|false */
    public static function replacementForPrimary(int $primaryId): array|false
    {
        $statement = Database::connection()->prepare('SELECT * FROM client_custom_domains WHERE replaces_domain_id = :primary_id AND deleted_at IS NULL LIMIT 1');
        $statement->execute(['primary_id' => $primaryId]);
        return $statement->fetch();
    }

    public static function insert(int $organizationId, int $clientId, int $userId, string $hostname, bool $primary, ?int $replacesId): int
    {
        $statement = Database::connection()->prepare(
            'INSERT INTO client_custom_domains (organization_id, client_id, hostname, is_primary, replaces_domain_id, created_by) '
            . 'VALUES (:organization_id, :client_id, :hostname, :is_primary, :replaces_domain_id, :created_by)'
        );
        $statement->execute([
            'organization_id' => $organizationId,
            'client_id' => $clientId,
            'hostname' => $hostname,
            'is_primary' => $primary,
            'replaces_domain_id' => $replacesId,
            'created_by' => $userId,
        ]);
        return Database::lastInsertId();
    }

    /** @param array<string,mixed> $provider */
    public static function attachProvider(int $id, array $provider): void
    {
        $providerId = trim((string) ($provider['id'] ?? ''));
        if ($providerId === '') {
            throw new RuntimeException('A Cloudflare não retornou o identificador do domínio.');
        }
        $statement = Database::connection()->prepare(
            'UPDATE client_custom_domains SET provider_hostname_id = :provider_id, status = :status, ssl_status = :ssl_status, '
            . 'verification_data = :verification_data, provider_error_code = NULL, provider_error_message = NULL, next_check_at = CURRENT_TIMESTAMP '
            . 'WHERE id = :id AND deleted_at IS NULL'
        );
        $mapped = self::mapProviderState($provider);
        $statement->execute([
            'provider_id' => $providerId,
            'status' => $mapped['status'],
            'ssl_status' => $mapped['ssl_status'],
            'verification_data' => json_encode(self::verificationData($provider), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            'id' => $id,
        ]);
    }

    /** @param array<string,mixed> $provider */
    public static function updateProviderState(int $id, array $provider): string
    {
        $mapped = self::mapProviderState($provider);
        $delay = match ($mapped['status']) {
            'active' => 86400, 'error' => 3600, default => 60
        };
        $statement = Database::connection()->prepare(
            "UPDATE client_custom_domains SET status = :status, ssl_status = :ssl_status, verification_data = :verification_data, "
            . "provider_error_code = :error_code, provider_error_message = :error_message, check_attempts = check_attempts + 1, "
            . "last_checked_at = CURRENT_TIMESTAMP, next_check_at = CURRENT_TIMESTAMP + (:delay || ' seconds')::interval, "
            . "verified_at = CASE WHEN :status_verified = 'active' THEN COALESCE(verified_at, CURRENT_TIMESTAMP) ELSE verified_at END WHERE id = :id AND deleted_at IS NULL"
        );
        $statement->execute([
            'status' => $mapped['status'],
            'ssl_status' => $mapped['ssl_status'],
            'verification_data' => json_encode(self::verificationData($provider), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            'error_code' => $mapped['error_code'],
            'error_message' => $mapped['error_message'],
            'delay' => $delay,
            'status_verified' => $mapped['status'],
            'id' => $id,
        ]);
        return $mapped['status'];
    }

    public static function markCheckFailure(int $id, string $message, bool $preserveActive): void
    {
        $statement = Database::connection()->prepare(
            "UPDATE client_custom_domains SET status = CASE WHEN :preserve_active = TRUE AND status = 'active' THEN status ELSE 'error' END, "
            . "provider_error_message = :message, last_checked_at = CURRENT_TIMESTAMP, next_check_at = CURRENT_TIMESTAMP + INTERVAL '10 minutes', "
            . "check_attempts = check_attempts + 1 WHERE id = :id AND deleted_at IS NULL"
        );
        $statement->execute([
            'preserve_active' => $preserveActive,
            'message' => mb_substr($message, 0, 500, 'UTF-8'),
            'id' => $id,
        ]);
    }

    /** @return list<array<string,mixed>> */
    public static function dueForCheck(int $limit = 20): array
    {
        $limit = max(1, min(100, $limit));
        $statement = Database::connection()->query(
            "SELECT * FROM client_custom_domains WHERE deleted_at IS NULL AND provider_hostname_id IS NOT NULL "
            . "AND status IN ('pending_dns', 'verifying', 'pending_ssl', 'active', 'error') AND next_check_at <= CURRENT_TIMESTAMP "
            . 'ORDER BY next_check_at ASC, id ASC LIMIT ' . $limit
        );
        return $statement->fetchAll();
    }

    /** @return array<string,mixed>|null */
    public static function promoteReplacement(int $replacementId): ?array
    {
        $pdo = Database::connection();
        $pdo->beginTransaction();
        try {
            $replacement = $pdo->prepare('SELECT * FROM client_custom_domains WHERE id = :id AND deleted_at IS NULL FOR UPDATE');
            $replacement->execute(['id' => $replacementId]);
            $new = $replacement->fetch();
            if (!is_array($new) || ($new['status'] ?? '') !== 'active' || (int) ($new['is_primary'] ?? 0) === 1 || (int) ($new['replaces_domain_id'] ?? 0) < 1) {
                $pdo->commit();
                return null;
            }
            $oldStatement = $pdo->prepare('SELECT * FROM client_custom_domains WHERE id = :id AND deleted_at IS NULL FOR UPDATE');
            $oldStatement->execute(['id' => (int) $new['replaces_domain_id']]);
            $old = $oldStatement->fetch();
            if (!is_array($old)) {
                $pdo->rollBack();
                return null;
            }
            $pdo->prepare('UPDATE client_custom_domains SET is_primary = FALSE, status = :status WHERE id = :id')->execute(['status' => 'removing', 'id' => (int) $old['id']]);
            $pdo->prepare('UPDATE client_custom_domains SET is_primary = TRUE, replaces_domain_id = NULL WHERE id = :id')->execute(['id' => $replacementId]);
            $linkStatement = $pdo->prepare(
                "SELECT * FROM campaign_smart_links WHERE client_id = :client_id AND hostname = :hostname "
                . "AND campaign_id IS NOT NULL AND is_primary = TRUE AND status <> 'retired' FOR UPDATE"
            );
            $linkStatement->execute(['client_id' => (int) $new['client_id'], 'hostname' => (string) $old['hostname']]);
            $links = $linkStatement->fetchAll();
            $pdo->prepare("UPDATE campaign_smart_links SET is_primary = FALSE, status = 'retired', retired_at = CURRENT_TIMESTAMP WHERE client_id = :client_id AND hostname = :hostname AND is_primary = TRUE AND status <> 'retired'")
                ->execute(['client_id' => (int) $new['client_id'], 'hostname' => (string) $old['hostname']]);
            $insertLink = $pdo->prepare(
                'INSERT INTO campaign_smart_links (organization_id, client_id, campaign_id, hostname, slug, status, is_primary, created_by) '
                . 'VALUES (:organization_id, :client_id, :campaign_id, :hostname, :slug, :status, TRUE, :created_by)'
            );
            foreach ($links as $link) {
                $slug = self::availableReplacementSlug($pdo, (string) $new['hostname'], (string) $link['slug'], (int) $link['campaign_id']);
                $insertLink->execute([
                    'organization_id' => (int) $link['organization_id'],
                    'client_id' => (int) $link['client_id'],
                    'campaign_id' => (int) $link['campaign_id'],
                    'hostname' => (string) $new['hostname'],
                    'slug' => $slug,
                    'status' => (string) $link['status'],
                    'created_by' => isset($link['created_by']) ? (int) $link['created_by'] : null,
                ]);
            }
            $pdo->commit();
            return $old;
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }

    public static function softRemove(int $id): void
    {
        $statement = Database::connection()->prepare("UPDATE client_custom_domains SET status = 'removed', is_primary = FALSE, deleted_at = CURRENT_TIMESTAMP WHERE id = :id AND deleted_at IS NULL");
        $statement->execute(['id' => $id]);
    }

    public static function retireLinksForHostname(int $clientId, string $hostname): void
    {
        $statement = Database::connection()->prepare("UPDATE campaign_smart_links SET status = 'retired', is_primary = FALSE, retired_at = CURRENT_TIMESTAMP WHERE client_id = :client_id AND hostname = :hostname AND status <> 'retired'");
        $statement->execute(['client_id' => $clientId, 'hostname' => $hostname]);
    }

    public static function movePrimaryLinksToHostname(int $clientId, string $hostname): void
    {
        $pdo = Database::connection();
        $ownsTransaction = !$pdo->inTransaction();
        if ($ownsTransaction) {
            $pdo->beginTransaction();
        }
        try {
            $statement = $pdo->prepare(
                "SELECT * FROM campaign_smart_links WHERE client_id = :client_id AND hostname <> :hostname "
                . "AND campaign_id IS NOT NULL AND is_primary = TRUE AND status <> 'retired' FOR UPDATE"
            );
            $statement->execute(['client_id' => $clientId, 'hostname' => $hostname]);
            $links = $statement->fetchAll();
            $retire = $pdo->prepare("UPDATE campaign_smart_links SET is_primary = FALSE, status = 'retired', retired_at = CURRENT_TIMESTAMP WHERE id = :id");
            $insert = $pdo->prepare(
                'INSERT INTO campaign_smart_links (organization_id, client_id, campaign_id, hostname, slug, status, is_primary, created_by) '
                . 'VALUES (:organization_id, :client_id, :campaign_id, :hostname, :slug, :status, TRUE, :created_by)'
            );
            foreach ($links as $link) {
                $retire->execute(['id' => (int) $link['id']]);
                $insert->execute([
                    'organization_id' => (int) $link['organization_id'],
                    'client_id' => (int) $link['client_id'],
                    'campaign_id' => (int) $link['campaign_id'],
                    'hostname' => $hostname,
                    'slug' => self::availableReplacementSlug($pdo, $hostname, (string) $link['slug'], (int) $link['campaign_id']),
                    'status' => (string) $link['status'],
                    'created_by' => isset($link['created_by']) ? (int) $link['created_by'] : null,
                ]);
            }
            if ($ownsTransaction) {
                $pdo->commit();
            }
        } catch (Throwable $exception) {
            if ($ownsTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }

    private static function availableReplacementSlug(PDO $pdo, string $hostname, string $preferred, int $campaignId): string
    {
        $preferred = substr($preferred, 0, 64);
        $candidate = $preferred;
        $suffix = 1;
        $lookup = $pdo->prepare("SELECT 1 FROM campaign_smart_links WHERE hostname = :hostname AND slug = :slug AND status <> 'retired' LIMIT 1");
        while (true) {
            $lookup->execute(['hostname' => $hostname, 'slug' => $candidate]);
            if ($lookup->fetchColumn() === false) {
                return $candidate;
            }
            $suffixText = '-' . $campaignId . ($suffix > 1 ? '-' . $suffix : '');
            $candidate = rtrim(substr($preferred, 0, 64 - strlen($suffixText)), '-') . $suffixText;
            $suffix++;
        }
    }

    /** @param array<string,mixed> $provider @return array{status:string,ssl_status:?string,error_code:?string,error_message:?string} */
    private static function mapProviderState(array $provider): array
    {
        $hostnameStatus = strtolower((string) ($provider['status'] ?? 'pending'));
        $ssl = is_array($provider['ssl'] ?? null) ? $provider['ssl'] : [];
        $sslStatus = strtolower((string) ($ssl['status'] ?? 'pending_validation'));
        $errors = is_array($provider['verification_errors'] ?? null) ? $provider['verification_errors'] : [];
        $errorMessage = $errors === [] ? null : mb_substr(implode(' ', array_map('strval', $errors)), 0, 500, 'UTF-8');
        $status = match (true) {
            $hostnameStatus === 'active' && $sslStatus === 'active' => 'active',
            in_array($hostnameStatus, ['blocked', 'moved', 'deleted'], true), in_array($sslStatus, ['validation_timed_out', 'expired'], true) => 'error',
            $hostnameStatus === 'active' => 'pending_ssl',
            $hostnameStatus === 'pending' || str_contains($hostnameStatus, 'validation') => 'pending_dns',
            default => 'verifying',
        };
        return ['status' => $status, 'ssl_status' => $sslStatus !== '' ? $sslStatus : null, 'error_code' => $status === 'error' ? $hostnameStatus : null, 'error_message' => $errorMessage];
    }

    /** @param array<string,mixed> $provider @return array<string,mixed> */
    private static function verificationData(array $provider): array
    {
        $keys = ['ownership_verification', 'ownership_verification_http'];
        $safe = [];
        foreach ($keys as $key) {
            if (is_array($provider[$key] ?? null)) {
                $safe[$key] = $provider[$key];
            }
        }
        if (is_array($provider['ssl']['validation_records'] ?? null)) {
            $safe['ssl_validation_records'] = $provider['ssl']['validation_records'];
        }
        return $safe;
    }
}
