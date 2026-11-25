import { apiRequest } from './api.js?v=1';
import { schemaFor } from './node-configs/index.js?v=10';
import { comparisonChoices } from './node-configs/shared.js?v=7';
import { OutputPanel, parseOutputItems } from './output-panel.js?v=3';
import { ExpressionField, expressionToText, parseExpressionText } from './expression-field.js?v=4';
import { applyNodeAccent, nodeIconSvg } from './icons.js?v=9';

const eventTokens = ['{{event.participant_phone}}', '{{event.participant_name}}', '{{event.community_id}}', '{{contact.id}}', '{{contact.name}}', '{{contact.phone}}'];

export class NodeInspector {
  constructor(root, state, catalog, options = {}) {
    this.root = root; this.state = state; this.catalog = catalog; this.accounts = options.accounts || []; this.googleConnections = options.googleConnections || []; this.tags = options.tags || []; this.groups = options.groups || []; this.communities = options.communities || []; this.campaigns = options.campaigns || []; this.meta = options.meta || {}; this.nodeLogs = options.nodeLogs || []; this.runNode = options.runNode || null;
    this.nodeId = null; this.activeInput = null; this.activeField = null; this.inputMode = 'schema'; this.inputQuery = ''; this.webhookPollTimer = null; this.previousFocus = null; this.keyHandler = (event) => this.onKeydown(event);
    root.querySelectorAll('[data-inspector-close]').forEach((button) => button.addEventListener('click', () => this.close()));
    root.querySelectorAll('[data-inspector-run]').forEach((button) => button.addEventListener('click', () => this.testNode()));
    root.querySelector('[data-inspector-run-previous]')?.addEventListener('click', () => this.testPreviousNodes());
    root.querySelectorAll('[data-node-config-tab]').forEach((button) => button.addEventListener('click', () => this.activateTab(button.dataset.nodeConfigTab)));
    root.querySelectorAll('[data-node-mobile-panel]').forEach((button) => button.addEventListener('click', () => this.activateMobilePanel(button.dataset.nodeMobilePanel)));
    root.querySelectorAll('[data-node-input-mode]').forEach((button) => button.addEventListener('click', () => { this.inputMode = button.dataset.nodeInputMode || 'schema'; root.querySelectorAll('[data-node-input-mode]').forEach((item) => item.classList.toggle('is-active', item === button)); this.renderInputData(); }));
    root.querySelector('[data-node-input-search]')?.addEventListener('input', (event) => { this.inputQuery = String(event.target.value || ''); this.renderInputData(); });
    root.querySelector('[data-variable-close]')?.addEventListener('click', () => this.closeVariablePicker());
    root.querySelector('[data-variable-search]')?.addEventListener('input', (event) => this.filterVariables(event.target.value));
    state.subscribe((reason) => { if (this.nodeId && !state.getNode(this.nodeId)) this.close(); if (this.nodeId && ['undo', 'redo', 'remove'].includes(reason)) this.render(); });
  }

  open(nodeId) {
    if (!this.state.getNode(nodeId)) return;
    this.previousFocus = document.activeElement; this.nodeId = nodeId; this.inputMode = 'schema'; this.inputQuery = ''; this.root.hidden = false; document.body.classList.add('has-node-editor');
    const inputSearch = this.root.querySelector('[data-node-input-search]'); if (inputSearch) inputSearch.value = '';
    this.root.querySelectorAll('[data-node-input-mode]').forEach((button) => button.classList.toggle('is-active', button.dataset.nodeInputMode === 'schema'));
    document.addEventListener('keydown', this.keyHandler, true); this.activateTab('parameters'); this.activateMobilePanel('parameters'); this.render();
    requestAnimationFrame(() => this.root.querySelector('[data-inspector-close]')?.focus());
  }
  close() {
    this.closeVariablePicker();
    this.root.hidden = true; document.body.classList.remove('has-node-editor'); document.removeEventListener('keydown', this.keyHandler, true);
    const focus = this.previousFocus; this.previousFocus = null; this.nodeId = null; this.activeInput = null; this.activeField = null;
    if (focus instanceof HTMLElement && document.contains(focus)) focus.focus();
  }

  // Mantém a mesma referência usada pelos campos de expressão já montados.
  // Isso permite atualizar INPUT/OUTPUT ao vivo sem reconstruir o formulário.
  setNodeLogs(logs = [], render = true) {
    this.nodeLogs.splice(0, this.nodeLogs.length, ...(Array.isArray(logs) ? logs : []));
    if (render && this.nodeId) { this.renderVariables(); this.renderLog(this.nodeId); }
  }

  activateTab(tab) {
    this.root.querySelectorAll('[data-node-config-tab]').forEach((button) => button.classList.toggle('is-active', button.dataset.nodeConfigTab === tab));
    this.root.querySelectorAll('[data-node-config-view]').forEach((view) => { view.hidden = view.dataset.nodeConfigView !== tab; });
  }

  activateMobilePanel(panel) {
    const modal = this.root.querySelector('.node-editor-modal');
    if (modal) modal.dataset.mobilePanel = panel;
    this.root.querySelectorAll('[data-node-mobile-panel]').forEach((button) => button.classList.toggle('is-active', button.dataset.nodeMobilePanel === panel));
  }

