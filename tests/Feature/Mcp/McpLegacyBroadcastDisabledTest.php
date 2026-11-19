<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Domain\WhatsApp\WhatsAppConnector;
use LogicException;
use RuntimeException;
use Tests\Support\CampaignFixtures;
use Tests\Support\TruncatesDatabase;
use Tests\TestCase;

/**
 * Porte de tests/mcp_legacy_broadcast_disabled_smoke.php do original.
 */
final class McpLegacyBroadcastDisabledTest extends TestCase
{
    use CampaignFixtures;
    use TruncatesDatabase;

    public function testOriginalScenario(): void
    {
        try {
            app(WhatsAppConnector::class)->sendCommunityBroadcast('test', ['1234567890@g.us'], 'test');
            throw new RuntimeException('Unsafe direct broadcast unexpectedly remained available.');
        } catch (LogicException $error) {
            if (!str_contains($error->getMessage(), 'identidade persistente')) {
                throw $error;
            }
        }
        // Original: Legacy direct broadcast: persistent identity required OK

        // As conferências acima lançam exceção se o comportamento do original não se mantiver.
        $this->addToAssertionCount(1);
    }
}
