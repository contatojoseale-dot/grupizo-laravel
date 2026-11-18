/** Reusable n8n-like Output Data viewer used by every node type. */
const el = (tag, className = '', text = '') => {
  const node = document.createElement(tag); if (className) node.className = className; if (text !== '') node.textContent = text; return node;
};

const dataType = (value) => value === null ? 'null' : Array.isArray(value) ? 'array' : typeof value;
const valueLabel = (value) => {
  if (value === null) return 'null';
  if (Array.isArray(value)) return GrupizoI18n.t('automations.editor.output.array_count', { count: value.length });
  if (typeof value === 'object') return GrupizoI18n.t('automations.editor.output.object_count', { count: Object.keys(value).length });
  if (typeof value === 'string') return value.length > 90 ? `${value.slice(0, 90)}…` : value;
  return String(value);
};
const expressionFor = (nodeId, path, accessor = 'item') => `{{ $node["${nodeId}"].${accessor}${path.map((part) => typeof part === 'number' ? `[${part}]` : `.${part}`).join('')} }}`;
const referenceFor = (nodeId, path, accessor = 'item') => ({ type: 'nodeReference', nodeId, accessor, path });

export class OutputPanel {
  constructor({ nodeId, nodeName, items, onSelect = null, compact = false, modes = ['schema', 'json'], defaultMode = 'schema', showIdentity = true, showModes = true, showSearch = true, query = '' }) {
    this.nodeId = nodeId; this.nodeName = nodeName; this.items = Array.isArray(items) ? items : [];
    this.onSelect = onSelect; this.compact = compact; this.index = 0; this.accessor = 'item'; this.modes = modes; this.mode = modes.includes(defaultMode) ? defaultMode : modes[0]; this.query = query; this.showIdentity = showIdentity; this.showModes = showModes; this.showSearch = showSearch;
  }

  render() {
    const root = el('section', `output-panel${this.compact ? ' is-compact' : ''}`); root.dataset.outputNodeId = this.nodeId;
    const header = el('header'); const identity = el('span'); identity.append(el('strong', '', this.nodeName), el('small', '', GrupizoI18n.t(this.items.length === 1 ? 'automations.editor.count.item_one' : 'automations.editor.count.item_other', { count: this.items.length })));
    const labels = { schema: GrupizoI18n.t('automations.editor.ui.schema'), table: GrupizoI18n.t('automations.editor.ui.tabela'), json: GrupizoI18n.t('automations.editor.ui.json'), binary: GrupizoI18n.t('automations.editor.schema.binario') };
    const modes = el('div', 'output-panel-modes'); this.modes.forEach((mode) => { const button = el('button', mode === this.mode ? 'is-active' : '', labels[mode] || mode); button.type = 'button'; button.onclick = () => { this.mode = mode; root.replaceWith(this.render()); }; modes.append(button); });
    if (this.showIdentity) header.append(identity); if (this.showModes) header.append(modes); if (this.showIdentity || this.showModes) root.append(header);
    if (!this.items.length) { root.append(el('p', 'output-empty', GrupizoI18n.t('automations.editor.js.nenhum_dado_disponivel_execute_este_node_para_visualizar_dad'))); return root; }
    const tools = el('div', 'output-tools');
    const search = el('input'); search.type = 'search'; search.placeholder = GrupizoI18n.t('automations.editor.js.pesquisar_campos'); search.value = this.query; search.setAttribute('aria-label', GrupizoI18n.t('automations.editor.js.pesquisar_campos_do_output'));
    search.oninput = () => { this.query = search.value; this.renderBody(root); };
    if (this.showSearch) tools.append(search);
    if (this.items.length > 1) {
      const accessor = el('select'); accessor.setAttribute('aria-label', GrupizoI18n.t('automations.editor.js.como_acessar_os_itens'));
      [['item', GrupizoI18n.t('automations.editor.js.item_atual')], ['first', GrupizoI18n.t('automations.editor.js.primeiro')], ['last', GrupizoI18n.t('automations.editor.js.ultimo')], ['all', GrupizoI18n.t('automations.editor.schema.todos')]].forEach(([value, label]) => { const option = el('option', '', label); option.value = value; accessor.append(option); });
      accessor.value = this.accessor; accessor.onchange = () => { this.accessor = accessor.value; root.replaceWith(this.render()); }; tools.append(accessor);
      const previous = el('button', '', '‹'); previous.type = 'button'; previous.disabled = this.index === 0; previous.ariaLabel = GrupizoI18n.t('automations.editor.js.item_anterior'); previous.onclick = () => { this.index--; root.replaceWith(this.render()); };
      const counter = el('span', '', GrupizoI18n.t('automations.editor.dynamic.of', { current: this.index + 1, total: this.items.length }));
      const next = el('button', '', '›'); next.type = 'button'; next.disabled = this.index >= this.items.length - 1; next.ariaLabel = GrupizoI18n.t('automations.editor.js.proximo_item'); next.onclick = () => { this.index++; root.replaceWith(this.render()); };
      tools.append(previous, counter, next);
    }
    if (tools.childElementCount) root.append(tools); root.append(el('div', 'output-panel-body')); this.renderBody(root); return root;
  }

