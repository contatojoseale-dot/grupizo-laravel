import { text, number, select, checkbox, details, timezoneChoices } from './shared.js?v=7';

export const triggerSchemas = {
  'trigger.manual': [],
  'trigger.schedule': [
    select('frequency', GrupizoI18n.t('automations.editor.schema.frequencia'), [['minutes', GrupizoI18n.t('automations.editor.schema.a_cada_x_minutos')], ['hours', GrupizoI18n.t('automations.editor.schema.a_cada_x_horas')], ['daily', GrupizoI18n.t('automations.editor.schema.diario')], ['weekly', GrupizoI18n.t('automations.editor.schema.semanal')], ['monthly', GrupizoI18n.t('automations.editor.schema.mensal')], ['custom', GrupizoI18n.t('automations.editor.ui.personalizado')]], { defaultValue: 'daily', required: true }),
    number('interval', GrupizoI18n.t('automations.editor.schema.intervalo'), { min: 1, max: 1440, defaultValue: 10, required: true, visibleWhen: { key: 'frequency', in: ['minutes', 'hours'] } }),
    text('time', GrupizoI18n.t('automations.editor.schema.horario'), { defaultValue: '08:00', required: true, allowExpression: false, visibleWhen: { key: 'frequency', in: ['daily', 'weekly', 'monthly'] } }),
    { type: 'weekdays', key: 'weekdays', label: GrupizoI18n.t('automations.editor.schema.dias'), visibleWhen: { key: 'frequency', equals: 'weekly' } },
    number('month_day', GrupizoI18n.t('automations.editor.schema.dia_do_mes'), { min: 1, max: 31, defaultValue: 1, required: true, visibleWhen: { key: 'frequency', equals: 'monthly' } }),
    text('cron', GrupizoI18n.t('automations.editor.schema.expressao_cron'), { placeholder: GrupizoI18n.t('automations.editor.schema.x_0_9'), required: true, allowExpression: false, visibleWhen: { key: 'frequency', equals: 'custom' } }),
    select('timezone', GrupizoI18n.t('automations.editor.schema.fuso_horario'), timezoneChoices, { defaultValue: 'America/Sao_Paulo', required: true })
  ],
  'trigger.webhook': [
    select('method', GrupizoI18n.t('automations.editor.schema.metodo'), [['POST', GrupizoI18n.t('automations.editor.schema.post')], ['GET', GrupizoI18n.t('automations.editor.schema.get')], ['PUT', GrupizoI18n.t('automations.editor.schema.put')], ['PATCH', GrupizoI18n.t('automations.editor.schema.patch')], ['DELETE', GrupizoI18n.t('automations.editor.schema.delete')]], { defaultValue: 'POST', required: true }),
    text('path', GrupizoI18n.t('automations.editor.schema.path'), { placeholder: GrupizoI18n.t('automations.editor.schema.novo_lead'), allowExpression: false }),
    select('authentication', GrupizoI18n.t('automations.editor.schema.autenticacao'), [['none', GrupizoI18n.t('automations.editor.schema.nenhuma')], ['header', GrupizoI18n.t('automations.editor.schema.header_secret')], ['basic', GrupizoI18n.t('automations.editor.schema.basic_auth')]], { defaultValue: 'none' }),
    text('auth_header', GrupizoI18n.t('automations.editor.schema.nome_do_header'), { defaultValue: 'X-Webhook-Secret', allowExpression: false, visibleWhen: { key: 'authentication', equals: 'header' } }),
    text('auth_secret', GrupizoI18n.t('automations.editor.schema.secret'), { allowExpression: false, sensitive: true, visibleWhen: { key: 'authentication', equals: 'header' } }),
    select('response_mode', GrupizoI18n.t('automations.editor.schema.quando_responder'), [
      ['immediate', GrupizoI18n.t('automations.editor.schema.imediatamente')],
      ['after_workflow', GrupizoI18n.t('automations.editor.schema.apos_concluir_o_workflow')]
    ], { defaultValue: 'immediate', required: true }),
    details(GrupizoI18n.t('automations.editor.schema.resposta_avancada'), [
      number('response_status', GrupizoI18n.t('automations.editor.schema.status_http'), { min: 200, max: 599, defaultValue: 200, allowExpression: false }),
      text('response_body', GrupizoI18n.t('automations.editor.schema.body'), { defaultValue: '{"success":true}' }),
      { type: 'key-value', key: 'response_headers', label: GrupizoI18n.t('automations.editor.schema.headers') }
    ]),
    { type: 'webhook-panel', key: 'webhook_urls', label: GrupizoI18n.t('automations.editor.schema.webhooks') }
  ],
  'trigger.whatsapp_message_received': [
    select('account_id', GrupizoI18n.t('automations.editor.schema.conexao'), [], { dynamic: 'accounts', required: true, allowExpression: true }),
    select('origin', GrupizoI18n.t('automations.editor.schema.origem'), [['all', GrupizoI18n.t('automations.editor.ui.todas')], ['private', GrupizoI18n.t('automations.editor.schema.privado')], ['groups', GrupizoI18n.t('automations.editor.schema.grupos')], ['communities', GrupizoI18n.t('automations.editor.schema.comunidades')]], { defaultValue: 'all' }),
    checkbox('ignore_self', GrupizoI18n.t('automations.editor.schema.ignorar_mensagens_enviadas_pelo_proprio_numero'), { defaultValue: true })
  ],
  'trigger.community_member_joined': [
    select('account_id', GrupizoI18n.t('automations.editor.schema.conexao'), [], { dynamic: 'accounts', required: true }),
    select('monitor', GrupizoI18n.t('automations.editor.schema.monitorar'), [['specific_group', GrupizoI18n.t('automations.editor.schema.grupo_especifico')], ['specific_community', GrupizoI18n.t('automations.editor.schema.comunidade_especifica')], ['specific_campaign', GrupizoI18n.t('automations.editor.schema.campanha_especifica')], ['all_groups', GrupizoI18n.t('automations.editor.schema.todos_os_grupos')], ['all_communities', GrupizoI18n.t('automations.editor.schema.todas_as_comunidades')]], { defaultValue: 'specific_community', required: true }),
    select('target_id', GrupizoI18n.t('automations.editor.schema.grupo_comunidade'), [], { dynamic: 'targets', required: true, allowExpression: true, visibleWhen: { key: 'monitor', in: ['specific_group', 'specific_community'] } }),
    select('campaign_id', GrupizoI18n.t('automations.editor.schema.campanha'), [], { dynamic: 'campaigns', required: true, visibleWhen: { key: 'monitor', equals: 'specific_campaign' }, hint: GrupizoI18n.t('automations.editor.schema.a_automacao_sera_iniciada_para_qualquer_grupo_ou_comunidad') })
  ],
  'trigger.community_member_left': [
    select('account_id', GrupizoI18n.t('automations.editor.schema.conexao'), [], { dynamic: 'accounts', required: true }),
    select('monitor', GrupizoI18n.t('automations.editor.schema.monitorar'), [['specific_group', GrupizoI18n.t('automations.editor.schema.grupo_especifico')], ['specific_community', GrupizoI18n.t('automations.editor.schema.comunidade_especifica')], ['specific_campaign', GrupizoI18n.t('automations.editor.schema.campanha_especifica')], ['all_groups', GrupizoI18n.t('automations.editor.schema.todos_os_grupos')], ['all_communities', GrupizoI18n.t('automations.editor.schema.todas_as_comunidades')]], { defaultValue: 'specific_community', required: true }),
    select('target_id', GrupizoI18n.t('automations.editor.schema.grupo_comunidade'), [], { dynamic: 'targets', required: true, allowExpression: true, visibleWhen: { key: 'monitor', in: ['specific_group', 'specific_community'] } }),
    select('campaign_id', GrupizoI18n.t('automations.editor.schema.campanha'), [], { dynamic: 'campaigns', required: true, visibleWhen: { key: 'monitor', equals: 'specific_campaign' }, hint: GrupizoI18n.t('automations.editor.schema.a_automacao_sera_iniciada_para_qualquer_grupo_ou_comunidad') })
  ],
  'trigger.contact_created': [], 'trigger.whatsapp_disconnected': []
};
