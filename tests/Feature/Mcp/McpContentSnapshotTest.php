<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Domain\Mcp\McpContentSnapshot;
use InvalidArgumentException;
use RuntimeException;
use Tests\Support\CampaignFixtures;
use Tests\Support\TruncatesDatabase;
use Tests\TestCase;

/**
 * Porte de tests/mcp_content_snapshot_smoke.php do original.
 */
final class McpContentSnapshotTest extends TestCase
{
    use CampaignFixtures;
    use TruncatesDatabase;

    public function testOriginalScenario(): void
    {
        $reject = static function (array $input): void {
            try {
                app(McpContentSnapshot::class)->normalize($input);
            } catch (InvalidArgumentException) {
                return;
            }
            throw new RuntimeException('Invalid content was accepted.');
        };

        $text = app(McpContentSnapshot::class)->normalize(['type' => 'text', 'text' => ' Olá ']);
        self::assertTrue($text === ['type' => 'text', 'text' => 'Olá', 'disable_replies' => false], 'Text was not canonicalized.');
        self::assertTrue(app(McpContentSnapshot::class)->hash($text) === app(McpContentSnapshot::class)->hash(['type' => 'text', 'text' => 'Olá']), 'Equivalent text has different identity.');
        self::assertTrue(app(McpContentSnapshot::class)->hash($text) !== app(McpContentSnapshot::class)->hash(['type' => 'text', 'text' => 'Outro']), 'Changed content retained its identity.');
        $poll = app(McpContentSnapshot::class)->normalize(['type' => 'poll', 'question' => 'Escolha?', 'options' => [' Sim ', 'Não'], 'selectable_count' => 1]);
        self::assertTrue($poll['options'] === ['Sim', 'Não'], 'Poll options were not canonicalized.');
        $image = app(McpContentSnapshot::class)->normalize(['type' => 'image', 'text' => 'Legenda', 'asset_id' => 12, 'asset_sha256' => str_repeat('a', 64)]);
        self::assertTrue($image['asset_id'] === 12, 'Persisted asset reference was lost.');
        $reject(['type' => 'image', 'text' => 'x', 'path' => '/etc/passwd', 'asset_id' => 12, 'asset_sha256' => str_repeat('a', 64)]);
        $reject(['type' => 'image', 'asset_id' => 12]);
        $reject(['type' => 'poll', 'question' => 'Escolha?', 'options' => ['A', ' A '], 'selectable_count' => 1]);
        $reject(['type' => 'audio', 'text' => 'not allowed', 'asset_id' => 1, 'asset_sha256' => str_repeat('b', 64)]);
        $reject(['type' => 'text', 'text' => "A\0B"]);

        // Original: MCP content snapshot: canonicalization, immutable hash and unsafe input rejection OK

        // As conferências acima lançam exceção se o comportamento do original não se mantiver.
        $this->addToAssertionCount(1);
    }
}
