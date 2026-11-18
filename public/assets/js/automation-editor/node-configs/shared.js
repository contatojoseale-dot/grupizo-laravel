export const comparisonChoices = [
  ['equals', GrupizoI18n.t('automations.editor.schema.e_igual_a')], ['not_equals', GrupizoI18n.t('automations.editor.schema.e_diferente_de')], ['contains', GrupizoI18n.t('automations.editor.schema.contem')], ['not_contains', GrupizoI18n.t('automations.editor.schema.nao_contem')],
  ['starts_with', GrupizoI18n.t('automations.editor.schema.comeca_com')], ['ends_with', GrupizoI18n.t('automations.editor.schema.termina_com')], ['greater', GrupizoI18n.t('automations.editor.schema.e_maior_que')], ['less', GrupizoI18n.t('automations.editor.schema.e_menor_que')],
  ['greater_or_equal', GrupizoI18n.t('automations.editor.schema.e_maior_ou_igual')], ['less_or_equal', GrupizoI18n.t('automations.editor.schema.e_menor_ou_igual')], ['exists', GrupizoI18n.t('automations.editor.schema.existe')],
  ['not_exists', GrupizoI18n.t('automations.editor.schema.nao_existe')], ['empty', GrupizoI18n.t('automations.editor.schema.esta_vazio')], ['not_empty', GrupizoI18n.t('automations.editor.schema.nao_esta_vazio')], ['true', GrupizoI18n.t('automations.editor.schema.e_verdadeiro')], ['false', GrupizoI18n.t('automations.editor.schema.e_falso')]
];

export const timezoneChoices = [
  ['America/Sao_Paulo', GrupizoI18n.t('automations.editor.schema.brasilia')], ['America/Manaus', GrupizoI18n.t('automations.editor.schema.manaus')], ['America/Recife', GrupizoI18n.t('automations.editor.schema.recife')],
  ['America/Fortaleza', GrupizoI18n.t('automations.editor.schema.fortaleza')], ['America/Rio_Branco', GrupizoI18n.t('automations.editor.schema.rio_branco')], ['UTC', GrupizoI18n.t('automations.editor.schema.utc')]
];

export const text = (key, label, options = {}) => ({ type: 'text', key, label, allowExpression: true, acceptedExpressionTypes: ['string', 'number', 'boolean', 'null'], ...options });
export const textarea = (key, label, options = {}) => ({ type: 'textarea', key, label, allowExpression: true, allowMixedContent: true, acceptedExpressionTypes: ['string', 'number', 'boolean', 'object', 'array', 'null'], ...options });
export const number = (key, label, options = {}) => ({ type: 'number', key, label, allowExpression: true, acceptedExpressionTypes: ['number', 'string'], ...options });
export const select = (key, label, choices, options = {}) => ({ type: 'select', key, label, choices, ...options });
export const checkbox = (key, label, options = {}) => ({ type: 'checkbox', key, label, ...options });
export const datetime = (key, label, options = {}) => ({ type: 'datetime-local', key, label, allowExpression: true, acceptedExpressionTypes: ['string', 'number'], ...options });
export const details = (label, fields, options = {}) => ({ type: 'details', label, fields, ...options });
