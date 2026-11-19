<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Domain\Mcp\McpAuthorizationRepository;
use App\Domain\Mcp\McpReadTools;
use App\Domain\Mcp\McpTokenContext;
use App\Support\LegacyDb;
use RuntimeException;
use Tests\Support\CampaignFixtures;
use Tests\Support\TruncatesDatabase;
use Tests\TestCase;
use stdClass;

/**
 * Porte de tests/mcp_protocol_smoke.php do original.
 */
final class McpProtocolTest extends TestCase
{
    use CampaignFixtures;
    use TruncatesDatabase;

    public function testOriginalScenario(): void
    {
        $pdo = LegacyDb::connection();
        $context = new McpTokenContext(1, 1, new McpAuthorizationRepository($pdo));
        $tools = new McpReadTools($context);
        $builder = \Mcp\Server::builder()->setServerInfo('Grupizo Test', '0.1.0');
        $builder->addTool([$tools, 'account'], name: 'account', description: 'Lista clientes autorizados.');
        $builder->addTool([$tools, 'campaigns'], name: 'campaigns', description: 'Lista campanhas.');
        $body = json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/list',
            'params' => [
                '_meta' => [
                    'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
                    'io.modelcontextprotocol/clientInfo' => ['name' => 'GrupizoTest', 'version' => '1.0'],
                    'io.modelcontextprotocol/clientCapabilities' => new stdClass(),
                ],
            ],
        ], JSON_THROW_ON_ERROR);
        $factory = new \Nyholm\Psr7\Factory\Psr17Factory();
        $request = (new \Nyholm\Psr7\ServerRequest('POST', 'http://localhost/mcp'))
            ->withHeader('Host', 'localhost')
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('Accept', 'application/json, text/event-stream')
            ->withHeader('MCP-Protocol-Version', '2026-07-28')
            ->withHeader('Mcp-Method', 'tools/list')
            ->withBody($factory->createStream($body));
        $response = $builder->build()->run(new \Mcp\Server\Transport\StreamableHttpTransport($request));
        $payload = json_decode((string) $response->getBody(), true);
        if ($response->getStatusCode() !== 200 || !is_array($payload)
            || !isset($payload['result']['tools']) || count($payload['result']['tools']) !== 2) {
            throw new RuntimeException('tools/list MCP 2026-07-28 falhou: ' . (string) $response->getBody());
        }
        // Original: MCP 2026-07-28: tools/list stateless OK

        // As conferências acima lançam exceção se o comportamento do original não se mantiver.
        $this->addToAssertionCount(1);
    }
}
