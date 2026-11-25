<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Domain\Mcp\McpApprovals;
use App\Domain\Mcp\McpAuthorizationRepository;
use App\Domain\Mcp\McpCampaignNumberRemovalTools;
use App\Domain\Mcp\McpScopes;
use App\Domain\Mcp\McpTokenContext;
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
 * Porte de tests/mcp_campaign_number_remove_smoke.php do original.
 */
final class McpCampaignNumberRemoveTest extends TestCase
{
    use CampaignFixtures;
    use TruncatesDatabase;

    public function testOriginalScenario(): void
    {
        config(['grupizo.legacy_env.MCP_WRITE_CAMPAIGN_NUMBER_REMOVE_ENABLED' => '1']);
        config(['grupizo.legacy_env.MCP_WRITE_CAMPAIGN_NUMBERS_ENABLED' => '1']);
        config(['grupizo.legacy_env.MCP_WRITE_APPROVALS_ENABLED' => '1']);


        $pdo = LegacyDb::connection();
        $pdo->exec("INSERT INTO users (id,email,password_hash,email_verified_at) VALUES (1,'owner@example.test','x',CURRENT_TIMESTAMP)");
        $pdo->exec("INSERT INTO clients (id,user_id,name) VALUES (10,1,'Permitido'),(20,1,'Outro')");
        $this->legacyOrganizations();
        $pdo->exec("INSERT INTO whatsapp_accounts (id,client_id,connection_id,display_name,phone_number,connection_status) VALUES
            (100,10,'a','A','5511999999999','connected'),(101,10,'b','B','5511888888888','connected'),
            (102,10,'c','C','5511777777777','connected'),(200,20,'other','Other','5511666666666','connected')");
        $pdo->exec("INSERT INTO campaigns (id,client_id,whatsapp_account_id,name,message_text,status) VALUES
            (300,10,100,'Permitida','','active'),(400,20,200,'Outra','','active')");
        $pdo->exec("INSERT INTO campaign_whatsapp_accounts (campaign_id,whatsapp_account_id,execution_weight,is_primary,provisioning_status) VALUES
            (300,100,50,true,'active'),(300,101,50,false,'active'),(400,200,100,true,'active')");
        $check = static fn (bool $ok, string $message) => $ok ?: throw new RuntimeException($message);
        $denied = static function (callable $action, string $message): void {
            try {
                $action();
            } catch (DomainException|InvalidArgumentException|LogicException) {
                return;
            }
            throw new RuntimeException($message);
        };
        $repo = new McpAuthorizationRepository($pdo);
        $oldGrant = $repo->create(1, 'https://test.example/old', 'Old', [10], [McpScopes::CONFIGURE_CAMPAIGN_NUMBERS]);
        $old = new McpCampaignNumberRemovalTools(new McpTokenContext(
            1,
            $oldGrant,
            $repo,
            [McpScopes::CONFIGURE_CAMPAIGN_NUMBERS]
        ));
        $denied(fn () => $old->prepare(10, 300, 101, 'old-account-remove-0001'), 'Grant de pesos removeu número.');
        $grant = $repo->create(1, 'https://test.example/remove', 'Remove', [10], [McpScopes::REMOVE_CAMPAIGN_NUMBER]);
        $tools = new McpCampaignNumberRemovalTools(new McpTokenContext(
            1,
            $grant,
            $repo,
            [McpScopes::REMOVE_CAMPAIGN_NUMBER]
        ));
        $server = \Mcp\Server::builder()->setServerInfo('Number Removal Test', '0.1.0')
            ->addTool([$tools, 'prepare'], name: 'grupizo_campaign_numbers_remove_prepare')
            ->addTool([$tools, 'remove'], name: 'grupizo_campaign_numbers_remove')->build();
        $check($server instanceof \Mcp\Server, 'SDK rejeitou esquema da remoção.');
        $denied(fn () => $tools->prepare(20, 400, 200, 'foreign-remove-0001'), 'Cliente não autorizado foi aceito.');
        $denied(fn () => $tools->prepare(10, 300, 102, 'missing-remove-0001'), 'Número sem vínculo foi aceito.');
        $prepared = $tools->prepare(10, 300, 101, 'number-remove-prepare-0001');
        $check($tools->prepare(10, 300, 101, 'number-remove-prepare-0001') === $prepared, 'Preparação não idempotente.');
        $denied(
            fn () => $tools->remove(10, 300, 101, $prepared['expected_accounts'], $prepared['approval_id']),
            'Remoção sem aprovação foi aceita.'
        );
        app(McpApprovals::class)->decide($prepared['approval_id'], 1, true);
        $tampered = $prepared['expected_accounts'];
        $tampered[0]['execution_weight'] = 99;
        $denied(
            fn () => $tools->remove(10, 300, 101, $tampered, $prepared['approval_id']),
            'Parâmetros diferentes da aprovação foram aceitos.'
        );
        $pdo->exec("INSERT INTO campaign_broadcasts (campaign_id,whatsapp_account_id,message_text,delivery_mode,status) VALUES (300,100,'Teste','scheduled','scheduled')");
        $denied(
            fn () => $tools->remove(10, 300, 101, $prepared['expected_accounts'], $prepared['approval_id']),
            'Agendamento ativo não bloqueou remoção.'
        );
        $pdo->exec("UPDATE campaign_broadcasts SET status='completed' WHERE campaign_id=300");
        $pdo->exec("UPDATE campaign_whatsapp_accounts SET execution_weight=60 WHERE campaign_id=300 AND whatsapp_account_id=100");
        $denied(
            fn () => $tools->remove(10, 300, 101, $prepared['expected_accounts'], $prepared['approval_id']),
            'Estado concorrente sobrescrito.'
        );
        $pdo->exec("UPDATE campaign_whatsapp_accounts SET execution_weight=50 WHERE campaign_id=300 AND whatsapp_account_id=100");
        $result = $tools->remove(10, 300, 101, $prepared['expected_accounts'], $prepared['approval_id']);
        $check($result['removed_account_id'] === 101 && $result['whatsapp_memberships_unchanged'], 'Resultado incorreto.');
        $check(
            (int)$pdo->query('SELECT COUNT(*) FROM campaign_whatsapp_accounts WHERE campaign_id=300')->fetchColumn() === 1,
            'Vínculo não removido.'
        );
        $check(
            (int)$pdo->query('SELECT COUNT(*) FROM whatsapp_accounts WHERE id=101')->fetchColumn() === 1,
            'Conexão WhatsApp foi excluída.'
        );
        $check(
            $tools->remove(10, 300, 101, $prepared['expected_accounts'], $prepared['approval_id']) === $result,
            'Repetição não retornou resultado persistido.'
        );
        $check(
            (int)$pdo->query("SELECT COUNT(*) FROM security_audit_log WHERE event_name='mcp_campaign_whatsapp_account_removed'")->fetchColumn() === 1,
            'Auditoria ausente ou repetida.'
        );
        $pdo->exec("INSERT INTO campaign_whatsapp_accounts (campaign_id,whatsapp_account_id,execution_weight,is_primary,provisioning_status) VALUES (300,102,0,false,'active')");
        $auditPrepared = $tools->prepare(10, 300, 102, 'remove-audit-rollback-0001');
        app(McpApprovals::class)->decide($auditPrepared['approval_id'], 1, true);
        $this->failingTrigger('audit_unavailable', 'INSERT', 'security_audit_log', null, 'auditoria indisponível');
        try {
            $tools->remove(10, 300, 102, $auditPrepared['expected_accounts'], $auditPrepared['approval_id']);
            throw new RuntimeException('Remoção sem auditoria foi aceita.');
        } catch (PDOException) {
            $check(
                (int)$pdo->query('SELECT COUNT(*) FROM campaign_whatsapp_accounts WHERE campaign_id=300 AND whatsapp_account_id=102')->fetchColumn() === 1,
                'Falha de auditoria não reverteu remoção.'
            );
            $query = $pdo->prepare('SELECT status FROM mcp_operation_approvals WHERE id=?');
            $query->execute([$auditPrepared['approval_id']]);
            $check($query->fetchColumn() === 'approved', 'Falha consumiu aprovação sem concluir alteração.');
        }
        $repo->revoke($grant, 1);
        $denied(
            fn () => $tools->remove(10, 300, 101, $prepared['expected_accounts'], $prepared['approval_id']),
            'Revogação não bloqueou repetição.'
        );
        config(['grupizo.legacy_env.MCP_WRITE_CAMPAIGN_NUMBER_REMOVE_ENABLED' => '0']);
        $check(!in_array(McpScopes::REMOVE_CAMPAIGN_NUMBER, app(McpScopes::class)->available(), true), 'Flag não ocultou escopo.');
        // Original: MCP: remoção de número, aprovação, concorrência, isolamento, idempotência e revogação OK

        // As conferências acima lançam exceção se o comportamento do original não se mantiver.
        $this->addToAssertionCount(1);
    }
}
