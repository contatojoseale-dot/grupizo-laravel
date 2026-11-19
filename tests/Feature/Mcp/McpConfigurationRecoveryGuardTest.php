<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Domain\Campaigns\CampaignCommunityConfigurationWorkflow;
use DomainException;
use RuntimeException;
use Tests\Support\CampaignFixtures;
use Tests\Support\TruncatesDatabase;
use Tests\TestCase;

/**
 * Porte de tests/mcp_configuration_recovery_guard_smoke.php do original.
 */
final class McpConfigurationRecoveryGuardTest extends TestCase
{
    use CampaignFixtures;
    use TruncatesDatabase;

    public function testOriginalScenario(): void
    {
        $accepted = 0;
        $denied = 0;
        foreach ([
            [['status' => 'uncertain']],
            [['status' => 'uncertain'],['status' => 'queued']],
        ] as $targets) {
            app(CampaignCommunityConfigurationWorkflow::class)->assertRecoverableTargets($targets);
            $accepted++;
        }
        foreach ([[],[['status' => 'queued']],[['status' => 'dispatching']],[['status' => 'completed']],
            [['status' => 'uncertain'],['status' => 'dispatching']],
            [['status' => 'uncertain'],['status' => 'uncertain']],
            [['status' => 'uncertain'],['status' => 'completed']],
            [['status' => 'uncertain'],['status' => 'conflict']],
        ] as $targets) {
            try {
                app(CampaignCommunityConfigurationWorkflow::class)->assertRecoverableTargets($targets);
                throw new RuntimeException('Unsafe recovery accepted.');
            } catch (DomainException) {
                $denied++;
            }
        }
        if ($accepted !== 2 || $denied !== 8) {
            throw new RuntimeException('Recovery guards incomplete.');
        }
        // Original: Recovery target guards: 2 allowed, 8 unsafe states rejected; no transport executed

        // As conferências acima lançam exceção se o comportamento do original não se mantiver.
        $this->addToAssertionCount(1);
    }
}