  onKeydown(event) {
    if (this.root.hidden) return;
    if (event.key === 'Escape') { event.preventDefault(); event.stopPropagation(); this.close(); return; }
    if (event.key !== 'Tab') return;
    const focusable = [...this.root.querySelectorAll('button:not([disabled]),input:not([disabled]):not([hidden]),textarea:not([disabled]):not([hidden]),select:not([disabled]),[tabindex="0"]')].filter((item) => item instanceof HTMLElement && item.offsetParent !== null);
    if (!focusable.length) return;
    const first = focusable[0], last = focusable.at(-1);
    if (event.shiftKey && document.activeElement === first) { event.preventDefault(); last.focus(); }
    else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first.focus(); }
  }

  async testNode() {
    if (!this.nodeId || typeof this.runNode !== 'function') return;
    const node = this.state.getNode(this.nodeId); if (!node) return;
    const schema = this.flattenSchema(schemaFor(node.type));
    const missing = schema.filter((field) => field.required && this.isVisible(field, node) && this.isMissingRequired(field, node));
    if (missing.length) {
      const label = missing[0].label || GrupizoI18n.t('automations.editor.js.obrigatorio');
      this.renderRuntimeError(GrupizoI18n.t('automations.editor.dynamic.required_before_test', { label }), { type: 'VALIDATION_ERROR', field: missing[0].key });
      this.root.querySelector(`[data-field-key="${CSS.escape(String(missing[0].key || ''))}"] input, [data-field-key="${CSS.escape(String(missing[0].key || ''))}"] select, [data-field-key="${CSS.escape(String(missing[0].key || ''))}"] textarea`)?.focus();
      return;
    }
    const dangerous = new Set(['whatsapp.send', 'whatsapp.send_group', 'whatsapp.send_community', 'webhook.send', 'http.request', 'google.sheets_add_row', 'google.calendar_create_event']);
    if (dangerous.has(node.type) && !window.confirm(GrupizoI18n.t('automations.editor.js.este_teste_pode_executar_uma_acao_externa_real_deseja_contin'))) return;
    const buttons = [...this.root.querySelectorAll('[data-inspector-run]')]; buttons.forEach((button) => { button.disabled = true; button.classList.remove('is-error'); button.dataset.running = 'true'; button.textContent = GrupizoI18n.t('automations.editor.js.executando'); });
    try {
      const result = await this.runNode(this.nodeId);
      if (result?.log) this.nodeLogs.push(result.log);
      this.renderLog(this.nodeId);
    } catch (error) {
      const details = error?.details || null; this.renderRuntimeError(error instanceof Error ? error.message : GrupizoI18n.t('automations.editor.js.nao_foi_possivel_executar_este_node'), details);
      buttons.forEach((button) => { button.classList.add('is-error'); button.textContent = GrupizoI18n.t('automations.editor.js.erro_2'); });
    } finally { buttons.forEach((button) => { button.disabled = false; delete button.dataset.running; if (!button.classList.contains('is-error')) button.innerHTML = '<span aria-hidden="true">▷</span> '; button.append(document.createTextNode(GrupizoI18n.t('automations.editor.ui.testar_etapa'))); }); }
  }

  async testPreviousNodes() {
    if (!this.nodeId || typeof this.runNode !== 'function') return;
    const incoming = this.state.edges.find((edge) => edge.target === this.nodeId); const previous = incoming ? this.state.getNode(incoming.source) : null;
    if (!previous) return;
    const button = this.root.querySelector('[data-inspector-run-previous]'); button.disabled = true; button.textContent = GrupizoI18n.t('automations.editor.js.executando');
    try { const result = await this.runNode(previous.id); if (result?.logs) this.nodeLogs.push(...result.logs); else if (result?.log) this.nodeLogs.push(result.log); this.renderVariables(); this.renderLog(this.nodeId); }
    catch (error) { this.renderRuntimeError(error instanceof Error ? error.message : GrupizoI18n.t('automations.editor.js.nao_foi_possivel_executar_as_etapas_anteriores'), error?.details || null); }
    finally { button.disabled = false; button.textContent = GrupizoI18n.t('automations.editor.ui.executar_etapas_anteriores'); }
  }

  field(label, control, hint = '', field = {}) {
    const wrapper = document.createElement('label'); wrapper.className = 'graph-field'; if (field.key) wrapper.dataset.fieldKey = field.key; const title = document.createElement('span'); title.textContent = `${label}${field.required ? ' *' : ''}`;
    const shell = document.createElement('div'); shell.className = 'graph-field-control'; shell.append(control);
    if (control instanceof HTMLInputElement || control instanceof HTMLTextAreaElement || (control instanceof HTMLSelectElement && field.allowExpression === true)) {
      const fx = document.createElement('button'); fx.type = 'button'; fx.textContent = 'ƒx'; fx.title = GrupizoI18n.t('automations.editor.js.inserir_variavel'); fx.addEventListener('click', (event) => { event.preventDefault(); this.activeInput = control; this.activeField = field; this.root.querySelector('[data-variable-panel]')?.scrollIntoView({ behavior: 'smooth', block: 'nearest' }); }); shell.append(fx);
      fx.addEventListener('click', () => this.openVariablePicker());
      this.enableTokenInput(control, field);
      if (field.allowExpression === true && !(control instanceof HTMLSelectElement)) {
        const expression = new ExpressionField({
          control,
          state: this.state,
          nodeLogs: this.nodeLogs,
          field,
          onActivate: () => { this.activeInput = control; this.activeField = field; },
          onDrop: (selection) => this.insertSelection(selection, control, field),
        });
        control.__grupizoExpressionField = expression; expression.mount(shell);
      }
    }
    wrapper.append(title, shell); if (hint) { const small = document.createElement('small'); small.textContent = hint; wrapper.append(small); } return wrapper;
  }

  choices(field, node = null) {
    if (field.dynamic === 'accounts') return [['', GrupizoI18n.t('automations.editor.js.primeiro_numero_conectado')], ...this.accounts.map((account) => [String(account.id), `${account.name}${account.status === 'connected' ? GrupizoI18n.t('automations.editor.js.online') : GrupizoI18n.t('automations.editor.js.offline')}`, account.status !== 'connected'])];
    if (field.dynamic === 'google_connections') return this.googleConnections.length
      ? [['', GrupizoI18n.t('automations.editor.js.conta_google_conectada')], ...this.googleConnections.map((connection) => [String(connection.id), connection.email])]
      : [['', GrupizoI18n.t('automations.editor.js.conecte_uma_conta_google'), true]];
    if (field.dynamic === 'tags') return [['', GrupizoI18n.t('automations.editor.js.selecione_uma_tag')], ...this.tags.map((tag) => [String(tag.name), String(tag.name)])];
    if (field.dynamic === 'groups') return [['', GrupizoI18n.t('automations.editor.js.selecione_um_grupo')], ...this.groups.map((group) => [String(group.id), String(group.name)])];
    if (field.dynamic === 'communities') return [['', GrupizoI18n.t('automations.editor.js.selecione_uma_comunidade')], ...this.communities.map((community) => [String(community.id), String(community.name)])];
    if (field.dynamic === 'targets') return [['', GrupizoI18n.t('automations.editor.js.selecione')], ...this.communities.map((community) => [String(community.id), GrupizoI18n.t('automations.editor.dynamic.community_named', { name: community.name })]), ...this.groups.map((group) => [String(group.id), GrupizoI18n.t('automations.editor.dynamic.group_named', { name: group.name })])];
    if (field.dynamic === 'campaigns') {
      const accountId = Number(node?.config?.account_id || 0);
      const available = accountId > 0 ? this.campaigns.filter((campaign) => Number(campaign.accountId) === accountId) : this.campaigns;
      return available.length
        ? [['', GrupizoI18n.t('automations.editor.js.selecione_uma_campanha')], ...available.map((campaign) => [String(campaign.id), String(campaign.name)])]
        : [['', accountId > 0 ? GrupizoI18n.t('automations.editor.js.nenhuma_campanha_para_esta_conexao') : GrupizoI18n.t('automations.editor.js.nenhuma_campanha_disponivel'), true]];
    }
    return field.choices || [];
  }

  webhookPanel() {
    const panel = document.createElement('section'); panel.className = 'graph-webhook-panel';
    const intro = document.createElement('p'); intro.textContent = GrupizoI18n.t('automations.editor.js.teste_o_rascunho_antes_de_publicar_em_producao_somente_a_ver'); panel.append(intro);
    const urlRow = (label, value, tone = '') => {
      const row = document.createElement('div'); row.className = `graph-webhook-url ${tone}`.trim();
      const copy = document.createElement('span'); const title = document.createElement('strong'); title.textContent = label;
      const input = document.createElement('input'); input.type = 'text'; input.readOnly = true; input.value = value || '';
      const button = document.createElement('button'); button.type = 'button'; button.textContent = GrupizoI18n.t('automations.editor.js.copiar'); button.addEventListener('click', async () => { try { await navigator.clipboard.writeText(input.value); button.textContent = GrupizoI18n.t('automations.editor.js.copiado'); setTimeout(() => { button.textContent = GrupizoI18n.t('automations.editor.js.copiar'); }, 900); } catch {} });
      copy.append(title, input); row.append(copy, button); return row;
    };
    panel.append(urlRow(GrupizoI18n.t('automations.editor.js.url_de_teste'), this.meta.testWebhookUrl, 'is-test'));
    const controls = document.createElement('div'); controls.className = 'graph-webhook-listen';
    const status = document.createElement('span'); status.textContent = GrupizoI18n.t('automations.editor.js.clique_para_escutar_um_evento_por_120_segundos');
    const button = document.createElement('button'); button.type = 'button'; button.textContent = GrupizoI18n.t('automations.editor.js.escutar_evento_de_teste');
    button.addEventListener('click', () => this.startWebhookListening(button, status)); controls.append(status, button); panel.append(controls);
    panel.append(urlRow(GrupizoI18n.t('automations.editor.js.url_de_producao'), this.meta.productionWebhookUrl || this.meta.webhookUrl, 'is-production'));
    this.restoreWebhookListening(button, status);
    return panel;
  }

  async startWebhookListening(button, status) {
    button.disabled = true; button.textContent = GrupizoI18n.t('automations.editor.js.preparando');
    try {
      const result = await apiRequest('/api/automation-webhook-test.php', { automation_id: this.meta.automationId, action: 'listen', csrf_token: this.meta.csrfToken }, GrupizoI18n.t('automations.editor.js.nao_foi_possivel_abrir_a_escuta'));
      this.monitorWebhookListening(result, button, status);
    } catch (error) { button.disabled = false; button.textContent = GrupizoI18n.t('automations.editor.js.escutar_evento_de_teste'); status.textContent = error instanceof Error ? error.message : GrupizoI18n.t('automations.editor.js.nao_foi_possivel_abrir_a_escuta'); status.className = 'is-error'; }
  }

  async restoreWebhookListening(button, status) {
    try {
      const result = await window.GrupizoFeedback.json(`/api/automation-webhook-test.php?automation_id=${encodeURIComponent(this.meta.automationId)}`, { timeout: 8000 });
      if (result?.ok === true && (result.active || result.execution_id)) this.monitorWebhookListening(result, button, status);
    } catch {
      // Só retoma uma escuta já em andamento: se a consulta falhar, o botão fica no estado inicial e a pessoa inicia de novo.
    }
  }

  monitorWebhookListening(initial, button, status) {
    clearInterval(this.webhookPollTimer);
    const deadline = initial.listening_until ? new Date(String(initial.listening_until).replace(' ', 'T') + 'Z').getTime() : Date.now();
    button.disabled = true; button.textContent = GrupizoI18n.t('automations.editor.js.escutando'); status.className = 'is-listening';
    let inFlight = false;
    const tick = async () => {
      // Uma consulta por vez: com o servidor lento, o intervalo de 1 s não empilha requisições.
      if (inFlight) return;
      inFlight = true;
      const seconds = Math.max(0, Math.ceil((deadline - Date.now()) / 1000)); status.textContent = GrupizoI18n.t('automations.editor.dynamic.listening_seconds', { seconds });
      let result = null;
      let failed = false;
      try {
        result = await window.GrupizoFeedback.json(`/api/automation-webhook-test.php?automation_id=${encodeURIComponent(this.meta.automationId)}`, { timeout: 5000 });
      } catch (error) {
        failed = !(error instanceof window.GrupizoFeedback.RequestError) || error.kind !== 'http';
        if (failed) status.textContent = window.GrupizoFeedback.messageFor(error);
      } finally {
        inFlight = false;
      }
      if (failed && seconds > 0) return;
      if (result?.execution_id) {
        clearInterval(this.webhookPollTimer); status.textContent = GrupizoI18n.t('automations.editor.js.evento_recebido_abrindo_a_execucao'); status.className = 'is-received';
        const url = new URL(window.location.href); url.searchParams.set('tab', 'executions'); url.searchParams.set('execution', result.execution_id); window.location.assign(url.toString()); return;
      }
      if (result?.active !== true || seconds <= 0) {
        clearInterval(this.webhookPollTimer); button.disabled = false; button.textContent = GrupizoI18n.t('automations.editor.js.escutar_novamente'); status.textContent = GrupizoI18n.t('automations.editor.js.a_escuta_expirou_nenhum_evento_foi_recebido'); status.className = ''; return;
      }
    };
    tick(); this.webhookPollTimer = setInterval(tick, 1000);
  }

  control(node, field) {
    if (!this.isVisible(field, node)) { const hidden = document.createElement('span'); hidden.hidden = true; return hidden; }
    if (field.type === 'details') {
      const details = document.createElement('details'); details.className = 'node-config-details'; if (field.open) details.open = true;
      const summary = document.createElement('summary'); summary.textContent = field.label || GrupizoI18n.t('automations.editor.schema.opcoes'); const body = document.createElement('div'); body.className = 'node-config-details-body';
      (field.fields || []).forEach((child) => { if (this.isVisible(child, node)) body.append(this.control(node, child)); }); details.append(summary, body); return details;
    }
    if (field.type === 'checkbox') return this.checkboxControl(node, field);
    if (field.type === 'weekdays') return this.weekdaysControl(node, field);
    if (field.type === 'conditions') return this.conditions(node, field);
    if (field.type === 'field-list') return this.fieldList(node, field);
    if (field.type === 'tag-list') return this.tagList(node, field);
    if (field.type === 'google-auth') {
      const panel = document.createElement('section'); panel.className = `graph-google-auth${this.googleConnections.length ? ' is-connected' : ''}`;
      const icon = document.createElement('i'); icon.textContent = 'G';
      const copy = document.createElement('span'); const title = document.createElement('strong');
      title.textContent = this.googleConnections.length ? GrupizoI18n.t('automations.editor.js.google_conectado') : GrupizoI18n.t('automations.editor.js.conecte_sua_conta_google');
      const detail = document.createElement('small'); detail.textContent = this.googleConnections.length
        ? this.googleConnections.map((connection) => connection.email).join(', ')
        : (this.meta.googleConfigured ? GrupizoI18n.t('automations.editor.js.autorize_sheets_e_calendar_para_executar_este_node') : GrupizoI18n.t('automations.editor.js.defina_as_credenciais_oauth_do_google_no_servidor'));
      copy.append(title, detail); panel.append(icon, copy);
      if (this.meta.googleConfigured) { const link = document.createElement('a'); link.href = this.meta.googleConnectUrl || '#'; link.textContent = this.googleConnections.length ? GrupizoI18n.t('automations.editor.js.reconectar') : GrupizoI18n.t('automations.editor.js.conectar'); panel.append(link); }
      return panel;
    }
    if (field.type === 'webhook-url') { const input = document.createElement('input'); input.type = 'text'; input.readOnly = true; input.value = this.meta.webhookUrl || ''; return this.field(field.label, input, GrupizoI18n.t('automations.editor.js.use_x_idempotency_key_nas_tentativas_de_producao')); }
    if (field.type === 'webhook-panel') return this.webhookPanel();
    if (field.type === 'switch-cases') return this.switchCases(node, field);
    if (field.type === 'key-value') return this.keyValue(node, field);
    const control = field.type === 'textarea' ? document.createElement('textarea') : field.type === 'select' ? document.createElement('select') : document.createElement('input');
    if (control instanceof HTMLInputElement) { control.type = field.type === 'datetime-local' ? 'datetime-local' : 'text'; if (field.type === 'number') control.inputMode = 'decimal'; }
    if (control instanceof HTMLSelectElement) this.choices(field, node).forEach(([value, label, disabled = false]) => { const option = document.createElement('option'); option.value = String(value); option.textContent = label; option.disabled = disabled; control.append(option); });
    const current = node.config?.[field.key] ?? field.defaultValue ?? '';
    const currentText = field.allowExpression === true ? expressionToText(current) : String(current); if (control instanceof HTMLSelectElement && currentText && ![...control.options].some((option) => option.value === currentText)) { const dynamic = document.createElement('option'); dynamic.value = currentText; dynamic.textContent = currentText; control.append(dynamic); } control.value = currentText; if (field.placeholder) control.placeholder = field.placeholder; if (field.maxLength) control.maxLength = field.maxLength; if (field.required) control.required = true; if (field.sensitive && control instanceof HTMLInputElement) control.type = 'password';
    if (field.min !== undefined) control.min = String(field.min); if (field.max !== undefined) control.max = String(field.max);
    const update = () => { const raw = control.value; const parsed = field.allowExpression === true ? parseExpressionText(raw) : raw; const value = field.type === 'number' && typeof parsed === 'string' ? Number(parsed || 0) : parsed; this.state.updateConfig(node.id, field.key, value); if (field.key === 'account_id' && node.config?.campaign_id) { const campaign = this.campaigns.find((item) => String(item.id) === String(node.config.campaign_id)); if (campaign && String(campaign.accountId) !== String(value)) this.state.updateConfig(node.id, 'campaign_id', ''); } if (control instanceof HTMLSelectElement) this.render(); };
    control.addEventListener(control instanceof HTMLSelectElement ? 'change' : 'input', update);
    return this.field(field.label, control, field.hint || '', field);
  }

  checkboxControl(node, field) {
    const label = document.createElement('label'); label.className = 'node-compact-check'; if (field.key) label.dataset.fieldKey = field.key;
    const input = document.createElement('input'); input.type = 'checkbox'; input.checked = Boolean(node.config?.[field.key] ?? field.defaultValue ?? false);
    const copy = document.createElement('span'); copy.textContent = `${field.label}${field.required ? ' *' : ''}`; label.append(input, copy);
    input.addEventListener('change', () => { this.state.updateConfig(node.id, field.key, input.checked); this.render(); }); return label;
  }

  weekdaysControl(node, field) {
    const wrapper = document.createElement('fieldset'); wrapper.className = 'node-weekdays'; const legend = document.createElement('legend'); legend.textContent = `${field.label}${field.required ? ' *' : ''}`; wrapper.append(legend);
    const selected = new Set(Array.isArray(node.config?.[field.key]) ? node.config[field.key] : [1]);
    [[GrupizoI18n.t('automations.editor.js.seg'),1],[GrupizoI18n.t('automations.editor.js.ter'),2],[GrupizoI18n.t('automations.editor.js.qua'),3],[GrupizoI18n.t('automations.editor.js.qui'),4],[GrupizoI18n.t('automations.editor.js.sex'),5],[GrupizoI18n.t('automations.editor.js.sab'),6],[GrupizoI18n.t('automations.editor.js.dom'),0]].forEach(([label, value]) => { const item = document.createElement('label'); const input = document.createElement('input'); input.type = 'checkbox'; input.checked = selected.has(value); input.addEventListener('change', () => { input.checked ? selected.add(value) : selected.delete(value); this.state.updateConfig(node.id, field.key, [...selected]); }); item.append(input, document.createTextNode(label)); wrapper.append(item); }); return wrapper;
  }

  tagList(node, field) {
    const input = document.createElement('input'); input.type = 'text'; input.placeholder = GrupizoI18n.t('automations.editor.js.lead_cliente_vip'); input.value = Array.isArray(node.config?.[field.key]) ? node.config[field.key].join(', ') : '';
    input.addEventListener('input', () => this.state.updateConfig(node.id, field.key, input.value.split(',').map((value) => value.trim()).filter(Boolean).slice(0, 20)));
    return this.field(field.label, input, GrupizoI18n.t('automations.editor.js.separe_as_tags_por_virgula'), { ...field, allowExpression: false });
  }

  fieldList(node, field) {
    const wrapper = document.createElement('section'); wrapper.className = 'node-repeat-field'; const heading = document.createElement('header'); const title = document.createElement('strong'); title.textContent = field.label || GrupizoI18n.t('automations.editor.schema.campos'); const add = document.createElement('button'); add.type = 'button'; add.textContent = GrupizoI18n.t('automations.editor.js.adicionar_campo'); heading.append(title, add); wrapper.append(heading);
    const values = Array.isArray(node.config?.[field.key]) ? node.config[field.key] : Object.entries(node.config?.[field.key] || {}).map(([name, value]) => ({ name, value, valueType: 'auto' }));
    const rows = values.length ? values : [{ name: '', value: '', valueType: 'auto' }];
    const persist = () => this.state.updateConfig(node.id, field.key, rows.filter((row) => row.name.trim()).map((row) => ({ name: row.name.trim(), value: parseExpressionText(expressionToText(row.value)), valueType: row.valueType || 'auto' })));
    rows.forEach((item, index) => { const row = document.createElement('div'); row.className = 'node-repeat-row'; const name = document.createElement('input'); name.placeholder = GrupizoI18n.t('automations.editor.schema.nome'); name.value = item.name || ''; const value = document.createElement('input'); value.placeholder = GrupizoI18n.t('automations.editor.ui.valor'); value.value = expressionToText(item.value ?? ''); const type = document.createElement('select'); [['auto',GrupizoI18n.t('automations.editor.js.auto')],['string',GrupizoI18n.t('automations.editor.catalog.data_format_text.label')],['number',GrupizoI18n.t('automations.editor.catalog.data_format_number.label')],['boolean',GrupizoI18n.t('automations.editor.js.boolean')],['object',GrupizoI18n.t('automations.editor.js.object')],['array',GrupizoI18n.t('automations.editor.js.array')]].forEach(([key,label]) => { const option=document.createElement('option'); option.value=key; option.textContent=label; type.append(option); }); type.value=item.valueType||'auto'; const remove=document.createElement('button'); remove.type='button'; remove.textContent='×'; [name,value,type].forEach((control) => control.addEventListener('input', () => { item.name=name.value; item.value=value.value; item.valueType=type.value; persist(); })); remove.addEventListener('click', () => { rows.splice(index,1); this.state.updateConfig(node.id,field.key,rows); this.render(); }); row.append(name,value,type,remove); wrapper.append(row); this.enableTokenInput(value,{allowExpression:true}); });
    add.addEventListener('click', () => { rows.push({ name:'', value:'', valueType:'auto' }); this.state.updateConfig(node.id,field.key,rows); this.render(); }); return wrapper;
  }

  conditions(node, field) {
    const wrapper = document.createElement('section'); wrapper.className = 'node-repeat-field'; const heading = document.createElement('header'); const title = document.createElement('strong'); title.textContent = field.label || GrupizoI18n.t('automations.editor.schema.condicoes'); const add = document.createElement('button'); add.type = 'button'; add.textContent = GrupizoI18n.t('automations.editor.js.adicionar_condicao'); heading.append(title, add); wrapper.append(heading);
    const conditions = Array.isArray(node.config?.[field.key]) && node.config[field.key].length ? structuredClone(node.config[field.key]) : [{ left: '', operator: 'equals', right: '' }];
    conditions.forEach((condition,index) => { const row=document.createElement('div'); row.className='node-condition-row'; const left=document.createElement('input'); left.placeholder=GrupizoI18n.t('automations.editor.schema.valor_1'); left.value=expressionToText(condition.left??''); const operator=document.createElement('select'); comparisonChoices.forEach(([key,label])=>{const option=document.createElement('option');option.value=key;option.textContent=label;operator.append(option);}); operator.value=condition.operator||'equals'; const right=document.createElement('input'); right.placeholder=GrupizoI18n.t('automations.editor.schema.valor_2'); right.value=expressionToText(condition.right??''); const remove=document.createElement('button'); remove.type='button'; remove.textContent='×'; const persist=()=>{condition.left=parseExpressionText(left.value);condition.operator=operator.value;condition.right=parseExpressionText(right.value);this.state.updateConfig(node.id,field.key,conditions);}; left.addEventListener('input',persist);operator.addEventListener('change',persist);right.addEventListener('input',persist);remove.addEventListener('click',()=>{conditions.splice(index,1);this.state.updateConfig(node.id,field.key,conditions.length?conditions:[{left:'',operator:'equals',right:''}]);this.render();}); this.enableTokenInput(left,{allowExpression:true});this.enableTokenInput(right,{allowExpression:true});row.append(left,operator,right,remove);wrapper.append(row); });
    add.addEventListener('click',()=>{conditions.push({left:'',operator:'equals',right:''});this.state.updateConfig(node.id,field.key,conditions);this.render();}); return wrapper;
  }

  keyValue(node, field) {
    const wrapper = document.createElement('section'); wrapper.className = 'node-repeat-field'; const values = node.config?.[field.key] || {};
    const rows = Object.entries(values).map(([name, value]) => ({ name, value })); if (!rows.length) rows.push({ name: '', value: '' });
    const heading = document.createElement('header'); const title = document.createElement('strong'); title.textContent = field.label; const add = document.createElement('button'); add.type = 'button'; add.textContent = GrupizoI18n.t('automations.editor.js.adicionar'); heading.append(title, add); wrapper.append(heading);
    const persist = () => { const next = {}; rows.forEach((row) => { if (row.name.trim()) next[row.name.trim()] = parseExpressionText(expressionToText(row.value)); }); this.state.updateConfig(node.id, field.key, next); };
    rows.forEach((item, index) => { const row = document.createElement('div'); row.className = 'node-repeat-row is-key-value'; const key = document.createElement('input'); key.placeholder = GrupizoI18n.t('automations.editor.schema.nome'); key.value = item.name; const value = document.createElement('input'); value.placeholder = GrupizoI18n.t('automations.editor.js.valor_ou_variavel'); value.value = expressionToText(item.value); const remove = document.createElement('button'); remove.type = 'button'; remove.textContent = '×'; key.addEventListener('input', () => { item.name = key.value; persist(); }); value.addEventListener('input', () => { item.value = value.value; persist(); }); remove.addEventListener('click', () => { rows.splice(index, 1); persist(); this.render(); }); this.enableTokenInput(value, { allowExpression: true }); row.append(key, value, remove); wrapper.append(row); });
    add.addEventListener('click', () => { rows.push({ name: '', value: '' }); this.state.updateConfig(node.id, field.key, Object.fromEntries(rows.filter((row) => row.name.trim()).map((row) => [row.name.trim(), row.value]))); this.render(); }); return wrapper;
  }

  switchCases(node, field) {
    const wrapper = document.createElement('section'); wrapper.className = 'graph-complex-field'; const heading = document.createElement('h3'); heading.textContent = field.label; wrapper.append(heading);
    const cases = Array.isArray(node.config?.cases) && node.config.cases.length ? node.config.cases : [{ operator: 'equals', value: '', name: GrupizoI18n.t('automations.editor.dynamic.route', { number: 1 }) }];
    cases.slice(0, 5).forEach((item, index) => {
      const row = document.createElement('div'); row.className = 'graph-switch-row'; const label = document.createElement('strong'); label.textContent = GrupizoI18n.t('automations.editor.dynamic.route', { number: index + 1 });
      const operator = document.createElement('select'); comparisonChoices.slice(0, 10).forEach(([value, text]) => { const option = document.createElement('option'); option.value = value; option.textContent = text; operator.append(option); }); operator.value = item.operator || 'equals';
      const value = document.createElement('input'); value.value = expressionToText(item.value || ''); value.placeholder = GrupizoI18n.t('automations.editor.ui.valor');
      const routeName = document.createElement('input'); routeName.value = item.name || GrupizoI18n.t('automations.editor.dynamic.route', { number: index + 1 }); routeName.placeholder = GrupizoI18n.t('automations.editor.js.nome_da_saida');
      const valueShell = document.createElement('div'); valueShell.className = 'graph-field-control graph-switch-value'; valueShell.append(value);
      const expressionField = { allowExpression: true };
      this.enableTokenInput(value, expressionField);
      const expression = new ExpressionField({ control: value, state: this.state, nodeLogs: this.nodeLogs, field: expressionField, onActivate: () => { this.activeInput = value; this.activeField = expressionField; }, onDrop: (selection) => this.insertSelection(selection, value, expressionField) });
      value.__grupizoExpressionField = expression; expression.mount(valueShell);
      const remove = document.createElement('button'); remove.type = 'button'; remove.textContent = '×'; remove.disabled = cases.length === 1;
      const update = () => { const next = structuredClone(cases); next[index] = { operator: operator.value, value: parseExpressionText(value.value), name: routeName.value.trim() || GrupizoI18n.t('automations.editor.dynamic.route', { number: index + 1 }) }; this.state.updateConfig(node.id, 'cases', next); };
      operator.addEventListener('change', update); value.addEventListener('input', update); routeName.addEventListener('input', update); remove.addEventListener('click', () => { const next = cases.filter((_, caseIndex) => caseIndex !== index); this.state.updateConfig(node.id, 'cases', next); this.render(); }); row.append(label, valueShell, routeName, remove); wrapper.append(row);
    });
    const add = document.createElement('button'); add.type = 'button'; add.className = 'graph-add-case'; add.textContent = GrupizoI18n.t('automations.editor.js.adicionar_rota'); add.disabled = cases.length >= 5; add.addEventListener('click', () => { this.state.updateConfig(node.id, 'cases', [...cases, { operator: 'equals', value: '', name: GrupizoI18n.t('automations.editor.dynamic.route', { number: cases.length + 1 }) }]); this.render(); }); wrapper.append(add); return wrapper;
  }
  enableTokenInput(control, field = {}) { control.addEventListener('focus', () => { this.activeInput = control; this.activeField = field; }); control.addEventListener('dragover', (event) => { if (event.dataTransfer?.types.includes('text/plain')) { event.preventDefault(); control.classList.add('is-token-target'); } }); control.addEventListener('dragleave', () => control.classList.remove('is-token-target')); control.addEventListener('drop', (event) => { event.preventDefault(); control.classList.remove('is-token-target'); const token = event.dataTransfer?.getData('text/plain') || ''; if (token.startsWith('{{')) this.insertToken(control, token); }); }

  render() {
    const node = this.state.getNode(this.nodeId); if (!node) { this.close(); return; } const definition = this.catalog[node.type] || {};
    applyNodeAccent(this.root, node.type);
    this.root.querySelector('[data-inspector-title]').textContent = node.name || definition.label; this.root.querySelector('[data-inspector-subtitle]').textContent = definition.containerLabel || definition.container || GrupizoI18n.t('automations.editor.ui.grupizo');
    const icon = this.root.querySelector('[data-inspector-icon]'); if (icon) icon.innerHTML = nodeIconSvg(node.type);
    this.renderSettings(node);
    const fields = this.root.querySelector('[data-inspector-fields]'); fields.replaceChildren(); schemaFor(node.type).forEach((field) => { if (this.isVisible(field, node)) fields.append(this.control(node, field)); });
    if (!schemaFor(node.type).length) { const note = document.createElement('p'); note.className = 'graph-inspector-note'; note.textContent = definition.trigger ? GrupizoI18n.t('automations.editor.js.os_dados_deste_evento_ficam_disponiveis_para_as_proximas_eta') : GrupizoI18n.t('automations.editor.js.este_node_nao_exige_parametros_adicionais'); fields.append(note); }
    this.renderVariables(); this.renderLog(node.id);
  }

  updateSetting(node, key, value) { this.state.updateNode(node.id, { settings: { ...(node.settings || {}), [key]: value } }); }

  renderSettings(node) {
    const name = this.root.querySelector('[data-inspector-name]'); name.value = node.name || ''; name.oninput = () => { this.state.updateNode(node.id, { name: name.value }); this.root.querySelectorAll('.graph-expression-visual').forEach((item) => item.__refresh?.()); };
    const disabled = this.root.querySelector('[data-inspector-disabled]'); disabled.checked = node.disabled === true; disabled.onchange = () => this.state.updateNode(node.id, { disabled: disabled.checked });
    const retry = this.root.querySelector('[data-inspector-retry]'); const retryOptions = this.root.querySelector('[data-inspector-retry-options]'); retry.checked = node.settings?.retryOnFail === true; retryOptions.hidden = !retry.checked;
    retry.onchange = () => { this.updateSetting(node, 'retryOnFail', retry.checked); retryOptions.hidden = !retry.checked; };
    const continueOnError = this.root.querySelector('[data-inspector-continue]'); continueOnError.checked = node.settings?.continueOnError === true; continueOnError.onchange = () => this.updateSetting(node, 'continueOnError', continueOnError.checked);
    const attempts = this.root.querySelector('[data-inspector-retry-attempts]'); attempts.value = String(Math.max(2, Math.min(10, Number(node.settings?.maxAttempts || 3)))); attempts.oninput = () => this.updateSetting(node, 'maxAttempts', Math.max(2, Math.min(10, Number(attempts.value || 3))));
    const retryDelay = this.root.querySelector('[data-inspector-retry-delay]'); const retryUnit = this.root.querySelector('[data-inspector-retry-unit]'); const storedDelay = Math.max(1, Math.min(3600, Number(node.settings?.retryDelaySeconds || 2))); const delayUsesMinutes = storedDelay >= 60 && storedDelay % 60 === 0; retryUnit.value = delayUsesMinutes ? 'minutes' : 'seconds'; retryDelay.value = String(delayUsesMinutes ? storedDelay / 60 : storedDelay);
    const persistRetryDelay = () => { const multiplier = retryUnit.value === 'minutes' ? 60 : 1; this.updateSetting(node, 'retryDelaySeconds', Math.max(1, Math.min(3600, Number(retryDelay.value || 1) * multiplier))); };
    retryDelay.oninput = persistRetryDelay; retryUnit.onchange = persistRetryDelay;
    const timeout = this.root.querySelector('[data-inspector-timeout]'); const timeoutCustom = this.root.querySelector('[data-inspector-timeout-custom]'); const timeoutValue = this.root.querySelector('[data-inspector-timeout-value]'); const timeoutUnit = this.root.querySelector('[data-inspector-timeout-unit]'); const storedTimeout = node.settings?.timeout === null || node.settings?.timeout === undefined ? null : Math.max(1, Math.min(3600, Number(node.settings.timeout))); const presets = [5, 10, 30, 60]; timeout.value = storedTimeout === null ? '' : presets.includes(storedTimeout) ? String(storedTimeout) : 'custom'; timeoutCustom.hidden = timeout.value !== 'custom'; const timeoutUsesMinutes = storedTimeout !== null && storedTimeout >= 60 && storedTimeout % 60 === 0 && !presets.includes(storedTimeout); timeoutUnit.value = timeoutUsesMinutes ? 'minutes' : 'seconds'; timeoutValue.value = String(storedTimeout === null ? 15 : timeoutUsesMinutes ? storedTimeout / 60 : storedTimeout);
    const persistCustomTimeout = () => { const multiplier = timeoutUnit.value === 'minutes' ? 60 : 1; this.updateSetting(node, 'timeout', Math.max(1, Math.min(3600, Number(timeoutValue.value || 1) * multiplier))); };
    timeout.onchange = () => { timeoutCustom.hidden = timeout.value !== 'custom'; if (timeout.value === '') this.updateSetting(node, 'timeout', null); else if (timeout.value !== 'custom') this.updateSetting(node, 'timeout', Number(timeout.value)); else persistCustomTimeout(); };
    timeoutValue.oninput = persistCustomTimeout; timeoutUnit.onchange = persistCustomTimeout;
    const notes = this.root.querySelector('[data-inspector-notes]'); notes.value = node.settings?.notes || ''; notes.oninput = () => this.updateSetting(node, 'notes', notes.value);
  }

  isVisible(field, node) {
    const rule = field?.visibleWhen; if (!rule) return true; const value = node.config?.[rule.key];
    if (Object.prototype.hasOwnProperty.call(rule, 'equals')) return value === rule.equals;
    if (Array.isArray(rule.in)) return rule.in.includes(value);
    return true;
  }

  isEmptyValue(value) { if (value === null || value === undefined || value === '') return true; if (Array.isArray(value)) return value.length === 0; return false; }

  flattenSchema(fields) { return fields.flatMap((field) => field.type === 'details' ? [field, ...this.flattenSchema(field.fields || [])] : [field]); }

  isMissingRequired(field, node) {
    const value = node.config?.[field.key] ?? field.defaultValue;
    if (field.type === 'conditions') return !Array.isArray(value) || value.length === 0 || value.some((item) => !item || this.isEmptyValue(item.left));
    if (field.type === 'field-list') return !Array.isArray(value) || !value.some((item) => String(item?.name || '').trim() !== '');
    return this.isEmptyValue(value);
  }

  openVariablePicker() {
    const picker = this.root.querySelector('[data-variable-picker]'); if (!picker) return; picker.hidden = false;
    const search = picker.querySelector('[data-variable-search]'); if (search) { search.value = ''; this.filterVariables(''); }
    requestAnimationFrame(() => search?.focus());
  }

  closeVariablePicker() { const picker = this.root.querySelector('[data-variable-picker]'); if (picker) picker.hidden = true; }

  filterVariables(query) {
    const term = String(query || '').trim().toLocaleLowerCase('pt-BR');
    this.root.querySelectorAll('[data-variable-current] .output-tree-row,[data-variable-panel] .output-tree-row,[data-variable-panel] .output-panel').forEach((item) => {
      const text = String(item.textContent || '').toLocaleLowerCase('pt-BR'); item.hidden = Boolean(term) && !text.includes(term);
    });
  }

  renderVariables() {
    const panel = this.root.querySelector('[data-variable-panel]'); const current = this.root.querySelector('[data-variable-current]'); if (!panel || !current) return; panel.replaceChildren(); current.replaceChildren();
    const currentLog = [...this.nodeLogs].reverse().find((item) => item.node_id === this.nodeId); const currentItems = this.itemsFromLog(currentLog, 'input');
    if (currentItems.length) current.append(new OutputPanel({ nodeId: this.nodeId, nodeName: GrupizoI18n.t('automations.editor.js.input_atual'), items: currentItems, compact: true, showIdentity: false, onSelect: (selection) => { const path = selection.reference?.path || []; const jsonPath = path[0] === 'json' ? path.slice(1) : path; const suffix = jsonPath.map((part) => typeof part === 'number' ? `[${part}]` : `.${part}`).join(''); this.insertSelection({ ...selection, textual: `{{ $json${suffix} }}`, reference: null, label: GrupizoI18n.t('automations.editor.dynamic.input_path', { path: jsonPath.join('.') || 'json' }) }); } }).render());
    else { const empty = document.createElement('p'); empty.className = 'node-variable-empty'; empty.textContent = GrupizoI18n.t('automations.editor.ui.execute_as_etapas_anteriores_para_carregar_o_input'); current.append(empty); }
    const fallback = document.createElement('div'); fallback.className = 'node-variable-fallback';
    eventTokens.forEach((token) => fallback.append(this.tokenButton(token, GrupizoI18n.t('automations.editor.js.evento_e_contato')))); panel.append(fallback);
    let realOutputs = 0;
    this.state.ancestors(this.nodeId).forEach((node) => {
      const outputName = String(node.config?.output || '').trim();
      if (/^[a-zA-Z][a-zA-Z0-9_]{0,63}$/.test(outputName)) fallback.append(this.tokenButton(`{{variables.${outputName}}}`, GrupizoI18n.t('automations.editor.dynamic.variable_label', { name: node.name })));
      const log = [...this.nodeLogs].reverse().find((item) => item.node_id === node.id);
      const items = parseOutputItems(log); if (!items.length || !log) return; realOutputs++;
      panel.append(new OutputPanel({ nodeId: node.id, nodeName: node.name, items, compact: true, onSelect: (selection) => this.insertSelection(selection) }).render());
    });
    fallback.hidden = realOutputs > 0;
  }

  renderLog(nodeId) {
    const node = this.state.getNode(nodeId); const pinned = node?.config?._pinned_output; const hasPinned = pinned && typeof pinned === 'object';
    const log = [...this.nodeLogs].reverse().find((item) => item.node_id === nodeId);
    const pinnedItems = Array.isArray(node?.config?._pinned_output_items) ? node.config._pinned_output_items : null;
    const outputItems = hasPinned ? (pinnedItems || [{ json: pinned }]) : parseOutputItems(log);
    this.renderInputData();

    const outputPanel = this.root.querySelector('[data-node-output-panel]'); const outputEmpty = this.root.querySelector('[data-node-output-empty]'); const errorPanel = this.root.querySelector('[data-node-output-error]');
    outputPanel.replaceChildren(); errorPanel.hidden = true; outputEmpty.hidden = outputItems.length > 0 || log?.status === 'failed';
    this.root.querySelector('[data-node-output-count]').textContent = outputItems.length ? GrupizoI18n.t(outputItems.length === 1 ? 'automations.editor.count.item_one' : 'automations.editor.count.item_other', { count: outputItems.length }) : (log?.status === 'failed' ? GrupizoI18n.t('automations.editor.execution.error') : GrupizoI18n.t('automations.editor.ui.sem_teste'));
    if (log?.status === 'failed') this.renderRuntimeError(log.error_summary || GrupizoI18n.t('automations.editor.js.a_etapa_falhou'), this.parseJson(log.error_details_json));
    else if (outputItems.length) outputPanel.append(new OutputPanel({ nodeId, nodeName: node?.name || nodeId, items: outputItems, modes: ['table', 'json', 'schema', 'binary'], defaultMode: 'table', showIdentity: false }).render());
  }

  renderInputData() {
    if (!this.nodeId) return;
    const panel = this.root.querySelector('[data-node-input-panel]'); const empty = this.root.querySelector('[data-node-input-empty]'); if (!panel || !empty) return;
    panel.replaceChildren();
    const currentLog = [...this.nodeLogs].reverse().find((item) => item.node_id === this.nodeId); const currentInputItems = this.itemsFromLog(currentLog, 'input');
    const query = this.inputQuery.trim().toLocaleLowerCase('pt-BR'); const ancestors = [...this.state.ancestors(this.nodeId)].reverse(); let visibleNodes = 0; let availableItems = 0; let nearestItemCount = 0;
    ancestors.forEach((ancestor, index) => {
      const ancestorLog = [...this.nodeLogs].reverse().find((item) => item.node_id === ancestor.id); const items = parseOutputItems(ancestorLog); if (index === 0) nearestItemCount = items.length; availableItems += items.length;
      const searchable = `${ancestor.name} ${ancestor.type} ${JSON.stringify(items)}`.toLocaleLowerCase('pt-BR'); if (query && !searchable.includes(query)) return;
      visibleNodes++;
      const details = document.createElement('details'); details.className = 'node-input-node'; details.open = index === 0 || Boolean(query);
      const summary = document.createElement('summary'); const identity = document.createElement('span'); identity.className = 'node-input-node-identity'; const icon = document.createElement('i'); applyNodeAccent(icon, ancestor.type); icon.innerHTML = nodeIconSvg(ancestor.type); const name = document.createElement('strong'); name.textContent = ancestor.name; identity.append(icon, name);
      const count = document.createElement('small'); count.textContent = items.length ? GrupizoI18n.t(items.length === 1 ? 'automations.editor.count.item_one' : 'automations.editor.count.item_other', { count: items.length }) : GrupizoI18n.t('automations.editor.ui.sem_dados'); summary.append(identity, count); details.append(summary);
      const body = document.createElement('div'); body.className = 'node-input-node-body';
      if (items.length) body.append(new OutputPanel({ nodeId: ancestor.id, nodeName: ancestor.name, items, modes: [this.inputMode], defaultMode: this.inputMode, showIdentity: false, showModes: false, showSearch: false, query: this.inputMode === 'schema' ? this.inputQuery : '', onSelect: (selection) => this.insertSelection(selection) }).render());
      else { const message = document.createElement('p'); message.className = 'node-input-node-empty'; message.textContent = GrupizoI18n.t('automations.editor.js.execute_este_caminho_para_carregar_os_dados'); body.append(message); }
      details.append(body); panel.append(details);
    });
    if (query && visibleNodes === 0) { const noResults = document.createElement('p'); noResults.className = 'node-input-search-empty'; noResults.textContent = GrupizoI18n.t('automations.editor.js.nenhum_campo_encontrado'); panel.append(noResults); }
    const itemCount = currentInputItems.length || nearestItemCount; this.root.querySelector('[data-node-input-count]').textContent = itemCount ? GrupizoI18n.t(itemCount === 1 ? 'automations.editor.count.item_one' : 'automations.editor.count.item_other', { count: itemCount }) : GrupizoI18n.t('automations.editor.ui.sem_dados');
    panel.hidden = availableItems === 0 && query === ''; empty.hidden = availableItems > 0 || query !== '';
  }
  itemsFromLog(log, side) {
    if (!log) return [];
    const itemsKey = side === 'input' ? 'input_items_json' : 'output_items_json'; const objectKey = side === 'input' ? 'input_json' : 'output_json';
    try { const items = JSON.parse(log[itemsKey] || 'null'); if (Array.isArray(items)) return items; } catch {}
    try { return [{ json: JSON.parse(log[objectKey] || '{}') }]; } catch { return []; }
  }
  renderRuntimeError(message, details = null) {
    const errorPanel = this.root.querySelector('[data-node-output-error]'); const empty = this.root.querySelector('[data-node-output-empty]'); const output = this.root.querySelector('[data-node-output-panel]');
    if (!errorPanel) return; if (empty) empty.hidden = true; if (output) output.replaceChildren(); errorPanel.hidden = false;
    errorPanel.querySelector('[data-node-output-error-message]').textContent = message; errorPanel.querySelector('[data-node-output-error-details]').textContent = JSON.stringify(details || { message }, null, 2);
    this.root.querySelector('[data-node-output-count]').textContent = GrupizoI18n.t('automations.editor.execution.error');
  }
  insertToken(control, token) { if (control instanceof HTMLSelectElement) { let option = [...control.options].find((item) => item.value === token); if (!option) { option = document.createElement('option'); option.value = token; option.textContent = token; control.append(option); } control.value = token; control.dispatchEvent(new Event('change', { bubbles: true })); control.focus(); return; } if (control.hidden) control.__grupizoExpressionField?.editRaw(); const start = control.selectionStart ?? control.value.length; const end = control.selectionEnd ?? start; control.value = control.value.slice(0, start) + token + control.value.slice(end); control.dispatchEvent(new Event('input', { bubbles: true })); control.focus(); control.setSelectionRange?.(start + token.length, start + token.length); }
  insertSelection(selection, targetInput = this.activeInput, targetField = this.activeField) { if (targetInput) { const accepted = targetField?.acceptedExpressionTypes || []; const hasValue = Object.prototype.hasOwnProperty.call(selection, 'value'); const valueType = !hasValue ? null : selection.value === null ? 'null' : Array.isArray(selection.value) ? 'array' : typeof selection.value; if (valueType && accepted.length && !accepted.includes(valueType)) { targetInput.setCustomValidity(GrupizoI18n.t('automations.editor.dynamic.type_not_allowed', { type: valueType })); targetInput.reportValidity(); return; } targetInput.setCustomValidity(''); this.activeInput = targetInput; this.activeField = targetField; this.insertToken(targetInput, selection.textual); this.closeVariablePicker(); } else navigator.clipboard?.writeText(selection.textual).catch(() => {}); }
  tokenButton(token, label = '') { const button = document.createElement('button'); button.type = 'button'; button.draggable = true; button.textContent = token; button.title = label ? GrupizoI18n.t('automations.editor.dynamic.drag_hint', { label }) : GrupizoI18n.t('automations.editor.js.arraste_ou_clique_para_inserir'); button.addEventListener('dragstart', (event) => { event.dataTransfer?.setData('text/plain', token); if (event.dataTransfer) event.dataTransfer.effectAllowed = 'copy'; }); button.addEventListener('click', async () => { if (this.activeInput) this.insertToken(this.activeInput, token); else { try { await navigator.clipboard.writeText(token); } catch {} } }); return button; }
  parseJson(value) { try { return JSON.parse(value || '{}'); } catch { return null; } }
  flattenTokens(value, prefix = '', depth = 0) { if (depth > 5 || value === null || value === undefined) return prefix ? [prefix] : []; if (typeof value !== 'object') return prefix ? [prefix] : []; const entries = Object.entries(value); if (!entries.length) return prefix ? [prefix] : []; return entries.flatMap(([key, child]) => this.flattenTokens(child, prefix ? `${prefix}.${key}` : key, depth + 1)); }
  prettyJson(value) { try { return JSON.stringify(JSON.parse(value || '{}'), null, 2); } catch { return String(value || ''); } }
}
