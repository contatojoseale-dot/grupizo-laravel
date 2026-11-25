<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Domain\Mcp\McpTemporaryTestConsent;
use RuntimeException;
use Tests\Support\CampaignFixtures;
use Tests\Support\TruncatesDatabase;
use Tests\TestCase;

/**
 * Porte de tests/mcp_temporary_test_consent_smoke.php do original.
 */
final class McpTemporaryTestConsentTest extends TestCase
{
    use CampaignFixtures;
    use TruncatesDatabase;

    public function testOriginalScenario(): void
    {
        $p = ['version' => 1,'user_id' => 5,'authorization_id' => 99,'client_id' => 1,'oauth_client_id' => 'https://test.example/metadata',
            'starts_at' => 1000,'expires_at' => 2800,'tools' => ['test_send'],'campaign_ids' => [3,7],'catalog_ids' => [787],'contact_ids' => [17]];
        $check = static function (bool $ok): void {
            if (!$ok) {
                throw new RuntimeException('Temporary delegation boundary failed');
            }
        };
        $allow = static fn (array $policy, int $user = 5, int $grant = 99, int $client = 1, string $oauth = 'https://test.example/metadata', string $tool = 'test_send', array $params = ['campaignId' => 3], int $now = 1001): bool => app(McpTemporaryTestConsent::class)->allows($policy, $user, $grant, $client, $oauth, $tool, $params, $now);
        $check($allow($p));
        $check(!$allow($p, user:6));
        $check(!$allow($p, grant:100));
        $check(!$allow($p, client:17));
        $check(!$allow($p, oauth:'https://claude.ai/metadata'));
        $check(!$allow($p, tool:'delete'));
        $check(!$allow($p, now:999));
        $check(!$allow($p, now:2800));
        $day = [...$p,'expires_at' => 87400];
        $check($allow($day, now:87399));
        $check(!$allow($day, now:87400));
        $check(!$allow([...$p,'expires_at' => 87401]));
        $check(!$allow([...$p,'expires_at' => 1000]));
        $check(!$allow($day, grant:100));
        $check(!$allow($day, params:['campaignId' => 8]));
        $check(!$allow($p, params:['snapshot' => ['campaign_id' => 8]]));
        $check(!$allow($p, params:['catalogId' => 34]));
        $check(!$allow($p, params:['contact_id' => 18]));
        $groupPolicy = [...$p,'tools' => ['grupizo_group_message_send']];
        $check(!$allow($groupPolicy, tool:'grupizo_group_message_send', params:['targetId' => 34]));
        $check($allow($groupPolicy, tool:'grupizo_group_message_send', params:['targetId' => 787]));
        // Original: Temporary consent: exact grant/user/client/origin/tools/resources and automatic expiry OK

        // As conferências acima lançam exceção se o comportamento do original não se mantiver.
        $this->addToAssertionCount(1);
    }
}
