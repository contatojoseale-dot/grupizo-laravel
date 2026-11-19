<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Domain\Mcp\McpAuthorizationRepository;
use App\Domain\Mcp\McpGroupMetadataTools;
use App\Domain\Mcp\McpReadTools;
use App\Domain\Mcp\McpScopes;
use App\Domain\Mcp\McpTokenContext;
use App\Support\LegacyDb;
use DomainException;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use Tests\Support\CampaignFixtures;
use Tests\Support\TruncatesDatabase;
use Tests\TestCase;

/**
 * Porte de tests/mcp_group_metadata_edit_smoke.php do original.
 */
final class McpGroupMetadataEditTest extends TestCase
{
    use CampaignFixtures;
    use TruncatesDatabase;

    public function testOriginalScenario(): void
    {
        config(['grupizo.legacy_env.MCP_WRITE_GROUP_METADATA_ENABLED' => '1']);


        $pdo = LegacyDb::connection();
        $pdo->exec("INSERT INTO users (id,email,password_hash,email_verified_at) VALUES (1,'owner@example.test','x',CURRENT_TIMESTAMP)");
        $pdo->exec("INSERT INTO clients (id,user_id,name) VALUES (10,1,'Permitido'),(20,1,'Restrito')");
        $this->legacyOrganizations();
        $pdo->exec("INSERT INTO whatsapp_accounts (id,client_id,connection_id,display_name,phone_number,connection_status) VALUES (100,10,'test-a','A','5511999999999','connected'),(200,20,'test-b','B','5511888888888','connected')");
        $pdo->exec("INSERT INTO whatsapp_group_catalog (id,whatsapp_account_id,group_jid,entity_type,group_name,group_description,availability_status) VALUES (1,100,'10000000@g.us','group','Antigo','Descrição antiga','active'),(2,100,'20000000@g.us','community','Comunidade','Descrição comunidade','active'),(3,200,'30000000@g.us','group','Restrito','Não alterar','active')");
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
        $readGrant = $repo->create(1, 'https://test.example/read', 'Leitura', [10], [McpScopes::READ_GROUPS]);
        $grant = $repo->create(1, 'https://test.example/edit', 'Edição', [10], [McpScopes::EDIT_GROUP_METADATA]);
        $remote = [
            '10000000@g.us' => ['name' => 'Antigo', 'description' => 'Descrição antiga'],
            '20000000@g.us' => ['name' => 'Comunidade', 'description' => 'Descrição comunidade'],
            '30000000@g.us' => ['name' => 'Restrito', 'description' => 'Não alterar'],
        ];
        $posts = 0;
        $apply = static function (string $connection, string $jid, string $name, string $description) use (&$remote, &$posts): ?array {
            $posts++;
            $remote[$jid] = ['name' => $name, 'description' => $description];
            return ['ok' => true];
        };
        $status = static fn (string $connection): ?array => ['status' => 'connected'];
        $entities = static function (string $connection) use (&$remote): ?array {
            return ['groups' => [['groupId' => '10000000@g.us', ...$remote['10000000@g.us']]],
                'communities' => [['communityId' => '20000000@g.us', ...$remote['20000000@g.us']]],
                'operation' => ['stale' => false]];
        };
        $read = new McpGroupMetadataTools(new McpTokenContext(1, $readGrant, $repo, [McpScopes::READ_GROUPS]), $status, $entities, $apply, $apply);
        $tools = new McpGroupMetadataTools(new McpTokenContext(1, $grant, $repo, [McpScopes::EDIT_GROUP_METADATA]), $status, $entities, $apply, $apply);
        $server = \Mcp\Server::builder()->setServerInfo('Group Edit Test', '0.1.0')
            ->addTool([$tools, 'updateForMcp'], name: 'grupizo_group_metadata_update')
            ->addTool([$tools, 'updateStatus'], name: 'grupizo_group_metadata_update_status')->build();
        $check($server instanceof \Mcp\Server, 'SDK rejeitou o esquema das ferramentas.');
        $readTools = new McpReadTools(new McpTokenContext(1, $readGrant, $repo, [McpScopes::READ_GROUPS]));
        $listed = $readTools->groups(10)['items'];
        $byId = array_column($listed, null, 'id');
        $check($byId[1]['description'] === 'Descrição antiga' && !isset($byId[3]), 'Consulta omitiu descrição ou expôs outro cliente.');
        try {
            $tools->updateForMcp(10, 1, 'Antigo', '', 'Antigo', 'Descrição nova', 'description-conflict-test');
            throw new RuntimeException('Descrição presumida aceita.');
        } catch (\Mcp\Exception\ToolCallException $error) {
            $check(str_contains($error->getMessage(), 'Consulte groups'), 'Erro não orienta nova consulta.');
        }
        $check($posts === 0 && (int)$pdo->query('SELECT COUNT(*) FROM mcp_group_metadata_edits')->fetchColumn() === 0, 'Conflito criou intenção ou efeito externo.');
        $denied(fn () => $read->update(10, 1, 'Antigo', 'Descrição antiga', 'Novo', 'Descrição nova', str_repeat('a', 20)), 'Concessão antiga de leitura alterou grupo.');
        $denied(fn () => $tools->update(20, 3, 'Restrito', 'Não alterar', 'Novo', 'Outra', str_repeat('b', 20)), 'Cliente não consentido alterado.');
        $denied(fn () => $tools->update(10, 3, 'Restrito', 'Não alterar', 'Novo', 'Outra', str_repeat('c', 20)), 'Grupo de outro cliente alterado.');
        $denied(fn () => $tools->update(10, 1, 'Nome obsoleto', 'Descrição antiga', 'Novo', 'Descrição nova', str_repeat('d', 20)), 'Conflito ignorado.');
        $result = $tools->update(10, 1, 'Antigo', 'Descrição antiga', 'Novo', 'Descrição nova', str_repeat('e', 20));
        $check($result['status'] === 'pending_confirmation' && $posts === 0, 'Requisição MCP executou alteração externa.');
        $result = McpGroupMetadataTools::processOne($result['intent_id'], $status, $entities, $apply, $apply);
        $check($result['status'] === 'updated' && $posts === 1, 'Grupo não foi confirmado.');
        $check($pdo->query('SELECT group_name FROM whatsapp_group_catalog WHERE id=1')->fetchColumn() === 'Novo', 'Catálogo não sincronizado após confirmação.');
        $check(
            $tools->update(10, 1, 'Antigo', 'Descrição antiga', 'Novo', 'Descrição nova', str_repeat('e', 20))['status'] === 'updated' && $posts === 1,
            'Repetição reenviou edição.'
        );
        $denied(fn () => $tools->update(10, 1, 'Antigo', 'Descrição antiga', 'Outro', 'Descrição nova', str_repeat('e', 20)), 'Chave reutilizada com parâmetros diferentes.');
        $pdo->exec("INSERT INTO mcp_group_metadata_edits (authorization_id,user_id,client_id,catalog_id,connection_id,entity_jid,entity_type,idempotency_key,params_sha256,expected_name,expected_description,new_name,new_description) "
            . "VALUES ($grant,1,10,2,'test-a','20000000@g.us','community','" . str_repeat('p', 20) . "','" . str_repeat('0', 64) . "','Comunidade','Descrição comunidade','Não enviar','Outro texto')");
        $pendingIntent = (int) $pdo->lastInsertId();
        $check(
            $tools->updateStatus(10, $pendingIntent)['status'] === 'pending_confirmation' && $posts === 1,
            'Consulta de status iniciou uma alteração externa.'
        );
        $check(
            $pdo->query('SELECT status FROM mcp_group_metadata_edits WHERE id=' . $pendingIntent)->fetchColumn() === 'pending',
            'Consulta de status assumiu uma intenção ainda não despachada.'
        );
        $pdo->exec('DELETE FROM mcp_group_metadata_edits WHERE id=' . $pendingIntent);

        $uncertainPosts = 0;
        $uncertain = static function (string $connection, string $jid, string $name, string $description) use (&$uncertainPosts): ?array {
            $uncertainPosts++;
            throw new RuntimeException('Resposta externa perdida');
        };
        $uncertainTools = new McpGroupMetadataTools(new McpTokenContext(1, $grant, $repo, [McpScopes::EDIT_GROUP_METADATA]), $status, $entities, $uncertain, $uncertain);
        $waiting = $uncertainTools->update(10, 2, 'Comunidade', 'Descrição comunidade', 'Nova Comunidade', 'Nova descrição', str_repeat('f', 20));
        $check($uncertainPosts === 0, 'Preparação executou POST.');
        $waiting = McpGroupMetadataTools::processOne($waiting['intent_id'], $status, $entities, $uncertain, $uncertain);
        $check($waiting['status'] === 'pending_confirmation' && $uncertainPosts === 1, 'Resultado incerto não foi preservado.');
        $check(McpGroupMetadataTools::hasBlockingIntent(2), 'Painel não bloqueou edição ou saída durante resposta incerta.');
        $check(
            $uncertainTools->updateStatus(10, $waiting['intent_id'])['status'] === 'pending_confirmation' && $uncertainPosts === 1,
            'Consulta repetiu alteração externa.'
        );
        $check($pdo->query('SELECT group_name FROM whatsapp_group_catalog WHERE id=2')->fetchColumn() === 'Comunidade', 'Resposta incerta alterou catálogo.');
        $check($repo->revoke($grant, 1), 'Revogação falhou.');
        config(['grupizo.legacy_env.MCP_WRITE_GROUP_METADATA_ENABLED' => '0']);
        $remote['20000000@g.us'] = ['name' => 'Nova Comunidade', 'description' => 'Nova descrição'];
        $check(
            McpGroupMetadataTools::processOne($waiting['intent_id'], $status, $entities, $uncertain, $uncertain)['status'] === 'updated' && $uncertainPosts === 1,
            'Reconciliador não confirmou comunidade ou repetiu POST.'
        );
        $check(!McpGroupMetadataTools::hasBlockingIntent(2), 'Painel permaneceu bloqueado após confirmação.');
        $check(
            (int) $pdo->query("SELECT COUNT(*) FROM security_audit_log WHERE event_name='mcp_group_metadata_updated'")->fetchColumn() === 2,
            'Auditoria das alterações ausente.'
        );
        $denied(fn () => $tools->updateStatus(10, $waiting['intent_id']), 'Revogação manteve consulta e edição.');
        config(['grupizo.legacy_env.MCP_WRITE_GROUP_METADATA_ENABLED' => '0']);
        $check(!in_array(McpScopes::EDIT_GROUP_METADATA, app(McpScopes::class)->available(), true), 'Flag não ocultou permissão.');
        // Original: MCP: edição de metadados, isolamento, idempotência, reconciliação, auditoria e revogação OK

        // As conferências acima lançam exceção se o comportamento do original não se mantiver.
        $this->addToAssertionCount(1);
    }
}
