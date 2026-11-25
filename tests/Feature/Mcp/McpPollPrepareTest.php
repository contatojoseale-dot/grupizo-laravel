<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Domain\Mcp\McpAuthorizationRepository;
use App\Domain\Mcp\McpPollTools;
use App\Domain\Mcp\McpScopes;
use App\Domain\Mcp\McpTokenContext;
use App\Support\LegacyDb;
use DomainException;
use InvalidArgumentException;
use RuntimeException;
use Tests\Support\CampaignFixtures;
use Tests\Support\TruncatesDatabase;
use Tests\TestCase;

/**
 * Porte de tests/mcp_poll_prepare_smoke.php do original.
 */
final class McpPollPrepareTest extends TestCase
{
    use CampaignFixtures;
    use TruncatesDatabase;

    public function testOriginalScenario(): void
    {
        config(['grupizo.legacy_env.MCP_WRITE_POLLS_PREPARE_ENABLED' => '1']);


        $pdo = LegacyDb::connection();
        $pdo->exec("INSERT INTO users (id,email,password_hash,email_verified_at,plan_code) VALUES (1,'owner@example.test','x',CURRENT_TIMESTAMP,'plus')");
        $pdo->exec("INSERT INTO clients (id,user_id,name) VALUES (10,1,'Permitido'),(20,1,'Não permitido')");
        $this->legacyOrganizations();
        $pdo->exec("INSERT INTO whatsapp_accounts (id,client_id,connection_id,display_name,phone_number,connection_status) VALUES (100,10,'test-a','A','5511999999999','connected'),(200,20,'test-b','B','5511888888888','connected')");
        $pdo->exec("INSERT INTO campaigns (id,client_id,whatsapp_account_id,name,message_text,status) VALUES (300,10,100,'Permitida','','active'),(400,20,200,'Restrita','','active')");
        $pdo->exec("INSERT INTO campaign_community_instances (id,campaign_id,community_jid,community_sequence,community_name,status) VALUES (500,300,'test-500@g.us',1,'Comunidade teste','active'),(600,400,'test-600@g.us',1,'Outra','active')");
        $check = static function (bool $condition, string $message): void {
            if (!$condition) {
                throw new RuntimeException($message);
            }
        };
        $denied = static function (callable $action, string $message): void {
            try {
                $action();
            } catch (DomainException|InvalidArgumentException) {
                return;
            }
            throw new RuntimeException($message);
        };
        $repo = new McpAuthorizationRepository($pdo);
        $readGrant = $repo->create(1, 'https://test.example/read', 'Leitura', [10], [McpScopes::READ_CAMPAIGNS]);
        $readTools = new McpPollTools(new McpTokenContext(1, $readGrant, $repo, [McpScopes::READ_CAMPAIGNS]));
        $denied(fn () => $readTools->prepare(10, 300, 'Pergunta?', ['Sim', 'Não'], false, [500]), 'Concessão antiga preparou enquete.');
        $grant = $repo->create(1, 'https://test.example/poll', 'Enquete', [10], [McpScopes::PREPARE_POLLS]);
        $tools = new McpPollTools(new McpTokenContext(1, $grant, $repo, [McpScopes::PREPARE_POLLS]));
        $server = \Mcp\Server::builder()->setServerInfo('Poll Test', '0.1.0')->addTool([$tools, 'prepare'], name: 'grupizo_poll_prepare')->build();
        $check($server instanceof \Mcp\Server, 'SDK rejeitou esquema de preparação.');
        $denied(fn () => $tools->prepare(20, 400, 'Pergunta?', ['Sim', 'Não'], false, [600]), 'Enquete cruzou cliente.');
        $denied(fn () => $tools->prepare(10, 300, 'Pergunta?', ['Sim', 'Não'], false, [600]), 'Enquete aceitou comunidade de outro cliente.');
        $denied(fn () => $tools->prepare(10, 300, 'Pergunta?', ['Sim', 'sim'], false, [500]), 'Alternativas duplicadas foram aceitas.');
        $denied(fn () => $tools->prepare(10, 300, 'Pergunta?', ['Sim', 'Não'], false, [500, 500]), 'Destinos duplicados foram aceitos.');
        $prepared = $tools->prepare(10, 300, ' Pergunta? ', [' Sim ', 'Não'], true, [500]);
        $check($prepared['question'] === 'Pergunta?' && $prepared['options'] === ['Sim', 'Não'] && $prepared['selectable_count'] === 2
            && $prepared['target_count'] === 1 && $prepared['sent'] === false && $prepared['stored'] === false, 'Prévia incorreta.');
        $check((int) $pdo->query('SELECT COUNT(*) FROM campaign_broadcasts')->fetchColumn() === 0, 'Preparação criou disparo.');
        $check($repo->revoke($grant, 1), 'Revogação falhou.');
        $denied(fn () => $tools->prepare(10, 300, 'Pergunta?', ['Sim', 'Não'], false, [500]), 'Revogação não bloqueou prévia.');
        // Original: MCP: prévia de enquete valida limites, plano, isolamento e revogação sem criar ou enviar OK

        // As conferências acima lançam exceção se o comportamento do original não se mantiver.
        $this->addToAssertionCount(1);
    }
}
