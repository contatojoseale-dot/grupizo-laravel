<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Domain\Campaigns\CampaignRepository;
use App\Domain\Campaigns\CampaignSmartLinkRepository;
use App\Domain\Mcp\McpAdvancedDraftTools;
use App\Domain\Mcp\McpAuthorizationRepository;
use App\Domain\Mcp\McpCampaignCoverTools;
use App\Domain\Mcp\McpContentAssets;
use App\Domain\Mcp\McpReadTools;
use App\Domain\Mcp\McpScopes;
use App\Domain\Mcp\McpTokenContext;
use App\Domain\Mcp\McpWriteTools;
use App\Domain\Media\ManagedMedia;
use App\Support\LegacyDb;
use DomainException;
use InvalidArgumentException;
use PDOException;
use RuntimeException;
use Tests\Support\CampaignFixtures;
use Tests\Support\TruncatesDatabase;
use Tests\TestCase;

/**
 * Porte de tests/mcp_campaign_tombstone_repository_smoke.php do original.
 */
final class McpCampaignTombstoneRepositoryTest extends TestCase
{
    use CampaignFixtures;
    use TruncatesDatabase;

    public function testOriginalScenario(): void
    {
        config(['grupizo.legacy_env.MCP_WRITE_CAMPAIGNS_ENABLED' => '1']);
        config(['grupizo.legacy_env.MCP_WRITE_CAMPAIGN_COVER_ENABLED' => '1']);
        config(['grupizo.legacy_env.MCP_WRITE_CAMPAIGN_LINKS_ENABLED' => '1']);
        config(['grupizo.legacy_env.MCP_WRITE_CAMPAIGN_CREATE_ENABLED' => '1']);
        config(['grupizo.legacy_env.MCP_WRITE_DRAFTS_ENABLED' => '1']);
        config(['grupizo.legacy_env.MCP_WRITE_DRAFT_DELETE_ENABLED' => '1']);
        config(['grupizo.legacy_env.MCP_WRITE_REPORTS_ENABLED' => '1']);


        $pdo = LegacyDb::connection();
        $pdo->exec("INSERT INTO users (id,email,password_hash,email_verified_at) VALUES (1,'owner@example.test','x',CURRENT_TIMESTAMP)");
        $pdo->exec("INSERT INTO clients (id,user_id,name) VALUES (10,1,'Permitido'),(20,1,'Não consentido')");
        $this->legacyOrganizations();
        $pdo->exec("INSERT INTO whatsapp_accounts (id,client_id,connection_id,display_name,phone_number,connection_status) VALUES (100,10,'test-a','A','5511999999999','connected'),(200,20,'test-b','B','5511888888888','connected')");
        $pdo->exec("INSERT INTO campaigns (id,client_id,whatsapp_account_id,name,message_text,status) VALUES (300,10,100,'Original','', 'draft'),(400,20,200,'Restrita','', 'draft')");
        $pdo->exec("INSERT INTO campaign_community_instances (id,campaign_id,community_jid,community_sequence,community_name,status) VALUES (301,300,'test-301@g.us',1,'Permitida','active'),(401,400,'test-401@g.us',1,'Restrita','active')");
        $pdo->exec("UPDATE users SET plan_code = 'plus' WHERE id = 1");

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
        $oldGrant = $repo->create(1, 'https://test.example/metadata', 'Antigo', [10], [McpScopes::READ_CAMPAIGNS]);
        $oldTools = new McpWriteTools(new McpTokenContext(1, $oldGrant, $repo, [McpScopes::READ_CAMPAIGNS]));
        $denied(fn () => $oldTools->campaignUpdate(10, 300, 'Original', 'Novo'), 'Concessão somente leitura alterou campanha.');
        $grant = $repo->create(1, 'https://test.example/metadata', 'Novo', [10], [McpScopes::EDIT_CAMPAIGNS]);
        $wrongToken = new McpWriteTools(new McpTokenContext(1, $grant, $repo, [McpScopes::READ_CAMPAIGNS]));
        $denied(fn () => $wrongToken->campaignUpdate(10, 300, 'Original', 'Novo'), 'Token sem escrita alterou campanha.');
        $tools = new McpWriteTools(new McpTokenContext(1, $grant, $repo, [McpScopes::EDIT_CAMPAIGNS]));
        $denied(fn () => $tools->campaignUpdate(20, 400, 'Restrita', 'Invasão'), 'Campanha de outro cliente foi alterada.');
        $denied(fn () => $tools->campaignUpdate(10, 300, 'Nome errado', 'Novo'), 'Conflito de edição foi ignorado.');
        $result = $tools->campaignUpdate(10, 300, 'Original', 'Novo');
        $check($result['changed'] && $result['name'] === 'Novo', 'Campanha não foi editada.');
        $check($pdo->query('SELECT name FROM campaigns WHERE id = 300')->fetchColumn() === 'Novo', 'Edição não foi persistida.');
        $check($pdo->query('SELECT name FROM campaigns WHERE id = 400')->fetchColumn() === 'Restrita', 'Campanha não consentida foi alterada.');
        $check((int) $pdo->query("SELECT COUNT(*) FROM security_audit_log WHERE event_name = 'mcp_campaign_updated'")->fetchColumn() === 1, 'Edição não foi auditada.');
        $coverGrant = $repo->create(1, 'https://test.example/metadata', 'Capas', [10], [McpScopes::EDIT_CAMPAIGN_COVER]);
        $coverTools = new McpCampaignCoverTools(new McpTokenContext(1, $coverGrant, $repo, [McpScopes::EDIT_CAMPAIGN_COVER]));
        $oldCoverRevision = hash('sha256', '');
        $png = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aN9kAAAAASUVORK5CYII=';
        $denied(fn () => (new McpCampaignCoverTools(new McpTokenContext(1, $oldGrant, $repo, [McpScopes::READ_CAMPAIGNS])))
            ->update(10, 300, $oldCoverRevision, $png, false, 'cover-oldgrant-0001'), 'Concessão antiga alterou a capa.');
        $denied(fn () => $coverTools->update(20, 400, $oldCoverRevision, $png, false, 'cover-crossclient-01'), 'Capa cruzou cliente não consentido.');
        $cover = $coverTools->update(10, 300, $oldCoverRevision, $png, false, 'cover-image-create-01');
        $check($cover['changed'] && $cover['has_cover'] && $cover['cover_revision'] !== $oldCoverRevision, 'Capa não foi salva.');
        $check($coverTools->update(10, 300, $oldCoverRevision, $png, false, 'cover-image-create-01') === $cover, 'Repetição da capa criou outra imagem.');
        $coverPath = $pdo->query('SELECT campaign_image_path FROM campaigns WHERE id=300')->fetchColumn();
        $check(is_string($coverPath) && app(ManagedMedia::class)->resolveStoredPath($coverPath, 'campaign-images') !== null, 'Capa persistida não usa storage gerenciado.');
        $denied(fn () => $coverTools->update(10, 300, $oldCoverRevision, null, true, 'cover-stale-remove-01'), 'Capa concorrente foi removida.');
        $removedCover = $coverTools->update(10, 300, $cover['cover_revision'], null, true, 'cover-remove-image-01');
        $check(
            $removedCover['changed'] && !$removedCover['has_cover'] && $removedCover['cover_revision'] === $oldCoverRevision,
            'Remoção da capa não concluiu.'
        );
        $check($pdo->query('SELECT campaign_image_path FROM campaigns WHERE id=300')->fetchColumn() === null
            && app(ManagedMedia::class)->resolveStoredPath($coverPath, 'campaign-images') === null, 'Arquivo antigo da capa permaneceu ativo.');
        $check(
            (int)$pdo->query("SELECT COUNT(*) FROM security_audit_log WHERE event_name='mcp_campaign_cover_updated'")->fetchColumn() === 2,
            'Capa não foi auditada exatamente duas vezes.'
        );
        $check($tools->campaignUpdate(10, 300, 'Novo', 'Novo')['changed'] === false, 'Edição idempotente alterou campanha.');
        $denied(fn () => $tools->campaignUpdate(10, 300, 'Original', 'Outra'), 'Edição concorrente sobrescreveu nome.');
        $linkGrant = $repo->create(1, 'https://test.example/metadata', 'Link', [10], [McpScopes::EDIT_CAMPAIGN_LINKS]);
        $linkTools = new McpWriteTools(new McpTokenContext(1, $linkGrant, $repo, [McpScopes::EDIT_CAMPAIGN_LINKS]));
        $denied(fn () => $linkTools->campaignLinkUpdate(20, 400, '', '', 'invasao'), 'Link de cliente não consentido foi alterado.');
        $link = $linkTools->campaignLinkUpdate(10, 300, '', '', 'oferta-vip');
        $check($link['changed'] && $link['url'] === 'https://' . app(CampaignSmartLinkRepository::class)->defaultHostname() . '/oferta-vip', 'Link de campanha incorreto.');
        $denied(fn () => $linkTools->campaignLinkUpdate(10, 300, '', '', 'outro'), 'Conflito de link não foi detectado.');
        $check($linkTools->campaignLinkUpdate(10, 300, app(CampaignSmartLinkRepository::class)->defaultHostname(), 'oferta-vip', 'oferta-vip')['changed'] === false, 'Repetição alterou link.');
        $check((int) $pdo->query("SELECT COUNT(*) FROM security_audit_log WHERE event_name = 'mcp_campaign_link_updated'")->fetchColumn() === 1, 'Link não foi auditado.');
        $createGrant = $repo->create(1, 'https://test.example/metadata', 'Criar', [10], [McpScopes::CREATE_CAMPAIGNS]);
        $createTools = new McpWriteTools(new McpTokenContext(1, $createGrant, $repo, [McpScopes::CREATE_CAMPAIGNS]));
        $createWrongToken = new McpWriteTools(new McpTokenContext(1, $createGrant, $repo, [McpScopes::READ_CAMPAIGNS]));
        $denied(fn () => $createWrongToken->campaignCreate(10, 100, 'Indevida', 'missing-scope-0001'), 'Token sem criação gerou campanha.');
        $denied(fn () => $createTools->campaignCreate(20, 200, 'Indevida', 'cross-client-0001'), 'Criação cruzou cliente não consentido.');
        $created = $createTools->campaignCreate(10, 100, 'Campanha nova', 'campaign-create-0001');
        $check($created['status'] === 'draft' && $created['campaign_id'] > 400, 'Campanha não foi criada como rascunho.');
        $readTools = new McpReadTools(new McpTokenContext(1, $oldGrant, $repo, [McpScopes::READ_CAMPAIGNS]));
        $settings = $readTools->campaignSettings(10, $created['campaign_id']);
        $check($settings['campaign_id'] === $created['campaign_id'] && isset($settings['welcome']), 'Configurações de campanha não foram lidas.');
        $numbers = $readTools->campaignNumbers(10, $created['campaign_id']);
        $check(count($numbers['items']) === 1 && $numbers['items'][0]['whatsapp_account_id'] === 100, 'Números da campanha não foram lidos.');
        $denied(fn () => $readTools->campaignSettings(20, 400), 'Leitura de configurações cruzou cliente não consentido.');
        $again = $createTools->campaignCreate(10, 100, 'Campanha nova', 'campaign-create-0001');
        $check($again === $created, 'Repetição não retornou o mesmo resultado.');
        $check((int) $pdo->query("SELECT COUNT(*) FROM campaigns WHERE name = 'Campanha nova'")->fetchColumn() === 1, 'Repetição duplicou campanha.');
        $denied(fn () => $createTools->campaignCreate(10, 100, 'Outra campanha', 'campaign-create-0001'), 'Chave reutilizada com parâmetros diferentes foi aceita.');
        $check((int) $pdo->query('SELECT COUNT(*) FROM campaign_broadcasts')->fetchColumn() === 0, 'Criar campanha iniciou disparo.');
        $check((int) $pdo->query("SELECT COUNT(*) FROM security_audit_log WHERE event_name = 'mcp_campaign_created'")->fetchColumn() === 1, 'Criação não foi auditada uma vez.');
        $draftGrant = $repo->create(1, 'https://test.example/metadata', 'Rascunhos', [10], [McpScopes::EDIT_DRAFTS]);
        $draftTools = new McpWriteTools(new McpTokenContext(1, $draftGrant, $repo, [McpScopes::EDIT_DRAFTS]));
        $draftReadTools = new McpReadTools(new McpTokenContext(1, $oldGrant, $repo, [McpScopes::READ_CAMPAIGNS]));
        $draftTargets = $draftReadTools->campaignCommunities(10, 300);
        $check(
            count($draftTargets['items']) === 1
            && $draftTargets['items'][0]['community_instance_id'] === 301
            && $draftTargets['items'][0]['eligible_for_message_draft'] === true,
            'Leitura de comunidades não entregou o ID de instância necessário ao rascunho.'
        );
        try {
            $draftTools->draftCreateForMcp(10, 300, 'Sem destino', [], 'draft-empty-target-0001');
            throw new RuntimeException('Rascunho MCP sem comunidade foi aceito.');
        } catch (\Mcp\Exception\ToolCallException $exception) {
            $check(str_contains($exception->getMessage(), '1 e 100 comunidades'), 'Erro MCP do rascunho não orienta o agente.');
        }
        $draftServer = \Mcp\Server::builder()->setServerInfo('Draft Test', '0.1.0')
            ->addTool([$draftTools, 'draftCreate'], name: 'grupizo_campaign_draft_create')
            ->addTool([$draftTools, 'draftUpdate'], name: 'grupizo_campaign_draft_update')->build();
        $check($draftServer instanceof \Mcp\Server, 'SDK rejeitou esquemas dos rascunhos.');
        $denied(fn () => $draftTools->draftCreate(20, 400, 'Invasão', [401], 'draft-cross-0001'), 'Rascunho cruzou cliente não consentido.');
        $denied(fn () => $draftTools->draftCreate(10, 300, 'Invasão', [401], 'draft-target-0001'), 'Destino não autorizado foi aceito.');
        $draft = $draftTools->draftCreate(10, 300, 'Mensagem segura', [301], 'draft-create-0001');
        $check($draft['status'] === 'draft' && $draft['target_count'] === 1, 'Rascunho não foi criado.');
        $check($draftTools->draftCreate(10, 300, 'Mensagem segura', [301], 'draft-create-0001') === $draft, 'Repetição duplicou rascunho.');
        $check((int) $pdo->query('SELECT COUNT(*) FROM campaign_broadcasts')->fetchColumn() === 1, 'Criação duplicou rascunho.');
        $denied(fn () => $draftTools->draftUpdate(10, 300, $draft['draft_id'], 'Texto antigo', 'Novo texto'), 'Conflito de rascunho foi ignorado.');
        $draftEdit = $draftTools->draftUpdate(10, 300, $draft['draft_id'], 'Mensagem segura', 'Novo texto');
        $check($draftEdit['changed'] && $pdo->query('SELECT message_text FROM campaign_broadcasts')->fetchColumn() === 'Novo texto', 'Edição criou outro registro ou não atualizou.');
        $check($pdo->query('SELECT status FROM campaign_broadcasts')->fetchColumn() === 'draft', 'Edição agendou ou enviou rascunho.');
        $denied(fn () => $draftTools->draftUpdate(10, 300, $draft['draft_id'], 'Mensagem segura', 'Sobrescrita'), 'Edição concorrente sobrescreveu rascunho.');
        $check((int) $pdo->query("SELECT COUNT(*) FROM security_audit_log WHERE event_name IN ('mcp_campaign_draft_created','mcp_campaign_draft_updated')")->fetchColumn() === 2, 'Rascunho não foi auditado exatamente duas vezes.');
        $pdo->exec("UPDATE campaign_broadcasts SET status = 'scheduled' WHERE id = " . $draft['draft_id']);
        $denied(fn () => $draftTools->draftUpdate(10, 300, $draft['draft_id'], 'Novo texto', 'Tarde demais'), 'Rascunho agendado foi alterado.');
        $deleteGrant = $repo->create(1, 'https://test.example/metadata', 'Excluir rascunho', [10], [McpScopes::DELETE_DRAFTS]);
        $deleteTools = new McpWriteTools(new McpTokenContext(1, $deleteGrant, $repo, [McpScopes::DELETE_DRAFTS]));
        $denied(fn () => $deleteTools->draftDelete(10, 300, $draft['draft_id'], 'Novo texto'), 'Agendamento foi excluído como rascunho.');
        $deletable = $draftTools->draftCreate(10, 300, 'Descartável', [301], 'draft-delete-0001');
        $denied(fn () => $deleteTools->draftDelete(20, 400, $deletable['draft_id'], 'Descartável'), 'Exclusão cruzou cliente não consentido.');
        $denied(fn () => $deleteTools->draftDelete(10, 300, $deletable['draft_id'], 'Texto antigo'), 'Exclusão ignorou concorrência.');
        $check($deleteTools->draftDelete(10, 300, $deletable['draft_id'], 'Descartável')['deleted'], 'Rascunho não foi excluído.');
        $check((int) $pdo->query('SELECT COUNT(*) FROM campaign_broadcasts WHERE id = ' . $deletable['draft_id'])->fetchColumn() === 0, 'Exclusão não removeu registro.');
        $check((int) $pdo->query("SELECT COUNT(*) FROM security_audit_log WHERE event_name = 'mcp_campaign_draft_deleted'")->fetchColumn() === 1, 'Exclusão não foi auditada.');
        $advancedDraftTools = new McpAdvancedDraftTools(new McpTokenContext(1, $draftGrant, $repo, [McpScopes::EDIT_DRAFTS]));
        $draftContext = new McpTokenContext(1, $draftGrant, $repo, [McpScopes::EDIT_DRAFTS]);
        $imageBytes = base64_decode($png, true);
        $check(is_string($imageBytes), 'Imagem de teste inválida.');
        $draftImage = app(McpContentAssets::class)->stageImage($draftContext, 10, McpScopes::EDIT_DRAFTS, 'message', $imageBytes, 'draft.png');
        $this->beforeApplicationDestroyed(fn () => app(McpContentAssets::class)->removePath($draftImage['path']));
        $advancedDraftServer = \Mcp\Server::builder()->setServerInfo('Advanced Draft Test', '0.1.0')
            ->addTool([$advancedDraftTools, 'create'], name: 'grupizo_campaign_draft_content_create')->build();
        $check($advancedDraftServer instanceof \Mcp\Server, 'SDK rejeitou esquema canônico dos rascunhos.');
        $imageContent = ['type' => 'image','text' => 'Legenda','asset_id' => $draftImage['id'],'asset_sha256' => $draftImage['sha256']];
        $imageDraft = $advancedDraftTools->create(10, 300, $imageContent, [301], 'advanced-image-0001');
        $check(realpath((string)$pdo->query('SELECT image_path FROM campaign_broadcasts WHERE id=' . $imageDraft['draft_id'])->fetchColumn()) === realpath($draftImage['path']), 'Imagem privada não foi preservada no rascunho.');
        $imageRevision = $advancedDraftTools->get(10, 300, $imageDraft['draft_id'], 'broadcast')['revision'];
        $replacementImage = app(McpContentAssets::class)->stageImage($draftContext, 10, McpScopes::EDIT_DRAFTS, 'message', $imageBytes, 'replace.png');
        $this->beforeApplicationDestroyed(fn () => app(McpContentAssets::class)->removePath($replacementImage['path']));
        $replaced = $advancedDraftTools->update(
            10,
            300,
            $imageDraft['draft_id'],
            'broadcast',
            $imageRevision,
            ['type' => 'image','text' => 'Outra legenda','asset_id' => $replacementImage['id'],
                'asset_sha256' => $replacementImage['sha256']],
            'advanced-image-replace-0001'
        );
        $check(realpath((string)$pdo->query('SELECT image_path FROM campaign_broadcasts WHERE id=' . $imageDraft['draft_id'])->fetchColumn()) === realpath($replacementImage['path']), 'Edição não substituiu imagem.');
        $advancedDraftTools->update(
            10,
            300,
            $imageDraft['draft_id'],
            'broadcast',
            $replaced['revision'],
            ['type' => 'text','text' => 'Sem imagem'],
            'advanced-image-remove-0001'
        );
        $check($pdo->query('SELECT image_path FROM campaign_broadcasts WHERE id=' . $imageDraft['draft_id'])->fetchColumn() === null, 'Edição não removeu imagem.');
        $samples = str_repeat("\0\0", 800);
        $wav = 'RIFF' . pack('V', 36 + strlen($samples)) . 'WAVEfmt ' . pack('VvvVVvv', 16, 1, 1, 8000, 16000, 2, 16)
            . 'data' . pack('V', strlen($samples)) . $samples;
        $draftAudio = app(McpContentAssets::class)->stageAudio($draftContext, 10, McpScopes::EDIT_DRAFTS, $wav, 'draft.wav');
        $this->beforeApplicationDestroyed(fn () => app(McpContentAssets::class)->removePath($draftAudio['path'], 'audio'));
        $audioContent = ['type' => 'audio','asset_id' => $draftAudio['id'],'asset_sha256' => $draftAudio['sha256']];
        $audioDraft = $advancedDraftTools->create(10, 300, $audioContent, [301], 'advanced-audio-0001');
        $check(realpath((string)$pdo->query('SELECT audio_path FROM campaign_broadcasts WHERE id=' . $audioDraft['draft_id'])->fetchColumn()) === realpath($draftAudio['path']), 'Mensagem de voz privada não foi salva no rascunho.');
        $pollContent = ['type' => 'poll','question' => 'Teste?','options' => ['Sim','Não'],'selectable_count' => 1];
        $advancedPoll = $advancedDraftTools->create(10, 300, $pollContent, [301], 'advanced-poll-0001');
        $check($advancedPoll['status'] === 'draft' && $advancedPoll['content_type'] === 'poll', 'Enquete não foi salva como rascunho.');
        $check($advancedDraftTools->create(10, 300, $pollContent, [301], 'advanced-poll-0001') === $advancedPoll, 'Repetição duplicou enquete.');
        $check($pdo->query('SELECT status FROM campaign_broadcasts WHERE id=' . $advancedPoll['draft_id'])->fetchColumn() === 'draft', 'Salvar enquete iniciou envio.');
        $pollRevision = $advancedDraftTools->get(10, 300, $advancedPoll['draft_id'], 'broadcast')['revision'];
        $pollUpdated = $advancedDraftTools->update(
            10,
            300,
            $advancedPoll['draft_id'],
            'broadcast',
            $pollRevision,
            ['type' => 'text','text' => 'Agora texto'],
            'advanced-poll-edit-0001'
        );
        $check($pollUpdated['content_type'] === 'text' && $pdo->query('SELECT message_text FROM campaign_broadcasts WHERE id=' . $advancedPoll['draft_id'])->fetchColumn() === 'Agora texto', 'Edição avançada criou outro rascunho.');
        $denied(fn () => $advancedDraftTools->update(
            10,
            300,
            $advancedPoll['draft_id'],
            'broadcast',
            $pollRevision,
            ['type' => 'text','text' => 'Sobrescrito'],
            'advanced-poll-edit-0002'
        ), 'Revisão antiga sobrescreveu rascunho.');
        $modelImage = app(McpContentAssets::class)->stageImage($draftContext, 10, McpScopes::EDIT_DRAFTS, 'model', $imageBytes, 'model.png');
        $this->beforeApplicationDestroyed(fn () => app(McpContentAssets::class)->removePath($modelImage['path'], 'image', 'model'));
        $modelContent = ['type' => 'model','name' => 'Modelo Seguro','description' => 'Descrição','general_chat_enabled' => false,
            'asset_id' => $modelImage['id'],'asset_sha256' => $modelImage['sha256']];
        $advancedModel = $advancedDraftTools->create(10, 300, $modelContent, [301], 'advanced-model-0001');
        $check($advancedModel['content_type'] === 'model' && $pdo->query('SELECT status FROM campaign_community_model_updates WHERE id=' . $advancedModel['draft_id'])->fetchColumn() === 'draft', 'Modelo não permaneceu rascunho.');
        $check(realpath((string)$pdo->query('SELECT model_image_path FROM campaign_community_model_updates WHERE id=' . $advancedModel['draft_id'])->fetchColumn()) === realpath($modelImage['path']), 'Foto do modelo não foi salva em storage do conector.');
        $modelRevision = $advancedDraftTools->get(10, 300, $advancedModel['draft_id'], 'model')['revision'];
        $modelUpdated = $advancedDraftTools->update(
            10,
            300,
            $advancedModel['draft_id'],
            'model',
            $modelRevision,
            ['type' => 'model','name' => 'Modelo Atualizado','description' => 'Descrição','general_chat_enabled' => true],
            'advanced-model-edit-0001'
        );
        $check($modelUpdated['content_type'] === 'model' && $pdo->query('SELECT model_name FROM campaign_community_model_updates WHERE id=' . $advancedModel['draft_id'])->fetchColumn() === 'Modelo Atualizado', 'Modelo não foi editado no lugar.');
        $denied(fn () => $deleteTools->draftDelete(10, 300, $advancedModel['draft_id'], '', 'model'), 'Modelo excluído sem revisão.');
        $denied(fn () => $deleteTools->draftDelete(10, 300, $advancedModel['draft_id'], '', 'model', $modelRevision), 'Modelo excluído com revisão antiga.');
        $denied(fn () => $deleteTools->draftDelete(20, 400, $advancedModel['draft_id'], '', 'model', $modelUpdated['revision']), 'Exclusão de modelo cruzou cliente.');
        $denied(fn () => $draftTools->draftDelete(10, 300, $advancedModel['draft_id'], '', 'model', $modelUpdated['revision']), 'Escopo de edição excluiu modelo.');
        config(['grupizo.legacy_env.MCP_WRITE_DRAFT_DELETE_ENABLED' => '0']);
        $denied(fn () => $deleteTools->draftDelete(10, 300, $advancedModel['draft_id'], '', 'model', $modelUpdated['revision']), 'Flag desligada excluiu modelo.');
        config(['grupizo.legacy_env.MCP_WRITE_DRAFT_DELETE_ENABLED' => '1']);
        $pdo->exec("UPDATE campaign_community_model_updates SET status='scheduled' WHERE id=".$advancedModel['draft_id']);
        $denied(fn () => $deleteTools->draftDelete(10, 300, $advancedModel['draft_id'], '', 'model', $modelUpdated['revision']), 'Agendamento de modelo excluído como rascunho.');
        $pdo->exec("UPDATE campaign_community_model_updates SET status='draft' WHERE id=".$advancedModel['draft_id']);
        $check($deleteTools->draftDelete(10, 300, $advancedModel['draft_id'], '', 'model', $modelUpdated['revision'])['deleted'], 'Modelo não foi excluído pelo serviço do painel.');
        $check((int)$pdo->query('SELECT COUNT(*) FROM campaign_community_model_updates WHERE id='.$advancedModel['draft_id'])->fetchColumn() === 0, 'Modelo permaneceu após exclusão.');
        $pdo->exec("INSERT INTO contacts (id,client_id,name,phone,phone_normalized) VALUES (701,10,'Leitura tags','5511999999701','5511999999701'),(702,20,'Outro cliente','5511999999702','5511999999702')");
        $pdo->exec("INSERT INTO contact_tags (id,client_id,name) VALUES (901,10,'Tag autorizada'),(902,20,'Tag restrita')");
        $pdo->exec('INSERT INTO contact_tag_assignments (contact_id,tag_id) VALUES (701,901),(701,902),(702,902)');
        $readTagGrant = $repo->create(1, 'https://test.example/metadata', 'Leitura tags', [10], [McpScopes::READ_CONTACTS]);
        $readTagTools = new McpReadTools(new McpTokenContext(1, $readTagGrant, $repo, [McpScopes::READ_CONTACTS]));
        $tagRead = $readTagTools->contacts(10);
        $tagContact = array_values(array_filter($tagRead['items'], static fn (array $r): bool => $r['id'] === 701))[0];
        $check($tagContact['tags'] === [['id' => 901,'name' => 'Tag autorizada']], 'Leitura perdeu tag ou expôs tag de outro cliente.');
        $denied(fn () => $readTagTools->contacts(20), 'Leitura de tags cruzou cliente não consentido.');
        $pdo->exec('DELETE FROM contact_tag_assignments WHERE contact_id=701 AND tag_id=901');
        $tagRead = $readTagTools->contacts(10);
        $tagContact = array_values(array_filter($tagRead['items'], static fn (array $r): bool => $r['id'] === 701))[0];
        $check($tagContact['tags'] === [], 'Consulta manteve atribuição removida ou mostrou tag restrita.');
        $check($repo->revoke($readTagGrant, 1), 'Revogação da leitura de tags falhou.');
        $denied(fn () => $readTagTools->contacts(10), 'Grant revogado leu tags.');
        $denied(fn () => $advancedDraftTools->create(20, 400, $pollContent, [401], 'advanced-cross-0001'), 'Rascunho avançado cruzou cliente.');
        $denied(fn () => $advancedDraftTools->create(10, 300, $pollContent, [401], 'advanced-target-0001'), 'Rascunho avançado cruzou destino.');
        $reportGrant = $repo->create(1, 'https://test.example/metadata', 'Relatórios', [10], [McpScopes::GENERATE_REPORTS]);
        $reportTools = new McpWriteTools(new McpTokenContext(1, $reportGrant, $repo, [McpScopes::GENERATE_REPORTS]));
        $denied(fn () => $reportTools->reportGenerate(20, 400, 'Invasão', 'last_7_days', null, null, ['summary'], 'report-cross-0001'), 'Relatório cruzou cliente não consentido.');
        $report = $reportTools->reportGenerate(10, 300, 'Relatório seguro', 'last_7_days', null, null, ['summary'], 'report-create-0001');
        $check($report['status'] === 'completed' && !$report['requires_user_login'] && $report['requires_report_read_scope'], 'Relatório não foi gerado com download MCP autenticado.');
        $check($reportTools->reportGenerate(10, 300, 'Relatório seguro', 'last_7_days', null, null, ['summary'], 'report-create-0001') === $report, 'Repetição criou outro relatório.');
        $check((int) $pdo->query('SELECT COUNT(*) FROM performance_reports')->fetchColumn() === 1, 'Relatório duplicado.');
        $check((int) $pdo->query("SELECT COUNT(*) FROM security_audit_log WHERE event_name = 'mcp_report_generated'")->fetchColumn() === 1, 'Relatório não foi auditado.');
        $rollbackDraft = $draftTools->draftCreate(10, 300, 'Preservar sem auditoria', [301], 'draft-rollback-0001');
        $denied(fn () => $oldTools->draftDelete(10, 300, $rollbackDraft['draft_id'], 'Preservar sem auditoria'), 'Concessão antiga excluiu rascunho.');
        $pdo->exec("UPDATE users SET plan_code = 'free' WHERE id = 1");
        $selfHostedCampaign = $createTools->campaignCreate(10, 100, 'Independent installation', 'free-plan-create-1');
        $check(!empty($selfHostedCampaign), 'Historical Free does not deny installation capability.');
        $pdo->exec("UPDATE users SET plan_code = 'plus' WHERE id = 1");
        $this->failingTrigger('audit_unavailable', 'INSERT', 'security_audit_log', null, 'auditoria indisponível');
        try {
            $coverTools->update(10, 300, $oldCoverRevision, $png, false, 'cover-audit-rollback-01');
            throw new RuntimeException('Capa sem auditoria foi aceita.');
        } catch (PDOException) {
            $check(
                $pdo->query('SELECT campaign_image_path FROM campaigns WHERE id=300')->fetchColumn() === null,
                'Falha de auditoria não reverteu a capa.'
            );
        }
        try {
            $deleteTools->draftDelete(10, 300, $rollbackDraft['draft_id'], 'Preservar sem auditoria');
            throw new RuntimeException('Exclusão sem auditoria foi aceita.');
        } catch (PDOException) {
            $check((int) $pdo->query('SELECT COUNT(*) FROM campaign_broadcasts WHERE id = ' . $rollbackDraft['draft_id'])->fetchColumn() === 1, 'Falha de auditoria não reverteu exclusão.');
        }
        try {
            $tools->campaignUpdate(10, 300, 'Novo', 'Sem auditoria');
            throw new RuntimeException('Edição sem auditoria foi aceita.');
        } catch (PDOException) {
            $check($pdo->query('SELECT name FROM campaigns WHERE id = 300')->fetchColumn() === 'Novo', 'Falha de auditoria não reverteu edição.');
        }
        try {
            $createTools->campaignCreate(10, 100, 'Sem auditoria', 'campaign-create-0002');
            throw new RuntimeException('Criação sem auditoria foi aceita.');
        } catch (PDOException) {
            $check((int) $pdo->query("SELECT COUNT(*) FROM campaigns WHERE name = 'Sem auditoria'")->fetchColumn() === 0, 'Falha de auditoria não reverteu criação.');
        }
        config(['grupizo.legacy_env.MCP_WRITE_CAMPAIGNS_ENABLED' => '0']);
        $denied(fn () => $tools->campaignUpdate(10, 300, 'Novo', 'Desligada'), 'Chave de desativação não bloqueou edição.');
        config(['grupizo.legacy_env.MCP_WRITE_CAMPAIGNS_ENABLED' => '1']);
        $check($repo->revoke($coverGrant, 1), 'Revogação de capa falhou.');
        $denied(fn () => $coverTools->update(10, 300, $oldCoverRevision, $png, false, 'cover-revoked-0001'), 'Credencial revogada ainda alterou capa.');
        $check($repo->revoke($grant, 1), 'Revogação falhou.');
        $denied(fn () => $tools->campaignUpdate(10, 300, 'Novo', 'Revogada'), 'Credencial revogada ainda editou campanha.');
        // Original: MCP: campanha e link, criação idempotente, escopo, isolamento, concorrência, auditoria e revogação OK

        $check(is_array(app(CampaignRepository::class)->forUser(300, 1)), 'Active campaign disappeared');
        $pdo->exec('UPDATE campaigns SET deleted_at=CURRENT_TIMESTAMP,deleted_by=1 WHERE id=300');
        $check(app(CampaignRepository::class)->forUser(300, 1) === false, 'Deleted campaign authorized an operational lookup');
        $check(is_array(app(CampaignRepository::class)->historicalForUser(300, 1)), 'Historical campaign disappeared');
        $check(!in_array(300, array_column(app(CampaignRepository::class)->allForUser(1), 'id'), true), 'Deleted campaign remained in operational list');
        $check(app(CampaignRepository::class)->historicalForUser(300, 2) === false, 'Historical lookup lost ownership isolation');
        $denied(fn () => app(CampaignRepository::class)->updateCommunityTemplate(300, 1, 'Changed', '', null), 'Shared mutation ignored tombstone');
        $check((int)$pdo->query('SELECT COUNT(*) FROM campaigns WHERE id=300')->fetchColumn() === 1, 'Campaign physically deleted');
        // Original: Campaign repository: operational tombstone, isolated historical access and shared mutation fence OK

        // As conferências acima lançam exceção se o comportamento do original não se mantiver.
        $this->addToAssertionCount(1);
    }
}
