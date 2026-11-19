<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Domain\Mcp\McpScheduleCreation;
use DateTimeImmutable;
use DateTimeZone;
use ReflectionMethod;
use RuntimeException;
use Tests\Support\CampaignFixtures;
use Tests\Support\TruncatesDatabase;
use Tests\TestCase;

/**
 * Porte de tests/mcp_schedule_input_smoke.php do original.
 */
final class McpScheduleInputTest extends TestCase
{
    use CampaignFixtures;
    use TruncatesDatabase;

    public function testOriginalScenario(): void
    {
        function __(string $key): string
        {
            return $key;
        }


        $date = new ReflectionMethod(McpScheduleCreation::class, 'date');
        $future = new DateTimeImmutable('+2 days', new DateTimeZone('America/Sao_Paulo'));
        $expected = $future->format('Y-m-d') . 'T13:17:00';
        foreach ([$expected, str_replace('T', ' ', $expected), substr($expected, 0, 16), str_replace('T', ' ', substr($expected, 0, 16))] as $input) {
            if ($date->invoke(null, $input, 'America/Sao_Paulo')->format('Y-m-d\TH:i:s') !== $expected) {
                throw new RuntimeException('Date normalization failed');
            }
        }
        foreach ([['2027-02-30 13:17', 'America/Sao_Paulo'], ['tomorrow', 'America/Sao_Paulo'], [$expected . 'Z', 'America/Sao_Paulo'], [$expected, 'UTC'], [(new DateTimeImmutable('+30 seconds', new DateTimeZone('America/Sao_Paulo')))->format('Y-m-d\TH:i:s'), 'America/Sao_Paulo'], ['2020-01-01 13:17', 'America/Sao_Paulo']] as [$input, $zone]) {
            try {
                $date->invoke(null, $input, $zone);
            } catch (\Mcp\Exception\ToolCallException $error) {
                continue;
            }
            throw new RuntimeException('Invalid date accepted');
        }
        // Original: MCP_SCHEDULE_INPUT=PASS (formats, invalid dates, timezone, minimum, past; no external effects)

        // As conferências acima lançam exceção se o comportamento do original não se mantiver.
        $this->addToAssertionCount(1);
    }
}
