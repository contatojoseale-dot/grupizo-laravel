<?php

declare(strict_types=1);

namespace App\Domain\Accounts;

/**
 * Product policy for the self-hosted MIT distribution.
 */
final class InstallationPolicy
{
    public const CODE = 'self_hosted';

    private const FEATURES = [
        'clients',
        'team_members',
        'whatsapp',
        'campaigns',
        'automations',
        'reports',
        'mcp',
        'custom_domain',
    ];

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

    /**
     * @return array{
     *     code: string,
     *     name: string,
     *     description: string,
     *     is_active: bool,
     *     limits: list<never>,
     *     features: list<array{feature_key: string, label: string, is_enabled: bool}>
     * }
     */
    public static function catalog(): array
    {
        return [
            'code' => self::CODE,
            'name' => 'Grupizo',
            'description' => __('installation.description'),
            'is_active' => true,
            'limits' => [],
            'features' => array_map(
                static fn (string $key): array => [
                    'feature_key' => $key,
                    'label' => $key,
                    'is_enabled' => true,
                ],
                self::FEATURES
            ),
        ];
    }
}
