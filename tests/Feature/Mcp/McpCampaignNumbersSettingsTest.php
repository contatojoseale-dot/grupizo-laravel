<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Domain\Mcp\McpAuthorizationRepository;
use App\Domain\Mcp\McpReadTools;
use App\Domain\Mcp\McpScopes;
use App\Domain\Mcp\McpTokenContext;
use App\Domain\Mcp\McpWriteTools;
use App\Support\LegacyDb;
use DomainException;
use InvalidArgumentException;
use LogicException;
use PDOException;
use RuntimeException;
use Tests\Support\CampaignFixtures;
use Tests\Support\TruncatesDatabase;
use Tests\TestCase;

/**
 * Porte de tests/mcp_campaign_numbers_settings_smoke.php do original.
 */
final class McpCampaignNumbersSettingsTest extends TestCase
{
    use CampaignFixtures;
    use TruncatesDatabase;

    public function testOriginalScenario(): void
    {
        config(['grupizo.legacy_env.MCP_WRITE_CAMPAIGN_NUMBERS_ENABLED' => '1']);


        $pdo = LegacyDb::connection();
        $pdo->exec("INSERT INTO users (id,email,password_hash,email_verified_at) VALUES (1,'owner@example.test','x',CURRENT_TIMESTAMP)");
        $pdo->exec("INSERT INTO clients (id,user_id,name) VALUES (10,1,'Permitido'),(20,1,'Restrito')");
        $this->legacyOrganizations();
        $pdo->exec("INSERT INTO whatsapp_accounts (id,client_id,connection_id,display_name,phone_number,connection_status) VALUES (100,10,'test-a','A','5511999999999','connected'),(101,10,'test-c','C','5511777777777','connected'),(200,20,'test-b','B','5511888888888','connected')");
        $pdo->exec("INSERT INTO campaigns (id,client_id,whatsapp_account_id,name,message_text,status) VALUES (300,10,100,'Permitida','','active'),(400,20,200,'Restrita','','active')");
        $pdo->exec("INSERT INTO campaign_whatsapp_accounts (campaign_id,whatsapp_account_id,execution_weight,is_primary,provisioning_status) VALUES (300,100,50,true,'active'),(300,101,50,false,'active'),(400,200,100,true,'active')");

        $check = static function (bool $condition, string $message): void {
            if (!$condition) {
                throw new RuntimeException($message);
            }
        };
        $denied = static function (callable $action, string $message): void {
            try {
                $action();
            } catch (DomainException|InvalidArgumentException|LogicException) {
                return;
            }
            throw new RuntimeException($message);
        };
        $weights = static fn (int $a, int $b): array => [
            ['whatsapp_account_id' => 100, 'execution_weight' => $a],
            ['whatsapp_account_id' => 101, 'execution_weight' => $b],
        ];
        $repo = new McpAuthorizationRepository($pdo);
        $readGrant = $repo->create(1, 'https://test.example/read', 'Leitura', [10], [McpScopes::READ_CAMPAIGNS]);
        $reader = new McpReadTools(new McpTokenContext(1, $readGrant, $repo, [McpScopes::READ_CAMPAIGNS]));
        $readTools = new McpWriteTools(new McpTokenContext(1, $readGrant, $repo, [McpScopes::READ_CAMPAIGNS]));
        $check(count($reader->campaignNumbers(10, 300)['items']) === 2, 'Leitura dos números falhou.');
        $denied(fn () => $readTools->campaignNumbersSettingsUpdate(10, 300, $weights(50, 50), $weights(60, 40)), 'Concessão antiga alterou pesos.');

        $grant = $repo->create(1, 'https://test.example/write', 'Escrita', [10], [McpScopes::CONFIGURE_CAMPAIGN_NUMBERS]);
        $tools = new McpWriteTools(new McpTokenContext(1, $grant, $repo, [McpScopes::CONFIGURE_CAMPAIGN_NUMBERS]));
        $server = \Mcp\Server::builder()->setServerInfo('Number Weights Test', '0.1.0')
            ->addTool([$tools, 'campaignNumbersSettingsUpdate'], name: 'grupizo_campaign_numbers_settings_update')->build();
        $check($server instanceof \Mcp\Server, 'SDK rejeitou esquema dos pesos.');
        $denied(fn () => $tools->campaignNumbersSettingsUpdate(
            20,
            400,
            [['whatsapp_account_id' => 200, 'execution_weight' => 100]],
            [['whatsapp_account_id' => 200, 'execution_weight' => 100]]
        ), 'Cliente não consentido alterou pesos.');
        $denied(fn () => $tools->campaignNumbersSettingsUpdate(
            10,
            300,
            $weights(50, 50),
            [['whatsapp_account_id' => 100, 'execution_weight' => 50], ['whatsapp_account_id' => 200, 'execution_weight' => 50]]
        ), 'Número de outro cliente foi aceito.');
        $denied(fn () => $tools->campaignNumbersSettingsUpdate(10, 300, $weights(50, 50), $weights(60, 60)), 'Soma acima de 100 foi aceita.');
        $result = $tools->campaignNumbersSettingsUpdate(10, 300, $weights(50, 50), $weights(60, 40));
        $check($result['changed'] === true && $result['weights'] === $weights(60, 40), 'Distribuição não foi atualizada.');
        $check((int) $pdo->query('SELECT execution_weight FROM campaign_whatsapp_accounts WHERE campaign_id = 400')->fetchColumn() === 100, 'Campanha de outro cliente foi alterada.');
        $denied(fn () => $tools->campaignNumbersSettingsUpdate(10, 300, $weights(50, 50), $weights(70, 30)), 'Estado anterior obsoleto sobrescreveu edição concorrente.');
        $unchanged = $tools->campaignNumbersSettingsUpdate(10, 300, $weights(60, 40), $weights(60, 40));
        $check($unchanged['changed'] === false, 'Repetição sem mudança foi tratada como alteração.');
        $check((int) $pdo->query("SELECT COUNT(*) FROM security_audit_log WHERE event_name = 'mcp_campaign_whatsapp_weights_updated'")->fetchColumn() === 1, 'Auditoria ausente ou duplicada.');
        $equal = $tools->campaignNumbersSettingsUpdate(10, 300, $weights(60, 40), $weights(1, 1), 'equal');
        $check($equal['distribution_mode'] === 'equal' && $equal['weights'] === $weights(1, 1), 'MCP equal mode rejected unit weights.');
        $check($reader->campaignNumbers(10, 300)['distribution_mode'] === 'equal', 'Read failed to distinguish unit weights from percentages.');
        $denied(fn () => $tools->campaignNumbersSettingsUpdate(10, 300, $weights(1, 1), $weights(1, 1), 'custom'), 'Custom mode accepted a non-100 total.');
        $tools->campaignNumbersSettingsUpdate(10, 300, $weights(1, 1), $weights(60, 40), 'custom');
        $this->failingTrigger('audit_unavailable', 'INSERT', 'security_audit_log', null, 'auditoria indisponível');
        try {
            $tools->campaignNumbersSettingsUpdate(10, 300, $weights(60, 40), $weights(70, 30));
            throw new RuntimeException('Mudança sem auditoria foi aceita.');
        } catch (PDOException) {
            $check(
                (int) $pdo->query('SELECT execution_weight FROM campaign_whatsapp_accounts WHERE campaign_id = 300 AND whatsapp_account_id = 100')->fetchColumn() === 60,
                'Falha da auditoria não reverteu a distribuição.'
            );
        }
        $check($repo->revoke($grant, 1), 'Revogação falhou.');
        $denied(fn () => $tools->campaignNumbersSettingsUpdate(10, 300, $weights(60, 40), $weights(50, 50)), 'Revogação manteve a escrita.');
        config(['grupizo.legacy_env.MCP_WRITE_CAMPAIGN_NUMBERS_ENABLED' => '0']);
        $check(!in_array(McpScopes::CONFIGURE_CAMPAIGN_NUMBERS, app(McpScopes::class)->available(), true), 'Flag não ocultou nova permissão.');
        // Original: MCP: pesos dos números, concorrência, isolamento, auditoria e revogação OK

        // As conferências acima lançam exceção se o comportamento do original não se mantiver.
        $this->addToAssertionCount(1);
    }
}
