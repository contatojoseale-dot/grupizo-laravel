<?php

declare(strict_types=1);

final class Plan
{
    public const FREE = 'free';
    public const PLUS = 'plus';

    /** @param array<string, mixed> $user */
    public static function current(array $user): string
    {
        return InstallationPolicy::CODE;
    }

    /** Effective installation capabilities; never writes a commercial plan. */
    public static function forUser(int $userId, string $fallback): string
    {
        return InstallationPolicy::CODE;
    }

    public static function forClient(int $clientId, string $fallback): string
    {
        return InstallationPolicy::CODE;
    }

    public static function label(string $plan): string
    {
        return 'Grupizo';
    }
}