  renderBody(root) {
    const body = root.querySelector('.output-panel-body'); if (!body) return; body.replaceChildren();
    const item = this.items[this.index] || { json: null };
    if (this.mode === 'json') { const pre = el('pre'); pre.textContent = JSON.stringify(item, null, 2); body.append(pre); return; }
    if (this.mode === 'table') { this.renderTable(body); return; }
    if (this.mode === 'binary') { this.renderBinary(body, item.binary || {}); return; }
    const query = this.query.trim().toLocaleLowerCase('pt-BR');
    if (query) {
      const matches = this.flatten(item).filter((entry) => `${this.nodeName}.${entry.path.join('.')}`.toLocaleLowerCase('pt-BR').includes(query));
      if (!matches.length) { body.append(el('p', 'output-empty', GrupizoI18n.t('automations.editor.js.nenhum_campo_encontrado'))); return; }
      matches.slice(0, 250).forEach((entry) => body.append(this.leaf(entry.path, entry.value, true))); return;
    }
    body.append(this.branch(item, [], 0));
  }

  renderTable(body) {
    const rows = this.items.map((item) => item?.json && typeof item.json === 'object' && !Array.isArray(item.json) ? item.json : { value: item?.json });
    const columns = [...new Set(rows.flatMap((row) => Object.keys(row)))].slice(0, 30);
    if (!columns.length) { body.append(el('p', 'output-empty', GrupizoI18n.t('automations.editor.js.nenhuma_coluna_disponivel_para_a_tabela'))); return; }
    const shell = el('div', 'output-table-scroll'); const table = el('table', 'output-table'); const head = el('thead'); const headRow = el('tr');
    columns.forEach((column) => headRow.append(el('th', '', column))); head.append(headRow); table.append(head);
    const tbody = el('tbody'); rows.slice(0, 500).forEach((row) => { const tr = el('tr'); columns.forEach((column) => { const value = row[column]; tr.append(el('td', '', value === null ? 'null' : typeof value === 'object' ? JSON.stringify(value) : String(value ?? ''))); }); tbody.append(tr); });
    table.append(tbody); shell.append(table); body.append(shell);
  }

  renderBinary(body, binary) {
    const entries = Object.entries(binary || {});
    if (!entries.length) { body.append(el('p', 'output-empty', GrupizoI18n.t('automations.editor.js.este_item_nao_possui_dados_binarios'))); return; }
    entries.forEach(([key, metadata]) => {
      const card = el('article', 'output-binary-card'); card.append(el('strong', '', key));
      const list = el('dl'); Object.entries(metadata || {}).filter(([name]) => !['data', 'content'].includes(name)).forEach(([name, value]) => { list.append(el('dt', '', name), el('dd', '', String(value ?? ''))); }); card.append(list); body.append(card);
    });
  }

  branch(value, path, depth) {
    const container = el('div', 'output-tree');
    if (depth > 8) { container.append(el('span', 'output-truncated', GrupizoI18n.t('automations.editor.js.profundidade_maxima_atingida'))); return container; }
    Object.entries(value || {}).slice(0, 300).forEach(([key, child]) => {
      const segment = Array.isArray(value) ? Number(key) : key; const nextPath = [...path, segment];
      if (child !== null && typeof child === 'object') {
        const details = el('details', 'output-branch'); details.open = depth < 1;
        const summary = el('summary'); summary.append(el('span', 'output-key', Array.isArray(value) ? `[${key}]` : key), el('em', `is-${dataType(child)}`, valueLabel(child))); details.append(summary);
        details.addEventListener('toggle', () => { if (details.open && details.childElementCount === 1) details.append(this.branch(child, nextPath, depth + 1)); }, { once: true });
        if (details.open) details.append(this.branch(child, nextPath, depth + 1)); container.append(details);
      } else container.append(this.leaf(nextPath, child));
    });
    return container;
  }

  leaf(path, value, showPath = false) {
    const button = el('button', 'output-leaf'); button.type = 'button'; button.draggable = true;
    const key = showPath ? path.join(' → ') : String(path.at(-1)); button.append(el('span', 'output-key', key), el('span', 'output-value', valueLabel(value)), el('em', `is-${dataType(value)}`, dataType(value)));
    const reference = referenceFor(this.nodeId, path, this.accessor); const textual = expressionFor(this.nodeId, path, this.accessor);
    button.title = GrupizoI18n.t('automations.editor.output.insert_path_hint', { path: this.nodeName + '.' + path.join('.') });
    button.addEventListener('dragstart', (event) => { event.dataTransfer?.setData('application/x-grupizo-node-reference', JSON.stringify(reference)); event.dataTransfer?.setData('text/plain', textual); if (event.dataTransfer) event.dataTransfer.effectAllowed = 'copy'; });
    button.addEventListener('click', () => this.onSelect?.({ reference, textual, label: `${this.nodeName} → ${path.slice(1).join('.') || 'json'}`, value }));
    return button;
  }

  flatten(value, path = [], depth = 0) {
    if (depth > 8 || value === null || typeof value !== 'object') return [{ path, value }];
    const entries = Object.entries(value); if (!entries.length) return [{ path, value }];
    return entries.slice(0, 1000).flatMap(([key, child]) => this.flatten(child, [...path, Array.isArray(value) ? Number(key) : key], depth + 1));
  }
}

export const parseOutputItems = (log) => {
  if (!log) return [];
  try { const items = JSON.parse(log?.output_items_json || 'null'); if (Array.isArray(items)) return items; } catch {}
  if (!log?.output_json) return [];
  try { return [{ json: JSON.parse(log.output_json) }]; } catch { return []; }
};
