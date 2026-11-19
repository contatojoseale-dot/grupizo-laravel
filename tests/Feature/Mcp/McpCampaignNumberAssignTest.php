<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Domain\Campaigns\CampaignRepository;
use App\Domain\Campaigns\CampaignWhatsAppAccountRepository;
use App\Domain\Mcp\McpApprovals;
use App\Domain\Mcp\McpAuthorizationRepository;
use App\Domain\Mcp\McpCampaignNumberAdditionTools;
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
 * Porte de tests/mcp_campaign_number_assign_smoke.php do original.
 */
final class McpCampaignNumberAssignTest extends TestCase
{
    use CampaignFixtures;
    use TruncatesDatabase;

    public function testOriginalScenario(): void
    {
        config(['grupizo.legacy_env.MCP_WRITE_CAMPAIGN_NUMBER_ASSIGN_ENABLED' => '1']);
        config(['grupizo.legacy_env.MCP_WRITE_APPROVALS_ENABLED' => '1']);


        $pdo = LegacyDb::connection();
        $pdo->exec("INSERT INTO users (id,email,password_hash,email_verified_at) VALUES (1,'owner@example.test','x',CURRENT_TIMESTAMP)");
        $pdo->exec("INSERT INTO clients (id,user_id,name) VALUES (10,1,'Permitido'),(20,1,'Não permitido')");
        $this->legacyOrganizations();
        $pdo->exec("INSERT INTO whatsapp_accounts (id,client_id,connection_id,display_name,phone_number,connection_status) VALUES
            (100,10,'actor','Actor','5511999999999','connected'),
            (101,10,'participant','Participant','5511888888888','connected'),
            (102,10,'uncertain','Uncertain','5511777777777','connected'),
            (200,20,'other','Other','5511666666666','connected')");
        $pdo->exec("INSERT INTO campaigns (id,client_id,whatsapp_account_id,name,message_text,status) VALUES
            (300,10,100,'Permitida','','active'),(301,10,100,'Incerta','','active'),
            (400,20,200,'Outra','','active')");
        $pdo->exec("INSERT INTO campaign_whatsapp_accounts (campaign_id,whatsapp_account_id,execution_weight,is_primary,provisioning_status) VALUES
            (300,100,100,true,'active'),(301,100,100,true,'active'),(400,200,100,true,'active')");
        $pdo->exec("INSERT INTO campaign_community_instances (id,campaign_id,community_jid,community_sequence,community_name,status) VALUES
            (500,300,'1111111111@g.us',1,'A','active'),(501,300,'2222222222@g.us',2,'B','active'),
            (502,301,'3333333333@g.us',1,'C','active')");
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
        $oldGrant = $repo->create(1, 'https://test.example/read', 'Read', [10], [McpScopes::READ_CAMPAIGNS]);
        $old = new McpCampaignNumberAdditionTools(new McpTokenContext(1, $oldGrant, $repo, [McpScopes::READ_CAMPAIGNS]));
        $denied(fn () => $old->prepare(10, 300, 101, 'old-number-assign-0001'), 'Leitura preparou associação.');
        $grant = $repo->create(1, 'https://test.example/assign', 'Assign', [10], [McpScopes::ADD_CAMPAIGN_NUMBER]);
        $tools = new McpCampaignNumberAdditionTools(new McpTokenContext(
            1,
            $grant,
            $repo,
            [McpScopes::ADD_CAMPAIGN_NUMBER]
        ));
        $server = \Mcp\Server::builder()->setServerInfo('Number Assign Test', '0.1.0')
            ->addTool([$tools, 'prepare'], name: 'grupizo_campaign_numbers_assign_prepare')
            ->addTool([$tools, 'assign'], name: 'grupizo_campaign_numbers_assign')
            ->addTool([$tools, 'status'], name: 'grupizo_campaign_numbers_assign_status')->build();
        $check($server instanceof \Mcp\Server, 'SDK rejeitou esquema de associação.');
        $denied(fn () => $tools->prepare(20, 400, 200, 'foreign-number-assign-0001'), 'Cliente não consentido.');
        $prepared = $tools->prepare(10, 300, 101, 'number-assign-prepare-0001');
        $check(count($prepared['expected_state']['targets']) === 2, 'Destinos não foram revisados.');
        $check($tools->prepare(10, 300, 101, 'number-assign-prepare-0001') === $prepared, 'Preparação duplicada.');
        $denied(
            fn () => $tools->assign(10, 300, 101, $prepared['expected_state'], $prepared['approval_id']),
            'Execução sem aprovação.'
        );
        app(McpApprovals::class)->decide($prepared['approval_id'], 1, true);
        $changed = $prepared['expected_state'];
        $changed['targets'][0]['id'] = 'different@g.us';
        $denied(
            fn () => $tools->assign(10, 300, 101, $changed, $prepared['approval_id']),
            'Destinos divergentes da aprovação.'
        );
        $result = $tools->assign(10, 300, 101, $prepared['expected_state'], $prepared['approval_id']);
        $check($result['status'] === 'queued' && $result['target_count'] === 2, 'Intenção não persistida.');
        $check(
            $tools->assign(10, 300, 101, $prepared['expected_state'], $prepared['approval_id']) === $result,
            'Repetição criou outra intenção.'
        );
        $check($tools->status(10, $prepared['approval_id']) === $result, 'Status não foi leitura pura.');
        $denied(fn () => app(CampaignRepository::class)->reserveNextCommunity(300, 1), 'Painel mudou destinos com associação pendente.');
        $denied(
            fn () => app(CampaignWhatsAppAccountRepository::class)->beginAddition(300, 101, 1),
            'Painel iniciou provisionamento paralelo à intenção MCP.'
        );
        $check(
            (int)$pdo->query("SELECT COUNT(*) FROM campaign_whatsapp_accounts WHERE campaign_id=300 AND whatsapp_account_id=101")->fetchColumn() === 0,
            'Preparação ou status criou associação.'
        );
        $posts = 0;
        $gets = 0;
        $post = static function (string $actor, string $participant, string $phone, array $targets) use (&$posts): array {
            $posts++;
            if ($actor !== 'actor' || $participant !== 'participant' || count($targets) !== 1) {
                throw new RuntimeException('Rota inesperada.');
            }
            return ['confirmed' => 1, 'failed' => 0];
        };
        $get = static function () use (&$gets): array {
            $gets++;
            return ['confirmed' => false];
        };
        $done = McpCampaignNumberAdditionTools::processOne($prepared['approval_id'], $post, $get);
        $check(
            $done['status'] === 'completed' && $done['confirmed_count'] === 2 && $posts === 2,
            'Não confirmou cada destino antes de ativar.'
        );
        $check(
            McpCampaignNumberAdditionTools::processOne($prepared['approval_id'], $post, $get) === $done && $posts === 2,
            'Repetição enviou novo POST.'
        );
        $check(
            (string)$pdo->query("SELECT provisioning_status FROM campaign_whatsapp_accounts WHERE campaign_id=300 AND whatsapp_account_id=101")->fetchColumn() === 'active',
            'Associação não foi ativada.'
        );
        $check(
            (int)$pdo->query("SELECT COUNT(*) FROM security_audit_log WHERE event_name='mcp_campaign_number_add_completed'")->fetchColumn() === 1,
            'Conclusão não auditada uma vez.'
        );

        $uncertain = $tools->prepare(10, 301, 102, 'uncertain-number-prepare-01');
        app(McpApprovals::class)->decide($uncertain['approval_id'], 1, true);
        $tools->assign(10, 301, 102, $uncertain['expected_state'], $uncertain['approval_id']);
        $uncertainPosts = 0;
        $unconfirmed = static function () use (&$uncertainPosts): ?array {
            $uncertainPosts++;
            return null;
        };
        $unknown = static fn (): array => ['confirmed' => false];
        $first = McpCampaignNumberAdditionTools::processOne($uncertain['approval_id'], $unconfirmed, $unknown);
        $check(
            $first['status'] === 'uncertain' && $uncertainPosts === 1,
            'Resultado incerto não foi persistido.'
        );
        $again = McpCampaignNumberAdditionTools::processOne($uncertain['approval_id'], $unconfirmed, $unknown);
        $check(
            $again['status'] === 'uncertain' && $uncertainPosts === 1,
            'Resultado incerto repetiu POST após reinício lógico.'
        );
        $repo->revoke($grant, 1);
        config(['grupizo.legacy_env.MCP_WRITE_CAMPAIGN_NUMBER_ASSIGN_ENABLED' => '0']);
        $confirmed = static fn (): array => ['confirmed' => true];
        $this->failingTrigger('mcp_number_audit_failure', 'INSERT', 'security_audit_log', "NEW.event_name='mcp_campaign_number_add_completed'", 'injected audit failure');
        try {
            McpCampaignNumberAdditionTools::processOne($uncertain['approval_id'], $unconfirmed, $confirmed);
            throw new RuntimeException('Ativação sem auditoria foi aceita.');
        } catch (PDOException) {
            $check(
                $pdo->query("SELECT provisioning_status FROM campaign_whatsapp_accounts WHERE campaign_id=301 AND whatsapp_account_id=102")->fetchColumn() === 'pending',
                'Falha de persistência não reverteu ativação.'
            );
            $check($uncertainPosts === 1, 'Falha de persistência repetiu efeito externo.');
        }
        $this->dropFailingTrigger('mcp_number_audit_failure', 'security_audit_log');
        $reconciled = McpCampaignNumberAdditionTools::processOne($uncertain['approval_id'], $unconfirmed, $confirmed);
        $check(
            $reconciled['status'] === 'completed' && $uncertainPosts === 1,
            'Flag/revogação impediram GET de reconciliação ou repetiram POST.'
        );
        $denied(fn () => $tools->status(10, $uncertain['approval_id']), 'Revogação manteve consulta protegida.');
        $check(!in_array(McpScopes::ADD_CAMPAIGN_NUMBER, app(McpScopes::class)->available(), true), 'Flag não ocultou scope.');
        // Original: MCP: associação durável por destino, aprovação, GET-only, repetição, revogação e resultado incerto OK

        // As conferências acima lançam exceção se o comportamento do original não se mantiver.
        $this->addToAssertionCount(1);
    }
}
