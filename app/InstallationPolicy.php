<?php

declare(strict_types=1);

/** Product policy for this distribution, not a paid entitlement or a tenant role. */
final class InstallationPolicy
{
    public const CODE = 'self_hosted';
    private const FEATURES = ['clients','team_members','whatsapp','campaigns','automations','reports','mcp','custom_domain'];
    public static function allows(string $feature): bool
    {
        return in_array($feature, self::FEATURES, true);
    }
    public static function commercialEnabled(): bool
    {
        return false;
    }
    public static function publicRegistrationEnabled(): bool
    {
        return false;
    }
    public static function catalog(): array
    {
        return ['code' => self::CODE,'name' => 'Grupizo','description' => __('installation.description'),'is_active' => true,
            'limits' => [], 'features' => array_map(static fn (string $key): array => ['feature_key' => $key,'label' => $key,'is_enabled' => true], self::FEATURES)];
    }
}
