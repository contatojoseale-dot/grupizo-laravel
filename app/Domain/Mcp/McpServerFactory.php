<?php

declare(strict_types=1);

namespace App\Domain\Mcp;

use App\Support\LegacyConfig;
use App\Support\LegacyDb;
use Illuminate\Support\Facades\Redis;
use Mcp\Server;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Throwable;

/**
 * Servidor MCP da Grupizo (antes o corpo de public/mcp.php): valida o token OAuth, registra só as ferramentas dos
 * escopos que a pessoa autorizou e responde pelo transporte HTTP do SDK. O registro das ferramentas foi copiado do
 * original; mudanças nele devem acompanhar o original.
 */
final class McpServerFactory
{
    /**
     * @throws \League\OAuth2\Server\Exception\OAuthServerException quando o token é inválido
     */
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $pdo = LegacyDb::connection();
        $context = McpTokenContext::fromRequest($request, new McpOAuthServerFactory($pdo), $pdo);
        $tools = new McpReadTools($context);
        $writeTools = new McpWriteTools($context);
        $campaignCoverTools = new McpCampaignCoverTools($context);
        $campaignModelTools = new McpCampaignModelTools($context);
        $campaignDeletionTools = new McpCampaignDeletionTools($context);
        $contentAssetTools = new McpContentAssetTools($context);
        $advancedDraftTools = new McpAdvancedDraftTools($context);
        $contactImportTools = new McpContactImportTools($context);
        $groupTools = new McpGroupTools($context);
        $groupMetadataTools = new McpGroupMetadataTools($context);
        $groupPhotoTools = new McpGroupPhotoTools($context);
        $communityPermissionTools = new McpCommunityPermissionTools($context);
        $communityConfigurationTools = new McpCommunityConfigurationTools($context);
        $contactTagTools = new McpContactTagTools($context);
        $contactSyncTools = new McpContactSyncTools($context);
        $campaignNumberRemovalTools = new McpCampaignNumberRemovalTools($context);
        $campaignNumberAdditionTools = new McpCampaignNumberAdditionTools($context);
        $welcomeTools = new McpWelcomeTools($context);
        $scheduleTools = new McpScheduleTools($context);
        $scheduleCreation = new McpScheduleCreation($context);
        $scheduleEditTools = new McpScheduleEditTools($context);
        $scheduleRouteTools = new McpScheduleRouteTools($context);
        $communityTools = new McpCommunityTools($context);
        $blacklistTools = new McpBlacklistTools($context);
        $pollTools = new McpPollTools($context);
        $pollSendTools = new McpPollSendTools($context);
        $broadcastActionTools = new McpBroadcastActionTools($context);
        $communityTextTools = new McpCommunityTextSendTools($context);
        $directMessageTools = new McpDirectMessageTools($context);
        $broadcastTools = new McpCampaignBroadcastTools($context);
        $communityProvisionTools = new McpCommunityProvisionTools($context);
        $groupProvisionTools = new McpGroupProvisionTools($context);
        $readOnly = new \Mcp\Schema\ToolAnnotations(readOnlyHint: true, destructiveHint: false, openWorldHint: false);
        $writeSafe = new \Mcp\Schema\ToolAnnotations(readOnlyHint: false, destructiveHint: true, idempotentHint: true, openWorldHint: false);
        $builder = Server::builder()->setServerInfo('Grupizo', '0.1.0', 'Consultas autorizadas da Grupizo');
        $builder->setSchemaGenerator(new McpSchemaGenerator());
        $builder->setReferenceHandler(new McpToolErrorHandler()); // tool messages reach the AI client
        // PHP processes do not share the SDK's default in-memory legacy sessions.
        // Stateless requests remain stateless; only legacy handshake metadata uses Redis.
        if ($this->redisAvailable()) {
            $builder->setSession(sessionStore: McpProtocolSessionStore::forContext($context));
        }
        if ($context->hasScope(McpScopes::CONFIGURE_COMMUNITIES)) {
            $builder->addTool([$communityConfigurationTools,'recoveryPrepare'], name: 'grupizo_campaign_community_configuration_recovery_prepare', description: 'Prepara encerramento conservador de uma configuração incerta: exige recibo terminal, estado remoto original observado e nenhuma etapa local aplicada. Solicita aprovação; não altera WhatsApp nem libera reserva.', annotations: $writeSafe);
            $builder->addTool([$communityConfigurationTools,'recover'], name: 'grupizo_campaign_community_configuration_recover', description: 'Após aprovação autenticada, revalida o snapshot observado e encerra apenas a intenção antiga, preservando o recibo incerto. Não reaplica permissões, capacidade ou boas-vindas. Outras operações já aprovadas poderão prosseguir após liberar a reserva.', annotations: $writeSafe, inputSchema: [
                'type' => 'object','additionalProperties' => false,'properties' => [
                    'clientId' => ['type' => 'integer','minimum' => 1], 'campaignId' => ['type' => 'integer','minimum' => 1],
                    'recovery' => ['type' => 'object','description' => 'Snapshot exato retornado pela preparação; não modifique.'],
                    'approvalId' => ['type' => 'string','pattern' => '^[a-f0-9]{48}$'],
                ],'required' => ['clientId','campaignId','recovery','approvalId'],
            ]);
            $builder->addTool([$communityConfigurationTools,'prepare'], name: 'grupizo_campaign_community_configuration_prepare', description: 'Revisa capacidade, configuração atual e todas as comunidades afetadas para aprovação. Primeiro consulte grupizo_campaign_settings_get e copie community_settings como objeto settings; não aplica alterações.', annotations: $writeSafe, inputSchema: [
                'type' => 'object','additionalProperties' => false,'properties' => [
                    'clientId' => ['type' => 'integer','minimum' => 1], 'campaignId' => ['type' => 'integer','minimum' => 1],
                    'capacity' => ['type' => 'integer','description' => 'Capacidade solicitada; limites do produto são validados pelo servidor.'],
                    'settings' => ['type' => 'object','description' => 'Objeto community_settings retornado por grupizo_campaign_settings_get.'],
                    'idempotencyKey' => ['type' => 'string','minLength' => 8,'maxLength' => 128],
                ],'required' => ['clientId','campaignId','capacity','settings','idempotencyKey'],
            ]);
            $builder->addTool([$communityConfigurationTools,'update'], name: 'grupizo_campaign_community_configuration_update', description: 'Registra somente a intenção aprovada de configuração global; o worker aplica e reconcilia cada comunidade.', annotations: $writeSafe);
            $builder->addTool([$communityConfigurationTools,'status'], name: 'grupizo_campaign_community_configuration_status', description: 'Consulta o estado persistente e os resultados por comunidade, sem transporte externo.', annotations: $readOnly);
        }
        if ($context->hasScope(McpScopes::READ_ACCOUNT)) {
            $builder->addTool([$tools, 'account'], name: 'account', description: 'Lista os clientes autorizados para esta integração.', annotations: $readOnly);
        }
        if ($context->hasScope(McpScopes::READ_CAMPAIGNS)) {
            $builder->addTool([$tools, 'campaigns'], name: 'campaigns', description: 'Lista campanhas do cliente autorizado.', annotations: $readOnly);
            $builder->addTool([$tools, 'campaignIndicators'], name: 'campaign_indicators', description: 'Indicadores da campanha autorizada.', annotations: $readOnly);
            $builder->addTool([$tools, 'campaignSettings'], name: 'grupizo_campaign_settings_get', description: 'Consulta capacidade, regras de comunidade e configuração de boas-vindas da campanha autorizada; não altera nenhum estado.', annotations: $readOnly);
            $builder->addTool([$tools, 'campaignCommunities'], name: 'campaign_communities_list', description: 'Lista as comunidades vinculadas à campanha e retorna community_instance_id. Para criar rascunhos, agendamentos ou disparos, use somente IDs com eligible_for_message_draft=true; não use o ID do catálogo de grupos.', annotations: $readOnly);
            $builder->addTool([$tools, 'campaignNumbers'], name: 'grupizo_campaign_numbers_list', description: 'Lista números associados à campanha, connection_id textual, whatsapp_account_id numérico, estados e pesos. Para ferramentas que exigem connectionId, copie connection_id; não use whatsapp_account_id.', annotations: $readOnly);
            $builder->addTool([$tools, 'campaignLink'], name: 'campaign_link_get', description: 'Consulta o link público efetivamente salvo para uma campanha autorizada.', annotations: $readOnly);
            $builder->addTool([$tools, 'campaignLinks'], name: 'campaign_links_list', description: 'Lista campanhas e seus links públicos salvos, com paginação.', annotations: $readOnly);
            $builder->addTool([$tools, 'drafts'], name: 'drafts_list', description: 'Lista rascunhos de campanhas, disparos e modelos de comunidade.', annotations: $readOnly);
            $builder->addTool([$tools, 'draft'], name: 'draft_get', description: 'Consulta um rascunho autorizado sem alterá-lo.', annotations: $readOnly);
            $builder->addTool([$broadcastActionTools, 'list'], name: 'grupizo_campaign_broadcasts_list', description: 'Histórico de tudo que a campanha já enviou: disparos (texto, imagem, áudio) e enquetes, 10 por página, com entregues, falhas, sem confirmação e apagados por comunidade, e se ainda podem ser apagados para todos (can_revoke) ou reenviados às comunidades com falha (can_retry); inclui também os textos avulsos enviados a uma única comunidade (community_texts, com status sent ou uncertain). Use esta ferramenta para responder o que foi enviado e se chegou; use broadcast_id nas ferramentas de apagar e reenviar. Agendamentos futuros ficam em schedules_list e votos em poll_results.', annotations: $readOnly);
            $builder->addTool([$tools, 'polls'], name: 'polls_list', description: 'Lista só as enquetes de uma campanha autorizada. Para o histórico completo de envios (disparos, enquetes e textos avulsos) com entrega por comunidade, use grupizo_campaign_broadcasts_list.', annotations: $readOnly);
            $builder->addTool([$tools, 'pollResults'], name: 'poll_results', description: 'Consulta alternativas, participantes e votos reais de uma enquete.', annotations: $readOnly);
            $builder->addTool([$tools, 'campaignEngagement'], name: 'campaign_engagement', description: 'Consulta indicadores de engajamento acumulados de campanha ou comunidade; não há série histórica.', annotations: $readOnly);
        }
        if ($context->hasScope(McpScopes::EDIT_CAMPAIGN_MODEL)) {
            $builder->addTool([$campaignModelTools,'prepare'], name:'grupizo_campaign_model_prepare', description:'Prepara o modelo completo, destinos e configurações para aprovação; não altera o WhatsApp.', annotations:new \Mcp\Schema\ToolAnnotations(readOnlyHint:false, destructiveHint:false, idempotentHint:true, openWorldHint:false));
            $builder->addTool([$campaignModelTools,'update'], name:'grupizo_campaign_model_update', description:'Registra a transição aprovada no mesmo serviço do painel. O worker cancela jobs anteriores, reconcilia e registra o novo job sem repetição incerta.', annotations:new \Mcp\Schema\ToolAnnotations(readOnlyHint:false, destructiveHint:true, idempotentHint:true, openWorldHint:false));
            $builder->addTool([$campaignModelTools,'status'], name:'grupizo_campaign_model_status', description:'Consulta local do estágio e recibo. Não cancela, cria ou executa jobs.', annotations:$readOnly);
        }
        if ($context->hasScope(McpScopes::PREPARE_POLLS)) {
            $builder->addTool([$pollTools, 'prepare'], name: 'grupizo_poll_prepare', description: 'Valida pergunta, alternativas e comunidades reais de uma enquete e retorna prévia. Não salva, agenda nem envia; os destinos devem ser revalidados antes de um futuro envio autorizado. Os destinos são comunidades da campanha: obtenha communityInstanceIds em campaign_communities_list (não na lista de grupos).', annotations: $readOnly);
        }
        if ($context->hasScope(McpScopes::SEND_POLLS)) {
            $builder->addTool([$pollSendTools, 'sendPrepare'], name: 'grupizo_poll_send_prepare', description: 'Prepara enquete e aprovação autenticada. Não cria job nem envia. Os destinos são comunidades da campanha: obtenha communityInstanceIds em campaign_communities_list (não na lista de grupos).', annotations: new \Mcp\Schema\ToolAnnotations(readOnlyHint: false, destructiveHint: false, idempotentHint: true, openWorldHint: false));
            $builder->addTool([$pollSendTools, 'send'], name: 'grupizo_poll_send', description: 'Após aprovação no painel, enfileira uma única vez a enquete usando operação persistente. Resultado incerto exige consulta e nunca é reenviado automaticamente.', annotations: new \Mcp\Schema\ToolAnnotations(readOnlyHint: false, destructiveHint: true, idempotentHint: true, openWorldHint: false));
            $builder->addTool([$pollSendTools, 'sendStatus'], name: 'grupizo_poll_send_status', description: 'Consulta o estado da operação e reconcilia somente por GET, sem rotear nem enviar novamente.', annotations: new \Mcp\Schema\ToolAnnotations(readOnlyHint: false, destructiveHint: false, idempotentHint: true, openWorldHint: false));
        }
        if ($context->hasScope(McpScopes::SEND_COMMUNITY_TEXT)) {
            $builder->addTool([$communityTextTools, 'prepare'], name: 'grupizo_community_text_send_prepare', description: 'Prepara uma única mensagem de texto para comunidade vinculada à campanha, número emissor e conexão exatos. Retorna aprovação autenticada; não envia.', annotations: new \Mcp\Schema\ToolAnnotations(readOnlyHint: false, destructiveHint: false, idempotentHint: true, openWorldHint: false));
            $builder->addTool([$communityTextTools, 'send'], name: 'grupizo_community_text_send', description: 'Após aprovação na Grupizo, registra uma única mensagem de texto para o worker enviar à comunidade autorizada. Retornar queued não significa entregue; resultado incerto nunca é reenviado automaticamente.', annotations: new \Mcp\Schema\ToolAnnotations(readOnlyHint: false, destructiveHint: true, idempotentHint: true, openWorldHint: false));
            $builder->addTool([$communityTextTools, 'sendStatus'], name: 'grupizo_community_text_send_status', description: 'Consulta e reconcilia o ledger do conector somente por GET; não inicia nem repete mensagem.', annotations: new \Mcp\Schema\ToolAnnotations(readOnlyHint: false, destructiveHint: false, idempotentHint: true, openWorldHint: false));
        }
        if ($context->hasScope(McpScopes::SEND_GROUP_MESSAGE)) {
            $builder->addTool([$directMessageTools,'groupPrepare'], name:'grupizo_group_message_send_prepare', description:'Prepara uma mensagem de texto para um grupo comum e emissor exatos; solicita aprovação sem enviar.', annotations:$writeSafe);
            $builder->addTool([$directMessageTools,'groupSend'], name:'grupizo_group_message_send', description:'Registra a intenção aprovada; somente o worker envia pelo ledger persistente.', annotations:$writeSafe);
            $builder->addTool([$directMessageTools,'status'], name:'grupizo_group_message_send_status', description:'Consulta e reconcilia somente por GET; nunca repete o envio.', annotations:$readOnly);
        }
        if ($context->hasScope(McpScopes::SEND_CONTACT_MESSAGE)) {
            $builder->addTool([$directMessageTools,'contactPrepareForMcp'], name:'grupizo_contact_message_send_prepare', description:'Prepara uma mensagem de texto para contato e emissor exatos, validando a blocklist global; não envia. Contato bloqueado é rejeitado antes de gerar aprovação; consulte blocklist_check para verificar a proteção.', annotations:$writeSafe);
            $builder->addTool([$directMessageTools,'contactSend'], name:'grupizo_contact_message_send', description:'Registra a intenção aprovada; o worker revalida a blocklist antes do único envio.', annotations:$writeSafe);
            $builder->addTool([$directMessageTools,'status'], name:'grupizo_contact_message_send_status', description:'Consulta e reconcilia somente por GET; nunca repete o envio.', annotations:$readOnly);
        }
        if ($context->hasScope(McpScopes::SEND_BROADCASTS)) {
            $broadcastSchema = ['type' => 'object','additionalProperties' => false,'properties' => [
                'clientId' => ['type' => 'integer','minimum' => 1], 'campaignId' => ['type' => 'integer','minimum' => 1],
                'message' => ['type' => 'string','maxLength' => 4000],
                'communityInstanceIds' => ['type' => 'array','minItems' => 1,'maxItems' => 100,'uniqueItems' => true,'items' => ['type' => 'integer','minimum' => 1]],
                'disableReplies' => ['type' => 'boolean'],
                'content' => ['type' => ['object','null'],'additionalProperties' => false,'required' => ['type'],'properties' => [
                    'type' => ['type' => 'string','enum' => ['text','image','audio','poll']],
                    'text' => ['type' => 'string','maxLength' => 4000], 'disable_replies' => ['type' => 'boolean'],
                    'asset_id' => ['type' => 'integer','minimum' => 1], 'asset_sha256' => ['type' => 'string','pattern' => '^[a-f0-9]{64}$'],
                    'question' => ['type' => 'string','minLength' => 1,'maxLength' => 255],
                    'options' => ['type' => 'array','minItems' => 2,'maxItems' => 12,'uniqueItems' => true,'items' => ['type' => 'string','minLength' => 1,'maxLength' => 100]],
                    'selectable_count' => ['type' => 'integer','minimum' => 1,'maximum' => 12],
                ]],
            ],'required' => ['clientId','campaignId','message','communityInstanceIds','disableReplies']];
            $broadcastPrepareSchema = $broadcastSchema;
            $broadcastPrepareSchema['properties']['idempotencyKey'] = ['type' => 'string','minLength' => 8,'maxLength' => 128];
            $broadcastPrepareSchema['required'][] = 'idempotencyKey';
            $broadcastSchema['properties']['approvalId'] = ['type' => 'string','minLength' => 1];
            $broadcastSchema['required'][] = 'approvalId';
            $builder->addTool([$broadcastTools, 'prepare'], name: 'grupizo_campaign_send_prepare', description: 'Prepara texto, imagem, áudio ou enquete para comunidades selecionadas. content é um objeto: image/audio usam text, disable_replies, asset_id e asset_sha256; poll usa question, options e selectable_count. Apresenta destinos/emissores para aprovação. Não envia. Modelos usam o fluxo nativo próprio.', annotations: new \Mcp\Schema\ToolAnnotations(readOnlyHint: false, destructiveHint: false, idempotentHint: true, openWorldHint: false), inputSchema: $broadcastPrepareSchema);
            $builder->addTool([$broadcastTools, 'execute'], name: 'grupizo_campaign_send_execute', description: 'Após aprovação, registra uma intenção persistente e enfileira o disparo com identidade por operação e por comunidade. Repita exatamente content e os parâmetros aprovados. Estado incerto não é reenviado automaticamente.', annotations: new \Mcp\Schema\ToolAnnotations(readOnlyHint: false, destructiveHint: true, idempotentHint: true, openWorldHint: false), inputSchema: $broadcastSchema);
            $builder->addTool([$broadcastTools, 'status'], name: 'grupizo_campaign_send_status', description: 'Consulta e reconcilia o disparo somente por GET; nunca define rotas nem faz novo POST de envio.', annotations: new \Mcp\Schema\ToolAnnotations(readOnlyHint: false, destructiveHint: false, idempotentHint: true, openWorldHint: false));
        }
        if ($context->hasScope(McpScopes::SEND_BROADCASTS) || $context->hasScope(McpScopes::SEND_POLLS)) {
            // Disparos exigem campaigns:broadcasts:send e enquetes polls:send; a ferramenta valida o escopo pelo tipo.
            $builder->addTool([$broadcastActionTools, 'revokePrepare'], name: 'grupizo_campaign_broadcast_revoke_prepare', description: 'Prepara apagar para todos no WhatsApp um disparo ou enquete já enviado (broadcast_id de grupizo_campaign_broadcasts_list), em todas as comunidades onde foi entregue. Só funciona até 48 horas após o envio. Retorna URL de aprovação; não apaga por si só. Votos de enquete continuam salvos na Grupizo.', annotations: new \Mcp\Schema\ToolAnnotations(readOnlyHint: false, destructiveHint: false, idempotentHint: true, openWorldHint: false));
            $builder->addTool([$broadcastActionTools, 'revoke'], name: 'grupizo_campaign_broadcast_revoke', description: 'Apaga para todos no WhatsApp o disparo ou enquete aprovado. Com execução automática ativa, a Grupizo executa ao aprovar; consulte grupizo_operation_status em vez de chamar esta ferramenta.', annotations: new \Mcp\Schema\ToolAnnotations(readOnlyHint: false, destructiveHint: true, idempotentHint: false, openWorldHint: true));
            $builder->addTool([$broadcastActionTools, 'retryPrepare'], name: 'grupizo_campaign_broadcast_retry_prepare', description: 'Prepara reenviar um disparo ou enquete já concluído somente para as comunidades em que o envio falhou. Comunidades entregues ou sem confirmação nunca recebem de novo. Retorna URL de aprovação; não envia por si só.', annotations: new \Mcp\Schema\ToolAnnotations(readOnlyHint: false, destructiveHint: false, idempotentHint: true, openWorldHint: false));
            $builder->addTool([$broadcastActionTools, 'retry'], name: 'grupizo_campaign_broadcast_retry', description: 'Reenvia o disparo ou enquete aprovado às comunidades com falha, como uma nova operação no conector. Com execução automática ativa, a Grupizo executa ao aprovar; consulte grupizo_operation_status em vez de chamar esta ferramenta.', annotations: new \Mcp\Schema\ToolAnnotations(readOnlyHint: false, destructiveHint: true, idempotentHint: false, openWorldHint: true));
        }
        if ($context->hasScope(McpScopes::CREATE_COMMUNITIES)) {
            $builder->addTool([$communityProvisionTools, 'createPrepare'], name: 'grupizo_community_create_prepare', description: 'Prepara a criação completa de uma Comunidade da campanha, incluindo modelo e conexão, para aprovação na Grupizo. Não cria nem provisiona.', annotations: $writeSafe);
            $builder->addTool([$communityProvisionTools, 'create'], name: 'grupizo_community_create', description: 'Registra uma intenção aprovada para o worker criar e provisionar a Comunidade pelo fluxo durável do painel. Não apresenta a criação como concluída antes da confirmação.', annotations: $writeSafe);
        }
        if ($context->hasScope(McpScopes::IMPORT_COMMUNITIES)) {
            $builder->addTool([$communityProvisionTools, 'importPrepare'], name: 'grupizo_community_import_prepare', description: 'Confere se uma Comunidade existe na conexão autorizada e prepara a importação completa para aprovação. Não reserva nem altera.', annotations: $writeSafe);
            $builder->addTool([$communityProvisionTools, 'import'], name: 'grupizo_community_import', description: 'Registra a intenção aprovada de importação completa para o worker. O fluxo durável aplica as etapas WhatsApp e o vínculo com a campanha.', annotations: $writeSafe);
        }
        if ($context->hasScope(McpScopes::CREATE_COMMUNITIES) || $context->hasScope(McpScopes::IMPORT_COMMUNITIES)) {
            $builder->addTool([$communityProvisionTools, 'status'], name: 'grupizo_community_provision_status', description: 'Consulta somente o estado persistido da criação ou importação. Não inicia nem repete alterações no WhatsApp.', annotations: $readOnly);
        }
        if ($context->hasScope(McpScopes::CREATE_GROUPS)) {
            $builder->addTool([$groupProvisionTools, 'createPrepare'], name: 'grupizo_group_create_prepare', description: 'Prepara a criação de um grupo de entrada em campanha de teste/rascunho e solicita aprovação; não cria no WhatsApp.', annotations: $writeSafe);
            $builder->addTool([$groupProvisionTools, 'create'], name: 'grupizo_group_create', description: 'Após aprovação, registra intenção persistente; o worker executa o fluxo completo do painel.', annotations: $writeSafe);
        }
        if ($context->hasScope(McpScopes::IMPORT_GROUPS)) {
            $builder->addTool([$groupProvisionTools, 'importPrepare'], name: 'grupizo_group_import_prepare', description: 'Confere o grupo na conexão da campanha e prepara a aprovação; não vincula nem modifica WhatsApp.', annotations: $writeSafe);
            $builder->addTool([$groupProvisionTools, 'import'], name: 'grupizo_group_import', description: 'Após aprovação, registra intenção persistente de importar e vincular o grupo usando o fluxo completo do painel.', annotations: $writeSafe);
        }
        if ($context->hasScope(McpScopes::CREATE_GROUPS) || $context->hasScope(McpScopes::IMPORT_GROUPS)) {
            $builder->addTool([$groupProvisionTools, 'status'], name: 'grupizo_group_provision_status', description: 'Consulta somente a operação persistida; não inicia nem repete ações no WhatsApp.', annotations: $readOnly);
        }
        if ($context->hasScope(McpScopes::EDIT_CAMPAIGNS)) {
            $builder->addTool([$writeTools, 'campaignUpdate'], name: 'grupizo_campaign_update', description: 'Altera somente o nome de uma campanha existente. Informe o nome atual em expectedName para evitar sobrescrever edições concorrentes. Não muda capa, descrição, regras ou dispara mensagens.', annotations: $writeSafe);
        }
        if ($context->hasScope(McpScopes::EDIT_CAMPAIGN_COVER)) {
            $builder->addTool([$campaignCoverTools, 'update'], name: 'grupizo_campaign_cover_update', description: 'Substitui ou remove somente a capa local de uma campanha, sem alterar foto de comunidade no WhatsApp. Use cover_revision da consulta, imagem JPG/PNG/WEBP em base64 ou removeImage, e idempotencyKey. Não envia mensagens.', annotations: $writeSafe);
        }
        if ($context->hasScope(McpScopes::CREATE_CAMPAIGNS)) {
            $builder->addTool([$writeTools, 'campaignCreate'], name: 'grupizo_campaign_create', description: 'Cria somente um rascunho de campanha para cliente e número conectado autorizados. Exige idempotencyKey única por intenção; repetir a mesma chave não duplica a campanha. Não envia mensagens.', annotations: new \Mcp\Schema\ToolAnnotations(readOnlyHint: false, destructiveHint: false, idempotentHint: true, openWorldHint: false));
        }
        if ($context->hasScope(McpScopes::DELETE_CAMPAIGNS)) {
            $builder->addTool([$campaignDeletionTools,'prepare'], name:'grupizo_campaign_delete_prepare', description:'Revalida dependências e prepara a exclusão lógica. Histórico é preservado e nenhum recurso do WhatsApp é apagado.', annotations:$writeSafe);
            $builder->addTool([$campaignDeletionTools,'execute'], name:'grupizo_campaign_delete', description:'Após aprovação, revalida dependências sob trava e remove a campanha somente do uso operacional.', annotations:$writeSafe);
        }
        if ($context->hasScope(McpScopes::EDIT_DRAFTS) || $context->hasScope(McpScopes::CREATE_SCHEDULES)
            || $context->hasScope(McpScopes::EDIT_SCHEDULES) || $context->hasScope(McpScopes::SEND_BROADCASTS)
            || $context->hasScope(McpScopes::EDIT_CAMPAIGNS) || $context->hasScope(McpScopes::EDIT_CAMPAIGN_MODEL)) {
            $builder->addTool([$contentAssetTools, 'imageUploadForMcp'], name: 'grupizo_campaign_content_image_upload', description: 'Armazena imagem privada JPG/PNG/WEBP para uso message ou model, no diretório aceito pelo conector. Retorna ID e SHA-256; não agenda nem envia.', annotations: new \Mcp\Schema\ToolAnnotations(readOnlyHint: false, destructiveHint: false, idempotentHint: true, openWorldHint: false));
            $builder->addTool([$contentAssetTools, 'audioUploadForMcp'], name: 'grupizo_campaign_content_audio_upload', description: 'Converte um arquivo de áudio MP3/WAV/M4A/AAC/OGG em mensagem de voz privada OGG/Opus para uso posterior. Não envia.', annotations: new \Mcp\Schema\ToolAnnotations(readOnlyHint: false, destructiveHint: false, idempotentHint: true, openWorldHint: false));
        }
        if ($context->hasScope(McpScopes::EDIT_DRAFTS)) {
            $builder->addTool([$advancedDraftTools, 'create'], name: 'grupizo_campaign_draft_content_create', description: 'Salva conteúdo sem envio. content é um objeto: text usa text/disable_replies; image e audio usam asset_id/asset_sha256 do upload privado; poll usa question/options/selectable_count; model usa name/description/general_chat_enabled. Descubra communityInstanceIds em campaign_communities_list.', annotations: new \Mcp\Schema\ToolAnnotations(readOnlyHint: false, destructiveHint: false, idempotentHint: true, openWorldHint: false), inputSchema: [
                'type' => 'object','additionalProperties' => false,'properties' => [
                    'clientId' => ['type' => 'integer','minimum' => 1], 'campaignId' => ['type' => 'integer','minimum' => 1],
                    'communityInstanceIds' => ['type' => 'array','minItems' => 1,'maxItems' => 100,'uniqueItems' => true,'items' => ['type' => 'integer','minimum' => 1]],
                    'idempotencyKey' => ['type' => 'string','minLength' => 8,'maxLength' => 128],
                    'content' => ['type' => 'object','additionalProperties' => false,'required' => ['type'],'properties' => [
                        'type' => ['type' => 'string','enum' => ['text','image','audio','poll','model']],
                        'text' => ['type' => 'string','maxLength' => 4000], 'disable_replies' => ['type' => 'boolean'],
                        'asset_id' => ['type' => 'integer','minimum' => 1], 'asset_sha256' => ['type' => 'string','pattern' => '^[a-f0-9]{64}$'],
                        'question' => ['type' => 'string','minLength' => 1,'maxLength' => 255],
                        'options' => ['type' => 'array','minItems' => 2,'maxItems' => 12,'uniqueItems' => true,'items' => ['type' => 'string','minLength' => 1,'maxLength' => 100]],
                        'selectable_count' => ['type' => 'integer','minimum' => 1,'maximum' => 12],
                        'name' => ['type' => 'string','minLength' => 2,'maxLength' => 120], 'description' => ['type' => 'string','maxLength' => 1000],
                        'general_chat_enabled' => ['type' => 'boolean'],
                    ]],
                ],'required' => ['clientId','campaignId','content','communityInstanceIds','idempotencyKey'],
            ]);
            $builder->addTool([$advancedDraftTools, 'get'], name: 'grupizo_campaign_draft_content_get', description: 'Consulta tipo e revisão do rascunho de mensagem ou modelo sem ler arquivo privado ou enviar.', annotations: $readOnly);
            $builder->addTool([$advancedDraftTools, 'update'], name: 'grupizo_campaign_draft_content_update', description: 'Edita o mesmo rascunho com revisão exata; aceita texto, imagem, enquete ou modelo, sem enviar.', annotations: $writeSafe);
            $builder->addTool([$writeTools, 'draftCreateForMcp'], name: 'grupizo_campaign_draft_create', description: 'Salva um rascunho de texto sem agendar ou enviar. Primeiro chame campaign_communities_list para a mesma campanha e selecione de 1 a 100 community_instance_id com eligible_for_message_draft=true. Não use IDs da ferramenta groups. Repetir a mesma idempotencyKey com parâmetros idênticos é seguro.', annotations: new \Mcp\Schema\ToolAnnotations(readOnlyHint: false, destructiveHint: false, idempotentHint: true, openWorldHint: false), inputSchema: [
                'type' => 'object', 'additionalProperties' => false,
                'properties' => [
                    'clientId' => ['type' => 'integer', 'minimum' => 1, 'description' => 'ID do cliente retornado por account.'],
                    'campaignId' => ['type' => 'integer', 'minimum' => 1, 'description' => 'ID da campanha retornado por campaigns.'],
                    'message' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 4000, 'description' => 'Texto que ficará salvo no rascunho; não será enviado.'],
                    'communityInstanceIds' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 100, 'uniqueItems' => true, 'items' => ['type' => 'integer', 'minimum' => 1], 'description' => 'community_instance_id retornados por campaign_communities_list com eligible_for_message_draft=true.'],
                    'idempotencyKey' => ['type' => 'string', 'minLength' => 8, 'maxLength' => 128, 'description' => 'Identidade estável desta criação; reutilize somente ao repetir exatamente a mesma solicitação.'],
                ],
                'required' => ['clientId', 'campaignId', 'message', 'communityInstanceIds', 'idempotencyKey'],
            ]);
            $builder->addTool([$writeTools, 'draftUpdate'], name: 'grupizo_campaign_draft_update', description: 'Altera em lugar o texto de um rascunho sem mídia nem enquete. Informe o texto atual em expectedMessage. Não agenda ou envia.', annotations: $writeSafe);
        }
        if ($context->hasScope(McpScopes::DELETE_DRAFTS)) {
            $builder->addTool([$writeTools, 'draftDelete'], name: 'grupizo_campaign_draft_delete', description: 'Exclui somente um rascunho, nunca agendamento/envio. Para broadcast use expectedMessage atual. Para modelo use draftType=model, expectedMessage vazio e expectedRevision retornada por grupizo_campaign_draft_content_get.', annotations: new \Mcp\Schema\ToolAnnotations(readOnlyHint: false, destructiveHint: true, idempotentHint: false, openWorldHint: false));
        }
        if ($context->hasScope(McpScopes::EDIT_CAMPAIGN_LINKS)) {
            $builder->addTool([$writeTools, 'campaignLinkUpdate'], name: 'grupizo_campaign_link_update', description: 'Altera apenas o caminho público da campanha. Informe hostname e slug atuais em expectedHostname e expectedSlug (ambos vazios se não houver link). O domínio é escolhido pelo serviço de domínios autorizados da Grupizo; não é possível informar domínio arbitrário.', annotations: $writeSafe);
        }
        if ($context->hasScope(McpScopes::READ_CONTACTS)) {
            $builder->addTool([$tools, 'contacts'], name: 'contacts', description: 'Lista contatos do cliente autorizado.', annotations: $readOnly);
            $builder->addTool([$tools, 'campaignContactsSettings'], name: 'grupizo_campaign_contacts_settings_get', description: 'Consulta o estado de captura automática e as comunidades monitoradas de uma campanha autorizada. Retorna revision para controle de concorrência.', annotations: $readOnly);
        }
        if ($context->hasScope(McpScopes::EDIT_CONTACTS)) {
            $builder->addTool([$writeTools, 'contactUpdate'], name: 'grupizo_contact_update', description: 'Altera somente o nome de um contato existente. Informe o nome atual em expectedName para evitar sobrescrever uma edição concorrente. Não altera telefone, tags ou campanhas.', annotations: $writeSafe);
        }
        if ($context->hasScope(McpScopes::CREATE_CONTACTS) && $context->hasScope(McpScopes::EDIT_CONTACTS)) {
            $builder->addTool([$writeTools, 'contactCreate'], name: 'grupizo_contact_create', description: 'Cadastra ou atualiza um único contato pelo telefone, reutilizando a normalização e deduplicação da biblioteca. Exige contacts:create, contacts:edit e idempotencyKey única por intenção. Não envia mensagens.', annotations: new \Mcp\Schema\ToolAnnotations(readOnlyHint: false, destructiveHint: true, idempotentHint: true, openWorldHint: false));
        }
        if ($context->hasScope(McpScopes::IMPORT_CONTACTS) && $context->hasScope(McpScopes::CREATE_CONTACTS)
            && $context->hasScope(McpScopes::EDIT_CONTACTS)) {
            $builder->addTool([$contactImportTools, 'prepare'], name: 'grupizo_contacts_import_prepare', description: 'Prepara até 20 contatos estruturados, mostra novos e existentes e exige aprovação autenticada. Não grava nem envia.', annotations: new \Mcp\Schema\ToolAnnotations(readOnlyHint: false, destructiveHint: false, idempotentHint: true, openWorldHint: false));
            $builder->addTool([$contactImportTools, 'prepareCsv'], name: 'grupizo_contacts_import_csv_prepare', description: 'Lê conteúdo de arquivo CSV codificado em base64 (até 64 KiB e 20 contatos) com o parser do painel; retorna a prévia e a aprovação para grupizo_contacts_import. Não busca URLs, não grava nem envia.', annotations: new \Mcp\Schema\ToolAnnotations(readOnlyHint: false, destructiveHint: false, idempotentHint: true, openWorldHint: false));
            $builder->addTool([$contactImportTools, 'import'], name: 'grupizo_contacts_import', description: 'Importa o lote aprovado pelo usuário via importador do painel, com deduplicação e auditoria. Requer escopos de importar, criar e editar; tag exige escopo próprio. Repetir a aprovação não duplica contatos.', annotations: new \Mcp\Schema\ToolAnnotations(readOnlyHint: false, destructiveHint: true, idempotentHint: true, openWorldHint: false));
        }
        if ($context->hasScope(McpScopes::CREATE_CONTACT_TAGS)) {
            $builder->addTool([$contactTagTools, 'create'], name: 'grupizo_contact_tag_create', description: 'Cria ou retorna uma tag do cliente autorizado, pelo serviço da biblioteca de contatos. Exige identidade persistente e não envia mensagens.', annotations: $writeSafe);
        }
        if ($context->hasScope(McpScopes::BULK_CONTACT_TAGS)) {
            $builder->addTool([$contactTagTools, 'prepare'], name: 'grupizo_contacts_tag_bulk_prepare', description: 'Prepara aprovação para aplicar ou remover uma tag em 1 a 500 contatos exatos. Exibe quantidade e operação; não altera contatos.', annotations: $writeSafe);
            $builder->addTool([$contactTagTools, 'execute'], name: 'grupizo_contacts_tag_bulk', description: 'Aplica alteração de tag aprovada aos contatos exatos. Mudança do estado revisado exige nova aprovação; repetição retorna resultado persistido.', annotations: $writeSafe);
        }
        if ($context->hasScope(McpScopes::SYNC_CAMPAIGN_CONTACTS)) {
            $builder->addTool([$contactSyncTools, 'prepare'], name: 'grupizo_campaign_contacts_sync_prepare', description: 'Prepara revisão da campanha, conexão, tag e comunidades para salvar contatos. Não consulta membros nem cria contatos.', annotations: $writeSafe);
            $builder->addTool([$contactSyncTools, 'execute'], name: 'grupizo_campaign_contacts_sync', description: 'Após aprovação exata, registra operação persistente de sincronização. O worker consulta membros e salva contatos pelo serviço do painel sem duplicar a identidade.', annotations: $writeSafe);
            $builder->addTool([$contactSyncTools, 'status'], name: 'grupizo_campaign_contacts_sync_status', description: 'Consulta apenas o estado e o resultado persistido; não consulta WhatsApp nem sincroniza novamente.', annotations: $writeSafe);
        }
        if ($context->hasScope(McpScopes::EDIT_CONTACT_TAGS)) {
            $builder->addTool([$writeTools, 'contactTagAdd'], name: 'grupizo_contact_tag_add', description: 'Adiciona uma tag existente a um contato identificado do cliente autorizado. Não cria tags nem envia mensagens.', annotations: $writeSafe);
            $builder->addTool([$writeTools, 'contactTagRemove'], name: 'grupizo_contact_tag_remove', description: 'Remove uma tag existente de um contato identificado do cliente autorizado. Não exclui o contato.', annotations: $writeSafe);
        }
        if ($context->hasScope(McpScopes::DELETE_CONTACTS)) {
            $builder->addTool([$writeTools, 'contactDeletePrepare'], name: 'grupizo_contact_delete_prepare', description: 'Prepara a exclusão de um contato individual e retorna uma URL para aprovação autenticada pelo usuário na Grupizo. Não exclui por si só.', annotations: new \Mcp\Schema\ToolAnnotations(readOnlyHint: false, destructiveHint: false, idempotentHint: true, openWorldHint: false));
            $builder->addTool([$writeTools, 'contactDelete'], name: 'grupizo_contact_delete', description: 'Exclui um contato individual apenas após aprovação autenticada e ainda válida, vinculada ao nome e telefone atuais. Não remove ninguém do WhatsApp.', annotations: new \Mcp\Schema\ToolAnnotations(readOnlyHint: false, destructiveHint: true, idempotentHint: false, openWorldHint: false));
        }
        if ($context->hasScope(McpScopes::CONFIGURE_CONTACT_CAPTURE)) {
            $builder->addTool([$writeTools, 'campaignContactsSettingsUpdate'], name: 'grupizo_campaign_contacts_settings_update', description: 'Altera a captura automática de contatos com base na revision atual. Reutiliza a configuração do painel, não sincroniza contatos imediatamente e não envia mensagens.', annotations: $writeSafe);
        }
        if ($context->hasScope(McpScopes::CONFIGURE_CAMPAIGN_NUMBERS)) {
            $builder->addTool([$writeTools, 'campaignNumbersSettingsUpdate'], name: 'grupizo_campaign_numbers_settings_update', description: 'Altera somente os percentuais de distribuição dos números ativos da campanha. Informe expectedWeights conforme a última consulta e weights somando 100; alterações concorrentes são rejeitadas. Não associa, remove, desconecta nem envia.', annotations: $writeSafe);
        }
        if ($context->hasScope(McpScopes::REMOVE_CAMPAIGN_NUMBER)) {
            $builder->addTool([$campaignNumberRemovalTools, 'prepare'], name: 'grupizo_campaign_numbers_remove_prepare', description: 'Prepara aprovação autenticada para remover apenas o vínculo de um número com uma campanha. Não desconecta o WhatsApp nem remove membros.', annotations: $writeSafe);
            $builder->addTool([$campaignNumberRemovalTools, 'remove'], name: 'grupizo_campaign_numbers_remove', description: 'Após aprovação, remove o vínculo do número somente se o estado não mudou e não existem jobs pendentes ou incertos. Preserva a conexão e as participações no WhatsApp.', annotations: new \Mcp\Schema\ToolAnnotations(readOnlyHint: false, destructiveHint: true, idempotentHint: true, openWorldHint: false));
        }
        if ($context->hasScope(McpScopes::ADD_CAMPAIGN_NUMBER)) {
            $builder->addTool([$campaignNumberAdditionTools, 'prepare'], name: 'grupizo_campaign_numbers_assign_prepare', description: 'Prepara aprovação para provisionar um número conectado em todos os destinos da campanha. Não altera WhatsApp nem ativa a associação.', annotations: $writeSafe);
            $builder->addTool([$campaignNumberAdditionTools, 'assign'], name: 'grupizo_campaign_numbers_assign', description: 'Após aprovação exata, registra intenção persistente. O worker promove o número por destino e só ativa a associação após confirmação de todos; resultados incertos não repetem POST.', annotations: $writeSafe);
            $builder->addTool([$campaignNumberAdditionTools, 'status'], name: 'grupizo_campaign_numbers_assign_status', description: 'Consulta somente o ledger persistido da associação. Não inicia nem repete provisionamento no WhatsApp.', annotations: $readOnly);
        }
        if ($context->hasScope(McpScopes::CONFIGURE_WELCOME)) {
            $builder->addTool([$welcomeTools, 'get'], name: 'grupizo_campaign_welcome_get', description: 'Consulta configuração de boas-vindas e revisão. Não sincroniza nem envia.', annotations: $readOnly);
            $builder->addTool([$welcomeTools, 'prepare'], name: 'grupizo_campaign_welcome_prepare', description: 'Valida mensagens e imagens de boas-vindas e prepara aprovação exata. Ativação ou edição de regras ativas exige campaigns:welcome:activate; não envia.', annotations: $writeSafe);
            $builder->addTool([$welcomeTools, 'update'], name: 'grupizo_campaign_welcome_update', description: 'Após aprovação, salva configuração e intenção durável para sincronização pelo worker. Não declara ativação externa antes de confirmação do conector.', annotations: $writeSafe);
            $builder->addTool([$welcomeTools, 'status'], name: 'grupizo_campaign_welcome_status', description: 'Consulta somente estado persistido: configuração salva e sincronização confirmada são estados distintos. Não envia nem reaplica regras.', annotations: $readOnly);
        }
        if ($context->hasScope(McpScopes::READ_GROUPS)) {
            $builder->addTool([$tools, 'groups'], name: 'groups', description: 'Lista grupos e comunidades do cliente autorizado com id, name e description atuais do catálogo. Antes de editar, consulte esta ferramenta e copie os valores atuais; não adivinhe a descrição. Se o WhatsApp divergir, sincronize o catálogo e consulte novamente.', annotations: $readOnly);
        }
        if ($context->hasScope(McpScopes::SYNC_GROUPS)) {
            $builder->addTool([$groupTools, 'sync'], name: 'grupizo_group_sync', description: 'Atualiza o catálogo de grupos e comunidades de um número conectado autorizado, pelo mesmo serviço do painel. Não vincula a campanhas, cria comunidades ou envia mensagens; rejeita resposta incompleta do conector.', annotations: new \Mcp\Schema\ToolAnnotations(readOnlyHint: false, destructiveHint: false, idempotentHint: true, openWorldHint: true));
        }
        if ($context->hasScope(McpScopes::EDIT_GROUP_METADATA)) {
            $builder->addTool([$groupMetadataTools, 'updateForMcp'], name: 'grupizo_group_metadata_update', description: 'Altera nome e descrição de grupo ou comunidade. Primeiro consulte groups: use id como catalogId e copie name/description para expectedName/expectedDescription. Nunca adivinhe os valores atuais. Em conflito, consulte novamente antes de decidir a alteração. Exige chave de idempotência. Resultado incerto deve ser consultado, nunca reenviado automaticamente; não altera foto, permissões nem vínculos.', annotations: new \Mcp\Schema\ToolAnnotations(readOnlyHint: false, destructiveHint: false, idempotentHint: true, openWorldHint: true));
            $builder->addTool([$groupMetadataTools, 'updateStatus'], name: 'grupizo_group_metadata_update_status', description: 'Consulta o resultado de uma edição de nome e descrição. Pode reconciliar o catálogo local, mas nunca repete a alteração externa.', annotations: new \Mcp\Schema\ToolAnnotations(readOnlyHint: false, destructiveHint: false, idempotentHint: true, openWorldHint: false));
        }
        if ($context->hasScope(McpScopes::EDIT_COMMUNITY_PERMISSIONS)) {
            $builder->addTool([$communityPermissionTools, 'prepare'], name: 'grupizo_community_permissions_prepare', description: 'Consulta permissões atuais da comunidade e prepara aprovação para proteção de dados, adição de membros, entrada e criação de grupos. Não promove participantes nem altera o modelo da campanha.', annotations: $writeSafe);
            $builder->addTool([$communityPermissionTools, 'update'], name: 'grupizo_community_permissions_update', description: 'Após aprovação exata, registra intenção para o worker aplicar as permissões da comunidade pelo serviço existente. Não repete resultado incerto.', annotations: $writeSafe);
            $builder->addTool([$communityPermissionTools, 'status'], name: 'grupizo_community_permissions_status', description: 'Consulta ledger e permissões efetivas por GET. Nunca reaplica configurações.', annotations: $writeSafe);
        }
        if ($context->hasScope(McpScopes::EDIT_GROUP_PHOTO)) {
            $builder->addTool([$groupPhotoTools, 'recoveryPrepare'], name: 'grupizo_group_photo_recovery_prepare', description: 'Prepara encerramento conservador de tentativa de foto incerta, somente com recibo terminal e foto/nome/descrição observados inalterados. Não faz upload; exige aprovação autenticada.', annotations: $writeSafe);
            $builder->addTool([$groupPhotoTools, 'prepare'], name: 'grupizo_group_photo_prepare', description: 'Valida uma foto JPG, PNG ou WEBP de até 5 MB e prepara aprovação para alterar a foto de um grupo ou comunidade autorizado. Não envia nem armazena a foto.', annotations: $writeSafe);
            $builder->addTool([$groupPhotoTools, 'update'], name: 'grupizo_group_photo_update', description: 'Após aprovação autenticada, armazena a foto em espaço privado e registra uma intenção persistente para o worker. Não informa sucesso antes de confirmação no WhatsApp.', annotations: $writeSafe);
            $builder->addTool([$groupPhotoTools, 'status'], name: 'grupizo_group_photo_status', description: 'Consulta o estado da foto por GET sem repetir upload; pode reconciliar o catálogo local. Resultado incerto permanece pendente de reconciliação.', annotations: new \Mcp\Schema\ToolAnnotations(readOnlyHint: false, destructiveHint: false, idempotentHint: true, openWorldHint: false));
        }
        if ($context->hasScope(McpScopes::UNLINK_COMMUNITIES)) {
            $builder->addTool([$communityTools, 'unlinkPrepare'], name: 'grupizo_campaign_community_unlink_prepare', description: 'Prepara desvinculação de comunidade secundária e retorna URL de aprovação autenticada. Não altera dados nem o WhatsApp.', annotations: new \Mcp\Schema\ToolAnnotations(readOnlyHint: false, destructiveHint: false, idempotentHint: true, openWorldHint: false));
            $builder->addTool([$communityTools, 'unlink'], name: 'grupizo_campaign_community_unlink', description: 'Desvincula somente uma comunidade secundária da campanha após aprovação autenticada; preserva a comunidade no WhatsApp e seu histórico na Grupizo.', annotations: new \Mcp\Schema\ToolAnnotations(readOnlyHint: false, destructiveHint: true, idempotentHint: false, openWorldHint: false));
        }
        if ($context->hasScope(McpScopes::READ_CONNECTIONS)) {
            $builder->addTool([$tools, 'connections'], name: 'connections', description: 'Lista estados das conexões WhatsApp do cliente autorizado.', annotations: $readOnly);
        }
        if ($context->hasScope(McpScopes::READ_AUTOMATIONS)) {
            $builder->addTool([$tools, 'automations'], name: 'automations', description: 'Lista automações do cliente autorizado.', annotations: $readOnly);
            $builder->addTool([$tools, 'automationExecutions'], name: 'automation_executions', description: 'Histórico da automação autorizada.', annotations: $readOnly);
        }
        if ($context->hasScope(McpScopes::ACTIVATE_AUTOMATIONS)) {
            $builder->addTool([$writeTools, 'automationActivatePrepare'], name: 'grupizo_automation_activate_prepare', description: 'Prepara a ativação de uma automação publicada e retorna uma URL para confirmação autenticada pelo usuário na Grupizo. Não ativa por si só.', annotations: new \Mcp\Schema\ToolAnnotations(readOnlyHint: false, destructiveHint: false, idempotentHint: true, openWorldHint: false));
            $builder->addTool([$writeTools, 'automationActivate'], name: 'grupizo_automation_activate', description: 'Ativa somente uma automação existente após confirmação autenticada ainda válida. Informe o ID da aprovação e o estado esperado utilizado na preparação. Não cria nem edita fluxos.', annotations: $writeSafe);
        }
        if ($context->hasScope(McpScopes::DEACTIVATE_AUTOMATIONS)) {
            $builder->addTool([$writeTools, 'automationDeactivate'], name: 'grupizo_automation_deactivate', description: 'Desativa uma automação ativa existente. Informe status, nome e versão publicada atuais para evitar sobrescrever alterações concorrentes. Execuções já iniciadas podem continuar. Não exclui nem edita o fluxo.', annotations: $writeSafe);
        }
        if ($context->hasScope(McpScopes::READ_REPORTS)) {
            $builder->addTool([$tools, 'reports'], name: 'reports', description: 'Lista relatórios do cliente autorizado.', annotations: $readOnly);
            $builder->addTool([$tools, 'campaignReports'], name: 'campaign_reports_list', description: 'Lista relatórios disponíveis para uma campanha autorizada.', annotations: $readOnly);
            $builder->addTool([$tools, 'reportDownload'], name: 'campaign_report_download', description: 'Retorna status e URL sem token de relatório existente. O aplicativo deve fazer GET com Bearer OAuth MCP; cada download revalida token, scope, cliente e relatório.', annotations: $readOnly);
        }
        if ($context->hasScope(McpScopes::GENERATE_REPORTS)) {
            $builder->addTool([$writeTools, 'reportGenerate'], name: 'grupizo_report_generate', description: 'Gera e preserva um relatório de campanha. Escolha periodPreset e sections entre os valores do schema. Para custom, informe periodStart e periodEnd no formato AAAA-MM-DD. Consulte campaign_report_download com report_id para obter o PDF autenticado.', annotations: new \Mcp\Schema\ToolAnnotations(readOnlyHint: false, destructiveHint: false, idempotentHint: true, openWorldHint: false), inputSchema: [
                'type' => 'object','additionalProperties' => false,
                'properties' => [
                    'clientId' => ['type' => 'integer','minimum' => 1,'description' => 'ID retornado por account.'],
                    'campaignId' => ['type' => 'integer','minimum' => 1,'description' => 'ID retornado por campaigns.'],
                    'title' => ['type' => 'string','minLength' => 3,'maxLength' => 160],
                    'periodPreset' => ['type' => 'string','enum' => ['today','yesterday','last_7_days','last_30_days','this_month','previous_month','custom']],
                    'periodStart' => ['type' => ['string','null'],'description' => 'Data inicial AAAA-MM-DD; obrigatória para custom, null nos demais períodos.'],
                    'periodEnd' => ['type' => ['string','null'],'description' => 'Data final AAAA-MM-DD; obrigatória para custom, null nos demais períodos.'],
                    'sections' => ['type' => 'array','minItems' => 1,'maxItems' => count(\App\Domain\Reports\ReportRepository::SECTIONS),'uniqueItems' => true,'items' => ['type' => 'string','enum' => \App\Domain\Reports\ReportRepository::SECTIONS]],
                    'idempotencyKey' => ['type' => 'string','minLength' => 8,'maxLength' => 128,'description' => 'Chave estável da geração; repita somente com os mesmos parâmetros.'],
                ],'required' => ['clientId','campaignId','title','periodPreset','periodStart','periodEnd','sections','idempotencyKey'],
            ]);
        }
        if ($context->hasScope(McpScopes::READ_BLOCKLIST)) {
            $builder->addTool([$tools, 'blocklist'], name: 'blocklist_list', description: 'Lista bloqueios da conta, com busca e paginação.', annotations: $readOnly);
            $builder->addTool([$tools, 'blocklistEntry'], name: 'blocklist_get', description: 'Consulta um bloqueio da conta por identificador.', annotations: $readOnly);
            $builder->addTool([$tools, 'blocklistCheck'], name: 'blocklist_check', description: 'Verifica se um telefone está na lista de bloqueio da conta.', annotations: $readOnly);
        }
        if ($context->hasScope(McpScopes::REMOVE_BLOCKLIST)) {
            $builder->addTool([$blacklistTools, 'removePrepare'], name: 'grupizo_blocklist_remove_prepare', description: 'Prepara a remoção de um bloqueio global; exige proprietário e autorização explícita de todos os clientes. Retorna URL de aprovação autenticada e não altera a lista.', annotations: new \Mcp\Schema\ToolAnnotations(readOnlyHint: false, destructiveHint: false, idempotentHint: true, openWorldHint: false));
            $builder->addTool([$blacklistTools, 'remove'], name: 'grupizo_blocklist_remove', description: 'Remove um bloqueio global apenas após confirmação autenticada, se telefone, nome, motivo e conjunto de clientes não mudaram. Não reinsere a pessoa em comunidades.', annotations: new \Mcp\Schema\ToolAnnotations(readOnlyHint: false, destructiveHint: true, idempotentHint: false, openWorldHint: false));
        }
        if ($context->hasScope(McpScopes::ADD_BLOCKLIST)) {
            $builder->addTool([$blacklistTools, 'addPrepare'], name: 'grupizo_blocklist_add_prepare', description: 'Prepara o bloqueio global de um número e mostra o alcance conhecido. Exige proprietário, acesso a todos os clientes e aprovação autenticada; não cria regra nem remove participantes.', annotations: new \Mcp\Schema\ToolAnnotations(readOnlyHint: false, destructiveHint: false, idempotentHint: true, openWorldHint: false));
            $builder->addTool([$blacklistTools, 'add'], name: 'grupizo_blocklist_add', description: 'Após aprovação autenticada, registra a regra global uma vez e solicita remoção nos números conectados. Retorna separadamente regra ativa e estado do job; resultado incerto não é reenfileirado automaticamente.', annotations: new \Mcp\Schema\ToolAnnotations(readOnlyHint: false, destructiveHint: true, idempotentHint: true, openWorldHint: false));
            $builder->addTool([$blacklistTools, 'addStatus'], name: 'grupizo_blocklist_add_status', description: 'Consulta o estado persistente do bloqueio e de sua remoção de participantes. Não executa nem repete remoções.', annotations: new \Mcp\Schema\ToolAnnotations(readOnlyHint: true, destructiveHint: false, idempotentHint: true, openWorldHint: false));
        }
        if ($context->hasScope(McpScopes::EDIT_BLOCKLIST)) {
            $builder->addTool([$blacklistTools, 'updateDetails'], name: 'grupizo_blocklist_update_details', description: 'Edita somente nome e motivo de um bloqueio global, sem mudar o telefone nem executar remoções. Exige proprietário, acesso explícito a todos os clientes e os valores atuais para detectar conflitos.', annotations: $writeSafe);
        }
        if ($context->hasScope(McpScopes::READ_SCHEDULES)) {
            $builder->addTool([$tools, 'schedules'], name: 'schedules_list', description: 'Lista agendamentos reais com filtros e paginação; não executa operações.', annotations: $readOnly);
            $builder->addTool([$tools, 'schedule'], name: 'schedule_get', description: 'Consulta um agendamento autorizado e seu estado.', annotations: $readOnly);
        }
        if ($context->hasScope(McpScopes::RESCHEDULE_SCHEDULES)) {
            $builder->addTool([$scheduleTools, 'reschedulePrepare'], name: 'grupizo_campaign_schedule_reschedule_prepare', description: 'Prepara o reagendamento de um envio já agendado e retorna URL de aprovação autenticada; não cria outro envio nem altera horário.', annotations: new \Mcp\Schema\ToolAnnotations(readOnlyHint: false, destructiveHint: false, idempotentHint: true, openWorldHint: false));
            $builder->addTool([$scheduleTools, 'reschedule'], name: 'grupizo_campaign_schedule_reschedule', description: 'Reagenda o mesmo job no conector e o registro no banco após aprovação autenticada. Exige o horário anterior exato e fuso America/Sao_Paulo. Não cria outro disparo.', annotations: new \Mcp\Schema\ToolAnnotations(readOnlyHint: false, destructiveHint: true, idempotentHint: false, openWorldHint: false));
            $builder->addTool([$scheduleTools, 'rescheduleStatus'], name: 'grupizo_campaign_schedule_reschedule_status', description: 'Consulta e reconcilia por GET a intenção de reagendamento; nunca altera horário nem inicia envio.', annotations: new \Mcp\Schema\ToolAnnotations(readOnlyHint: true, destructiveHint: false, idempotentHint: true, openWorldHint: false));
        }
        if ($context->hasScope(McpScopes::EDIT_SCHEDULES)) {
            $builder->addTool([$scheduleEditTools, 'prepare'], name: 'grupizo_campaign_schedule_edit_prepare', description: 'Prepara edição de texto/horário ou conteúdo canônico completo (texto, imagem, áudio ou enquete). Em content, informe os mesmos texto e disableReplies dos argumentos. Exige aprovação; mantém job e destinos.', annotations: new \Mcp\Schema\ToolAnnotations(readOnlyHint: false, destructiveHint: false, idempotentHint: true, openWorldHint: false));
            $builder->addTool([$scheduleEditTools, 'edit'], name: 'grupizo_campaign_schedule_edit', description: 'Após aprovação, worker edita o mesmo job sem novo disparo. Conteúdo opcional deve ser idêntico ao aprovado. Estado incerto bloqueia envio até reconciliação; modelos e rotas usam fluxos distintos.', annotations: new \Mcp\Schema\ToolAnnotations(readOnlyHint: false, destructiveHint: true, idempotentHint: true, openWorldHint: false));
            $builder->addTool([$scheduleEditTools, 'editStatus'], name: 'grupizo_campaign_schedule_edit_status', description: 'Consulta e reconcilia uma edição aprovada sem repetir a chamada de alteração ao conector.', annotations: new \Mcp\Schema\ToolAnnotations(readOnlyHint: false, destructiveHint: false, idempotentHint: true, openWorldHint: false));
        }
        if ($context->hasScope(McpScopes::EDIT_SCHEDULE_ROUTES)) {
            $builder->addTool([$scheduleRouteTools, 'prepare'], name: 'grupizo_campaign_schedule_routes_prepare', description: 'Prepara troca de destinos e números emissores no mesmo agendamento de texto, imagem, áudio ou enquete, preservando conteúdo. Exige aprovação autenticada; modelos mantêm rotas nativas.', annotations: $writeSafe);
            $builder->addTool([$scheduleRouteTools, 'edit'], name: 'grupizo_campaign_schedule_routes_edit', description: 'Após aprovação, altera as rotas do job agendado sem criar um segundo disparo. Estado incerto bloqueia execução até reconciliação.', annotations: $writeSafe);
            $builder->addTool([$scheduleRouteTools, 'editStatus'], name: 'grupizo_campaign_schedule_routes_status', description: 'Consulta e reconcilia somente por GET, sem repetir a alteração ou executar envio.', annotations: new \Mcp\Schema\ToolAnnotations(readOnlyHint: false, destructiveHint: false, idempotentHint: true, openWorldHint: false));
        }
        if ($context->hasScope(McpScopes::CREATE_SCHEDULES)) {
            $builder->addTool([$scheduleCreation, 'createContentPrepare'], name: 'grupizo_campaign_schedule_content_create_prepare', description: 'Prepara agendamento de imagem, áudio ou enquete com conteúdo canônico e arquivo privado, sem criar job nem enviar.', annotations: new \Mcp\Schema\ToolAnnotations(readOnlyHint: false, destructiveHint: false, idempotentHint: true, openWorldHint: false));
            $builder->addTool([$scheduleCreation, 'createContent'], name: 'grupizo_campaign_schedule_content_create', description: 'Após aprovação autenticada, registra agendamento de imagem, áudio ou enquete no mesmo ledger durável dos agendamentos de texto. O worker cria o job; status não envia.', annotations: new \Mcp\Schema\ToolAnnotations(readOnlyHint: false, destructiveHint: true, idempotentHint: true, openWorldHint: false));
            $builder->addTool([$scheduleCreation, 'createPrepare'], name: 'grupizo_campaign_schedule_create_prepare', description: 'Valida uma mensagem de texto, campanha, comunidades e horário e retorna aprovação autenticada. Não cria job nem envia mensagens.', annotations: new \Mcp\Schema\ToolAnnotations(readOnlyHint: false, destructiveHint: false, idempotentHint: true, openWorldHint: false));
            $builder->addTool([$scheduleCreation, 'create'], name: 'grupizo_campaign_schedule_create', description: 'Após aprovação, cria um agendamento de texto com ID persistente e operação estável no conector. Repetir a mesma aprovação não cria outro job; estado incerto requer consulta.', annotations: new \Mcp\Schema\ToolAnnotations(readOnlyHint: false, destructiveHint: true, idempotentHint: true, openWorldHint: false));
            $builder->addTool([$scheduleCreation, 'createStatus'], name: 'grupizo_campaign_schedule_create_status', description: 'Consulta e reconcilia o agendamento criado por uma aprovação, sem solicitar novo envio ao conector.', annotations: new \Mcp\Schema\ToolAnnotations(readOnlyHint: false, destructiveHint: false, idempotentHint: true, openWorldHint: false));
        }
        if ($context->hasScope(McpScopes::CANCEL_SCHEDULES)) {
            $builder->addTool([$scheduleTools, 'cancelPrepare'], name: 'grupizo_campaign_schedule_cancel_prepare', description: 'Prepara o cancelamento de um agendamento e retorna URL de aprovação autenticada; não altera o envio.', annotations: new \Mcp\Schema\ToolAnnotations(readOnlyHint: false, destructiveHint: false, idempotentHint: true, openWorldHint: false));
            $builder->addTool([$scheduleTools, 'cancel'], name: 'grupizo_campaign_schedule_cancel', description: 'Solicita o cancelamento aprovado do job. Retorna cancelled somente após confirmar o estado do conector e remover o agendamento; pending_confirmation exige reconciliação. Repetir a mesma aprovação é seguro.', annotations: new \Mcp\Schema\ToolAnnotations(readOnlyHint: false, destructiveHint: true, idempotentHint: true, openWorldHint: false));
        }
        if ($context->hasScope(McpScopes::READ_CAMPAIGNS) && $context->hasScope(McpScopes::READ_CONTACTS)) {
            $builder->addTool([$tools, 'engagementContacts'], name: 'engagement_contacts_list', description: 'Lista contatos autorizados e suas classificações de engajamento.', annotations: $readOnly);
        }

        if (LegacyConfig::bool('MCP_AUTO_EXECUTE_APPROVALS_ENABLED', false)) {
            $builder->addTool(
                [new McpApprovedExecution($context), 'status'],
                name: 'grupizo_operation_status',
                description: 'Consulta o encaminhamento automático após aprovação humana. Não executa nem repete operações. submitted significa encaminhado: use os IDs retornados para consultar o resultado da ferramenta específica. Não confunda fila com conclusão/entrega.',
                annotations: $readOnly
            );
        }
        $transport = new \Mcp\Server\Transport\StreamableHttpTransport(
            $request,
            middleware: [
                new \Mcp\Server\Transport\Http\Middleware\CorsMiddleware(),
                // SDK 0.9 checks Origin on its own list. Same as before: only this installation's own origins, so a
                // browser page on another site can never drive the MCP endpoint (MCP clients send no Origin).
                new \Mcp\Server\Transport\Http\Middleware\DnsRebindingProtectionMiddleware(
                    allowedHosts: array_values(array_unique([(string) parse_url(LegacyConfig::appUrl(), PHP_URL_HOST), 'app', 'localhost', '127.0.0.1'])),
                    allowedOrigins: array_values(array_unique([rtrim(LegacyConfig::appUrl(), '/'), 'http://app', 'http://localhost', 'http://127.0.0.1'])),
                ),
            ],
            maxBodyBytes: 262144
        );

        return $builder->build()->run($transport);
    }

    /** As sessões do protocolo (handshake legado) ficam no Redis; sem Redis o servidor segue sem estado. */
    private function redisAvailable(): bool
    {
        try {
            Redis::connection()->command('PING');

            return true;
        } catch (Throwable) {
            return false;
        }
    }
}
