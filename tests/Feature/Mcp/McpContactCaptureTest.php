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
 * Porte de tests/mcp_contact_capture_smoke.php do original.
 */
final class McpContactCaptureTest extends TestCase
{
    use CampaignFixtures;
    use TruncatesDatabase;

    public function testOriginalScenario(): void
    {
        config(['grupizo.legacy_env.MCP_WRITE_CONTACT_CAPTURE_ENABLED' => '1']);


        $pdo = LegacyDb::connection();
        $pdo->exec("INSERT INTO users (id,email,password_hash,email_verified_at) VALUES (1,'owner@example.test','x',CURRENT_TIMESTAMP)");
        $pdo->exec("INSERT INTO clients (id,user_id,name) VALUES (10,1,'Permitido'),(20,1,'Não consentido')");
        $this->legacyOrganizations();
        $pdo->exec("INSERT INTO whatsapp_accounts (id,client_id,connection_id,display_name,phone_number,connection_status) VALUES (100,10,'test-a','A','5511999999999','connected'),(200,20,'test-b','B','5511888888888','connected')");
        $pdo->exec("INSERT INTO campaigns (id,client_id,whatsapp_account_id,name,message_text,status) VALUES (300,10,100,'Permitida','','draft'),(400,20,200,'Restrita','','draft')");
        $pdo->exec("INSERT INTO campaign_community_instances (id,campaign_id,community_jid,community_sequence,community_name,status) VALUES (301,300,'test-301@g.us',1,'Permitida','active'),(401,400,'test-401@g.us',1,'Restrita','active')");
        $pdo->exec("INSERT INTO contact_tags (id,client_id,name) VALUES (501,10,'VIP'),(502,20,'Restrita')");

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
        $repo = new McpAuthorizationRepository($pdo);
        $readGrant = $repo->create(1, 'https://test.example/read', 'Leitura', [10], [McpScopes::READ_CONTACTS]);
        $readContext = new McpTokenContext(1, $readGrant, $repo, [McpScopes::READ_CONTACTS]);
        $reader = new McpReadTools($readContext);
        $readTools = new McpWriteTools($readContext);
        $settings = $reader->campaignContactsSettings(10, 300);
        $check($settings['automatic_capture'] === false && $settings['monitor_mode'] === 'all', 'Estado inicial incorreto.');
        $denied(fn () => $reader->campaignContactsSettings(20, 400), 'Leitura cruzou cliente não consentido.');
        $denied(fn () => $readTools->campaignContactsSettingsUpdate(10, 300, $settings['revision'], true, 'all', null, []), 'Concessão antiga alterou captura.');
        $grant = $repo->create(1, 'https://test.example/write', 'Escrita', [10], [McpScopes::CONFIGURE_CONTACT_CAPTURE]);
        $tools = new McpWriteTools(new McpTokenContext(1, $grant, $repo, [McpScopes::CONFIGURE_CONTACT_CAPTURE]));
        $server = \Mcp\Server::builder()->setServerInfo('Capture Test', '0.1.0')
            ->addTool([$tools, 'campaignContactsSettingsUpdate'], name: 'grupizo_campaign_contacts_settings_update')
            ->addTool([$reader, 'campaignContactsSettings'], name: 'grupizo_campaign_contacts_settings_get')->build();
        $check($server instanceof \Mcp\Server, 'SDK rejeitou os esquemas das ferramentas de captura.');
        $denied(fn () => $tools->campaignContactsSettingsUpdate(20, 400, $settings['revision'], true, 'all', null, []), 'Alteração cruzou cliente não consentido.');
        $denied(fn () => $tools->campaignContactsSettingsUpdate(10, 300, $settings['revision'], true, 'selected', 501, [401]), 'Comunidade de outro cliente foi aceita.');
        $denied(fn () => $tools->campaignContactsSettingsUpdate(10, 300, $settings['revision'], true, 'all', 502, []), 'Tag de outro cliente foi aceita.');
        $updated = $tools->campaignContactsSettingsUpdate(10, 300, $settings['revision'], true, 'selected', 501, [301]);
        $check($updated['automatic_capture'] && $updated['monitor_mode'] === 'selected' && $updated['monitored_community_ids'] === [301], 'Configuração não foi salva.');
        $check($reader->campaignContactsSettings(10, 300)['revision'] === $updated['revision'], 'Leitura não reflete mudança.');
        $denied(fn () => $tools->campaignContactsSettingsUpdate(10, 300, $settings['revision'], false, 'all', null, []), 'Revisão antiga sobrescreveu configuração.');
        $check((int) $pdo->query('SELECT automatic_capture FROM campaign_contact_settings WHERE campaign_id = 400')->fetchColumn() === 0, 'Campanha não consentida foi alterada.');
        $check((int) $pdo->query("SELECT COUNT(*) FROM security_audit_log WHERE event_name = 'mcp_campaign_contact_capture_configured'")->fetchColumn() === 1, 'Auditoria ausente ou duplicada.');
        $this->failingTrigger('audit_unavailable', 'INSERT', 'security_audit_log', null, 'auditoria indisponível');
        try {
            $tools->campaignContactsSettingsUpdate(10, 300, $updated['revision'], false, 'all', null, []);
            throw new RuntimeException('Mudança sem auditoria foi aceita.');
        } catch (PDOException) {
            $check($reader->campaignContactsSettings(10, 300)['revision'] === $updated['revision'], 'Falha de auditoria não reverteu configuração.');
        }
        $check($repo->revoke($grant, 1), 'Revogação falhou.');
        $denied(fn () => $tools->campaignContactsSettingsUpdate(10, 300, $updated['revision'], false, 'all', null, []), 'Revogação não bloqueou escrita.');
        config(['grupizo.legacy_env.MCP_WRITE_CONTACT_CAPTURE_ENABLED' => '0']);
        $check(!in_array(McpScopes::CONFIGURE_CONTACT_CAPTURE, app(McpScopes::class)->available(), true), 'Flag não ocultou a permissão de captura.');
        // Original: MCP: captura de contatos, revisão, isolamento, auditoria e revogação OK

        // As conferências acima lançam exceção se o comportamento do original não se mantiver.
        $this->addToAssertionCount(1);
    }
}
