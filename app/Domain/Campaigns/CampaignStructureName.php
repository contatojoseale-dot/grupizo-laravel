<?php

declare(strict_types=1);

namespace App\Domain\Campaigns;

/**
 * Nomes numerados das Comunidades e grupos de uma campanha ("VIP #3"), como baseStructureName e
 * numberedStructureName de includes/campaign/helpers.php do original.
 */
final class CampaignStructureName
{
    /** Nome sem o sufixo de sequência " #N". */
    public static function base(string $value): string
    {
        $withoutSequence = preg_replace('/\s+#\d+\s*$/u', '', trim($value));

        return trim(is_string($withoutSequence) ? $withoutSequence : $value);
    }

    public static function numbered(string $baseName, int $sequence): string
    {
        return self::base($baseName) . ' #' . max(1, $sequence);
    }
}
