import { text, textarea, select, details, timezoneChoices } from './shared.js?v=7';

// Configurações Google ficam separadas dos demais domínios para que Sheets e
// Calendar possam evoluir sem espalhar regras pelo editor.
export const googleSchemas = {
  'google.sheets_add_row': [
    { type: 'google-auth', label: GrupizoI18n.t('automations.editor.schema.conexao_google') },
    select('connection_id', GrupizoI18n.t('automations.editor.schema.conexao_google'), [], { dynamic: 'google_connections', required: true }),
    text('spreadsheet_id', GrupizoI18n.t('automations.editor.schema.planilha'), { placeholder: GrupizoI18n.t('automations.editor.schema.id_da_planilha'), required: true }),
    text('range', GrupizoI18n.t('automations.editor.schema.aba'), { placeholder: GrupizoI18n.t('automations.editor.schema.leads'), required: true }),
    select('mapping_mode', GrupizoI18n.t('automations.editor.schema.mapeamento'), [['manual', GrupizoI18n.t('automations.editor.ui.manual')]], { defaultValue: 'manual', required: true }),
    { type: 'field-list', key: 'column_mapping', label: GrupizoI18n.t('automations.editor.schema.colunas'), required: true }
  ],
  'google.calendar_create_event': [
    { type: 'google-auth', label: GrupizoI18n.t('automations.editor.schema.conexao_google') },
    select('connection_id', GrupizoI18n.t('automations.editor.schema.conexao_google'), [], { dynamic: 'google_connections', required: true }),
    text('calendar_id', GrupizoI18n.t('automations.editor.schema.calendario'), { defaultValue: 'primary', required: true }),
    text('summary', GrupizoI18n.t('automations.editor.schema.titulo'), { required: true }),
    { type: 'datetime-local', key: 'start', label: GrupizoI18n.t('automations.editor.schema.inicio'), required: true, allowExpression: true },
    { type: 'datetime-local', key: 'end', label: GrupizoI18n.t('automations.editor.schema.fim'), required: true, allowExpression: true },
    select('timezone', GrupizoI18n.t('automations.editor.schema.fuso_horario'), timezoneChoices, { defaultValue: 'America/Sao_Paulo' }),
    details(GrupizoI18n.t('automations.editor.schema.opcoes'), [textarea('description', GrupizoI18n.t('automations.editor.schema.descricao')), text('location', GrupizoI18n.t('automations.editor.schema.local')), textarea('attendees', GrupizoI18n.t('automations.editor.schema.participantes')), select('notification', GrupizoI18n.t('automations.editor.schema.notificacao'), [['default', GrupizoI18n.t('automations.editor.schema.padrao_do_calendario')], ['none', GrupizoI18n.t('automations.editor.schema.sem_notificacao')]], { defaultValue: 'default' })])
  ]
};
