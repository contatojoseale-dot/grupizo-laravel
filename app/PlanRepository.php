<?php

declare(strict_types=1);

/**
 * Compatibility facade for resource usage and installation capabilities.
 * Commercial records remain historical, but are not an entitlement source.
 */
final class PlanRepository
{
    /** @return array<string, mixed> */
    public static function details(string $planCode): array
    {
        return InstallationPolicy::catalog();
    }

    /** @return list<array<string, mixed>> */
    public static function activePlans(): array
    {
        return [InstallationPolicy::catalog()];
    }

    /** Financial checkout never uses the display-only fallback catalog. */
    public static function checkoutPlans(PDO $pdo): array
    {
        throw new DomainException('commercial_module_retired');
    }

    /** Checkout benefits use the configured catalog only, never display fallbacks. */
    public static function checkoutSummary(PDO $pdo, string $code, bool $activeOnly = true): array|false
    {
        throw new DomainException('commercial_module_retired');
    }

    /** Subscription transaction shares the administrator price-update lock. */
    public static function checkoutPlan(PDO $pdo, string $code): array|false
    {
        throw new DomainException('commercial_module_retired');
    }

    /** Uses the final administrator-configured cycle amount, never inferred discounts. */
    public static function checkoutPrice(array $plan, string $cycle): int
    {
        throw new DomainException('commercial_module_retired');
    }

    public static function limitValue(string $planCode, string $resourceKey): ?int
    {
        return null;
    }

    /** Limite final do tenant, incluindo acréscimos administrativos ativos. */
    public static function effectiveLimitValue(string $planCode, string $resourceKey, int $organizationId): ?int
    {
        return null;
    }

    /**
     * Retorna o consumo real da empresa. Os limites continuam no catálogo do
     * plano; contagens nunca são gravadas em duplicidade.
     *
     * @return array<string, int>
     */
    public static function usageForOrganization(int $ownerUserId, int $organizationId): array
    {
        $pdo = Database::connection();
        return [
            'clients' => self::count($pdo, 'SELECT COUNT(*) FROM clients WHERE user_id = :owner_id', ['owner_id' => $ownerUserId]),
            'team_members' => self::count($pdo, "SELECT COUNT(*) FROM organization_members WHERE organization_id = :organization_id AND status IN ('active', 'pending')", ['organization_id' => $organizationId]),
            'whatsapp_numbers' => self::count($pdo, 'SELECT COUNT(*) FROM whatsapp_accounts INNER JOIN clients ON clients.id = whatsapp_accounts.client_id WHERE clients.user_id = :owner_id', ['owner_id' => $ownerUserId]),
            'campaigns' => self::count($pdo, 'SELECT COUNT(*) FROM campaigns INNER JOIN clients ON clients.id = campaigns.client_id WHERE clients.user_id = :owner_id', ['owner_id' => $ownerUserId]),
            'automations' => self::safeCount($pdo, 'SELECT COUNT(*) FROM automations INNER JOIN clients ON clients.id = automations.client_id WHERE clients.user_id = :owner_id', ['owner_id' => $ownerUserId]),
            'automation_operations' => self::safeCount(
                $pdo,
                'SELECT COALESCE(SUM(automation_usage.used_operations), 0) FROM automation_usage '
                . 'INNER JOIN clients ON clients.id = automation_usage.client_id '
                . 'WHERE clients.user_id = :owner_id AND automation_usage.billing_period = :period',
                ['owner_id' => $ownerUserId, 'period' => gmdate('Y-m')]
            ),
            'storage_mb' => 0,
        ];
    }

    /** @return list<array<string, mixed>> */
    public static function usageCards(string $planCode, int $ownerUserId, int $organizationId): array
    {
        $details = self::details($planCode);
        $usage = self::usageForOrganization($ownerUserId, $organizationId);
        $cards = [];
        foreach ((array) ($details['limits'] ?? []) as $limit) {
            $resourceKey = (string) ($limit['resource_key'] ?? '');
            if ($resourceKey === '' || (isset($limit['is_visible']) && !(bool) $limit['is_visible'])) {
                continue;
            }
            $used = max(0, (int) ($usage[$resourceKey] ?? 0));
            $baseMaximum = $limit['limit_value'] === null ? null : max(0, (int) $limit['limit_value']);
            $maximum = self::effectiveLimitValue($planCode, $resourceKey, $organizationId);
            $extra = $baseMaximum === null || $maximum === null ? 0 : max(0, $maximum - $baseMaximum);
            $percentage = $maximum === null || $maximum === 0 ? 0 : min(100, round(($used / $maximum) * 100, 1));
            $cards[] = $limit + [
                'used' => $used,
                'maximum' => $maximum,
                'base_maximum' => $baseMaximum,
                'override_extra' => $extra,
                'remaining' => $maximum === null ? null : max(0, $maximum - $used),
                'percentage' => $percentage,
                'is_exceeded' => $maximum !== null && $used > $maximum,
            ];
        }
        return $cards;
    }

    private static function normalizeCode(string $planCode): string
    {
        $planCode = strtolower(trim($planCode));
        return preg_match('/^[a-z0-9][a-z0-9_-]{1,49}$/', $planCode) === 1 ? $planCode : Plan::FREE;
    }

    /** @return list<array<string, mixed>> */
    private static function limitsFromDatabase(int $planId, bool $onlyVisible): array
    {
        $sql = 'SELECT resource_key, label, description, limit_value, reset_period, is_visible, display_order '
            . 'FROM subscription_plan_limits WHERE plan_id = :plan_id';
        if ($onlyVisible) {
            $sql .= ' AND is_visible = TRUE';
        }
        $sql .= ' ORDER BY display_order, id';
        $statement = Database::connection()->prepare($sql);
        $statement->execute(['plan_id' => $planId]);
        return $statement->fetchAll();
    }

    /** @return list<array<string,mixed>> */
    private static function featuresFromDatabase(int $planId): array
    {
        try {
            $statement = Database::connection()->prepare(
                'SELECT feature_key, label, is_enabled, display_order FROM subscription_plan_features WHERE plan_id = :plan_id ORDER BY display_order, id'
            );
            $statement->execute(['plan_id' => $planId]);
            return $statement->fetchAll();
        } catch (PDOException) {
            return [];
        }
    }

    /** @param array<string, mixed> $parameters */
    private static function count(PDO $pdo, string $sql, array $parameters): int
    {
        $statement = $pdo->prepare($sql);
        $statement->execute($parameters);
        return max(0, (int) $statement->fetchColumn());
    }

    /** @param array<string, mixed> $parameters */
    private static function safeCount(PDO $pdo, string $sql, array $parameters): int
    {
        try {
            return self::count($pdo, $sql, $parameters);
        } catch (PDOException) {
            return 0;
        }
    }
}
