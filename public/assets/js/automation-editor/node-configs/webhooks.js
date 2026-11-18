import { text, textarea, number, select } from './shared.js?v=6';

/** Formulários dos nodes que encerram uma requisição webhook recebida. */
export const webhookSchemas = {
  'webhook.respond': [
    number('status_code', GrupizoI18n.t('automations.editor.schema.codigo_http'), { min: 200, max: 599, defaultValue: 200, hint: GrupizoI18n.t('automations.editor.schema.ex_200_201_400_ou_404') }),
    select('content_type', GrupizoI18n.t('automations.editor.schema.tipo_de_conteudo'), [
      ['application/json', GrupizoI18n.t('automations.editor.ui.json')],
      ['text/plain', GrupizoI18n.t('automations.editor.schema.texto_simples')]
    ], { defaultValue: 'application/json' }),
    textarea('body', GrupizoI18n.t('automations.editor.schema.corpo_da_resposta'), { placeholder: GrupizoI18n.t('automations.editor.schema.ok_true_id_event_body_id'), maxLength: 32000 }),
    { type: 'key-value', key: 'headers', label: GrupizoI18n.t('automations.editor.schema.cabecalho_opcional') }
  ]
};
