import { text, textarea, select } from './shared.js?v=7';

const messageFields = [
  select('message_type', GrupizoI18n.t('automations.editor.schema.tipo'), [['text', GrupizoI18n.t('automations.editor.schema.texto')], ['image', GrupizoI18n.t('automations.editor.schema.imagem')], ['video', GrupizoI18n.t('automations.editor.schema.video')], ['audio', GrupizoI18n.t('automations.editor.schema.audio')], ['document', GrupizoI18n.t('automations.editor.schema.documento')]], { defaultValue: 'text', required: true }),
  textarea('message', GrupizoI18n.t('automations.editor.schema.mensagem'), { maxLength: 4000, required: true, visibleWhen: { key: 'message_type', equals: 'text' } }),
  text('media', GrupizoI18n.t('automations.editor.schema.arquivo_url'), { required: true, visibleWhen: { key: 'message_type', in: ['image', 'video', 'audio', 'document'] } }),
  textarea('caption', GrupizoI18n.t('automations.editor.schema.legenda'), { maxLength: 4000, visibleWhen: { key: 'message_type', in: ['image', 'video', 'document'] } }),
  text('filename', GrupizoI18n.t('automations.editor.schema.nome_do_arquivo'), { visibleWhen: { key: 'message_type', equals: 'document' } })
];

export const whatsappSchemas = {
  'whatsapp.connected': [select('account_id', GrupizoI18n.t('automations.editor.schema.conexao'), [], { dynamic: 'accounts', required: true, allowExpression: true })],
  'whatsapp.send': [
    select('account_id', GrupizoI18n.t('automations.editor.schema.conexao'), [], { dynamic: 'accounts', required: true }), text('recipient', GrupizoI18n.t('automations.editor.schema.destinatario'), { required: true }), ...messageFields
  ],
  'whatsapp.send_group': [select('account_id', GrupizoI18n.t('automations.editor.schema.conexao'), [], { dynamic: 'accounts', required: true }), select('group_id', GrupizoI18n.t('automations.editor.schema.grupo'), [], { dynamic: 'groups', required: true, allowExpression: true }), ...messageFields],
  'whatsapp.send_community': [select('account_id', GrupizoI18n.t('automations.editor.schema.conexao'), [], { dynamic: 'accounts', required: true }), select('community_id', GrupizoI18n.t('automations.editor.schema.comunidade'), [], { dynamic: 'communities', required: true, allowExpression: true }), ...messageFields]
};
