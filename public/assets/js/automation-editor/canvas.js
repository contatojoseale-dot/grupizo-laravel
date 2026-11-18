import { applyNodeAccent, nodeIconSvg } from './icons.js?v=9';

const NODE_WIDTH = 226;
const NODE_HEIGHT = 88;
const binaryTypes = new Set(['logic.if', 'contact.exists', 'community.member', 'community.is_admin', 'whatsapp.connected']);

const branchDescriptors = (node) => {
  if (node.type === 'whatsapp.connected') return [{ branch: 'true', label: GrupizoI18n.t('automations.editor.js.conectado') }, { branch: 'false', label: GrupizoI18n.t('automations.editor.js.desconectado') }];
  if (binaryTypes.has(node.type)) return [{ branch: 'true', label: GrupizoI18n.t('automations.editor.js.sim') }, { branch: 'false', label: GrupizoI18n.t('automations.editor.js.nao') }];
  if (node.type === 'logic.loop') return [{ branch: 'loop', label: GrupizoI18n.t('automations.editor.catalog.logic_loop.label') }, { branch: 'done', label: GrupizoI18n.t('automations.editor.schema.concluido') }];
  if (node.type === 'logic.stop') return [];
  if (node.type === 'logic.switch') {
    const cases = Array.isArray(node.config?.cases) ? node.config.cases.slice(0, 5) : [];
    const routes = cases.map((item, index) => ({ branch: `case_${index + 1}`, label: String(item.name || item.value || GrupizoI18n.t('automations.editor.dynamic.route', { number: index + 1 })).slice(0, 18) }));
    return node.config?.default_output === false ? routes : [...routes, { branch: 'default', label: GrupizoI18n.t('automations.editor.ui.padrao') }];
  }
  return [{ branch: 'default', label: '' }];
};

// Nodes condicionais crescem com a quantidade de saídas para manter os
// conectores legíveis e impedir sobreposição no canvas.
const nodeHeight = (node) => {
  const outputCount = branchDescriptors(node).length;
  return outputCount <= 1 ? NODE_HEIGHT : Math.max(NODE_HEIGHT, 67 + outputCount * 26);
};

export class GraphCanvas {
  constructor(root, state, catalog, callbacks = {}) {
    this.root = root; this.state = state; this.catalog = catalog; this.callbacks = callbacks;
    this.pan = { x: 140, y: 110 }; this.zoom = 1; this.drag = null; this.connection = null; this.suppressNodeClick = false;
    this.readOnly = false; this.executionNodes = new Map(); this.executionBranches = new Set();
    this.world = root.querySelector('[data-graph-world]'); this.edgesSvg = root.querySelector('[data-graph-edges]'); this.nodesLayer = root.querySelector('[data-graph-nodes]');
    this.tempPath = root.querySelector('[data-graph-temp-edge]'); this.zoomLabel = root.querySelector('[data-zoom-label]');
    this.selectionBox = document.createElement('div'); this.selectionBox.className = 'graph-selection-box'; this.selectionBox.hidden = true; root.append(this.selectionBox);
    this.bind(); this.state.subscribe((reason, _state, detail) => this.render(reason, detail)); this.render('init');
    requestAnimationFrame(() => this.fit());
  }

  definition(node) { return this.catalog[node.type] || {}; }
  setReadOnly(readOnly) {
    this.readOnly = readOnly === true;
    this.root.classList.toggle('is-read-only', this.readOnly);
    this.renderNodes(); this.renderEdges();
  }
  setExecutionState(steps = []) {
    this.executionNodes.clear(); this.executionBranches.clear();
    const priority = { pending: 0, skipped: 1, success: 2, waiting: 3, error: 4, running: 5 };
    steps.forEach((step) => {
      const nodeId = String(step.node_id || step.nodeId || ''); if (!nodeId) return;
      const status = String(step.status || 'pending'); const current = this.executionNodes.get(nodeId);
      if (!current || (priority[status] ?? 0) >= (priority[current.status] ?? 0)) this.executionNodes.set(nodeId, { ...step, status });
      const branch = step.branch == null ? null : String(step.branch);
      if (branch && status !== 'skipped') this.executionBranches.add(`${nodeId}:${branch}`);
    });
    this.root.classList.toggle('has-execution-state', this.executionNodes.size > 0);
    this.updateNodeStates(); this.renderEdges();
  }
  applyExecutionEvent(event) {
    const nodeId = String(event.nodeId || '');
    if (nodeId) {
      const type = String(event.type || '');
      const status = type === 'node.started' ? 'running' : type === 'node.waiting' ? 'waiting' : type === 'node.failed' ? 'error' : type === 'node.skipped' ? 'skipped' : type === 'node.finished' ? 'success' : String(event.status || 'pending');
      this.executionNodes.set(nodeId, { ...(this.executionNodes.get(nodeId) || {}), ...event, status });
      if (event.branch && status !== 'skipped') this.executionBranches.add(`${nodeId}:${event.branch}`);
      this.root.classList.add('has-execution-state'); this.updateNodeStates(); this.renderEdges();
    }
  }
  clearExecutionState() {
    this.executionNodes.clear(); this.executionBranches.clear(); this.root.classList.remove('has-execution-state');
    this.updateNodeStates(); this.renderEdges();
  }
  transform() { this.world.style.transform = `translate(${this.pan.x}px,${this.pan.y}px) scale(${this.zoom})`; if (this.zoomLabel) this.zoomLabel.textContent = `${Math.round(this.zoom * 100)}%`; }
  screenToWorld(clientX, clientY) { const rect = this.root.getBoundingClientRect(); return { x: (clientX - rect.left - this.pan.x) / this.zoom, y: (clientY - rect.top - this.pan.y) / this.zoom }; }
  outputPoint(node, branch) {
    const branches = branchDescriptors(node); const index = Math.max(0, branches.findIndex((item) => item.branch === branch));
    const height = nodeHeight(node);
    const firstOutputY = height / 2 - ((branches.length - 1) * 26) / 2;
    return { x: node.position.x + NODE_WIDTH, y: node.position.y + firstOutputY + index * 26 };
  }
  inputDescriptors(node) {
    return node.type === 'data.merge'
      ? [{ port: 'input_1', label: GrupizoI18n.t('automations.editor.js.input_1'), y: 31 }, { port: 'input_2', label: GrupizoI18n.t('automations.editor.js.input_2'), y: 61 }]
      : [{ port: 'input', label: GrupizoI18n.t('automations.editor.js.entrada'), y: nodeHeight(node) / 2 }];
  }
  inputPoint(node, port = null) {
    const inputs = this.inputDescriptors(node);
    const input = inputs.find((item) => item.port === port) || inputs[0];
    return { x: node.position.x, y: node.position.y + input.y };
  }
  path(from, to) { const bend = Math.max(70, Math.abs(to.x - from.x) * .45); return `M ${from.x} ${from.y} C ${from.x + bend} ${from.y}, ${to.x - bend} ${to.y}, ${to.x} ${to.y}`; }

  render(reason, detail = null) {
    if (reason === 'pin') {
      this.renderNodes();
    } else if (reason === 'position' || reason === 'selection') {
      this.updateNodeStates();
    } else if (detail?.patch?.type) {
      this.renderNodes();
    } else if (reason === 'config' && !['cases', 'default_output'].includes(detail?.key)) {
      this.updateNodeVisual(detail?.nodeId);
    } else if (reason === 'config' && ['cases', 'default_output'].includes(detail?.key)) {
      this.renderNodes();
    } else if (detail?.nodeId && !detail?.patch?.type) {
      this.updateNodeVisual(detail.nodeId);
    } else {
      this.renderNodes();
    }
    this.renderEdges(); this.transform();
  }

  updateNodeVisual(nodeId) {
    const node = this.state.getNode(nodeId); if (!node) return;
    const element = this.nodesLayer.querySelector(`[data-node-id="${CSS.escape(node.id)}"]`); if (!element) return;
    const definition = this.definition(node); element.querySelector('strong').textContent = node.name || definition.label || GrupizoI18n.t('automations.editor.ui.node');
    element.querySelector('small').textContent = definition.label || definition.categoryLabel || definition.category || node.type;
    element.classList.toggle('is-disabled', node.disabled === true);
    element.classList.toggle('is-pinned', Boolean(node.config?._pinned_output));
    const pinButton = element.querySelector('[data-node-pin]');
    if (pinButton) {
      const pinned = Boolean(node.config?._pinned_output);
      pinButton.classList.toggle('is-active', pinned); pinButton.setAttribute('aria-pressed', String(pinned));
      pinButton.querySelector('span').textContent = pinned ? GrupizoI18n.t('automations.editor.js.desfixar') : GrupizoI18n.t('automations.editor.js.fixar');
      pinButton.title = pinned ? GrupizoI18n.t('automations.editor.js.desfixar_os_dados_deste_node') : GrupizoI18n.t('automations.editor.js.fixar_os_ultimos_dados_deste_node');
    }
    const toggleButton = element.querySelector('[data-node-toggle]');
    if (toggleButton) {
      toggleButton.querySelector('span').textContent = node.disabled ? GrupizoI18n.t('automations.editor.js.ativar') : GrupizoI18n.t('automations.editor.js.desativar');
      toggleButton.title = node.disabled ? GrupizoI18n.t('automations.editor.js.ativar_este_node') : GrupizoI18n.t('automations.editor.js.desativar_este_node');
    }
    element.style.height = `${nodeHeight(node)}px`;
  }

  renderNodes() {
    this.nodesLayer.replaceChildren();
    this.state.nodes.forEach((node) => {
      const definition = this.definition(node); const article = document.createElement('article');
      const domain = String(node.type || 'node').split('.')[0].replace(/[^a-z0-9-]/g, '');
      article.className = `graph-node is-${(definition.category || 'node').toLowerCase().replace(/[^a-z0-9]+/g, '-')} is-domain-${domain}${definition.trigger ? ' is-trigger' : ''}${node.disabled ? ' is-disabled' : ''}${node.config?._pinned_output ? ' is-pinned' : ''}`;
      applyNodeAccent(article, node.type);
      article.dataset.nodeId = node.id; article.style.height = `${nodeHeight(node)}px`; article.style.transform = `translate(${node.position.x}px,${node.position.y}px)`;
      article.innerHTML = `<div class="graph-node-hover-actions" aria-label=""><button type="button" data-node-run title=""><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m8 5 11 7-11 7Z"/></svg><span></span></button><button type="button" data-node-pin aria-pressed="${node.config?._pinned_output ? 'true' : 'false'}" title="" class="${node.config?._pinned_output ? 'is-active' : ''}"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m14 4 6 6-3 1-4 4-1 5-2-5-5-5 5-1 4-4Z"/><path d="m10 15-5 5"/></svg><span></span></button><button type="button" data-node-toggle title=""><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3v9"/><path d="M7.1 6.4a8 8 0 1 0 9.8 0"/></svg><span></span></button><button type="button" data-node-delete class="is-danger" title="" ${definition.trigger ? 'disabled' : ''}><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 7h16M9 7V4h6v3m3 0-1 13H7L6 7m4 4v5m4-5v5"/></svg><span></span></button></div><span class="graph-node-pinned-indicator" title="" aria-label=""><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m14 4 6 6-3 1-4 4-1 5-2-5-5-5 5-1 4-4Z"/><path d="m10 15-5 5"/></svg></span><div class="graph-node-inputs"></div><div class="graph-node-body"><span class="graph-node-icon">${nodeIconSvg(node.type)}</span><span class="graph-node-copy"><strong></strong><small></small></span></div><div class="graph-node-outputs"></div>`;
      article.querySelector('.graph-node-hover-actions').setAttribute('aria-label', GrupizoI18n.t('automations.editor.canvas.acoes_rapidas_do_node'));
      const runAction = article.querySelector('[data-node-run]');
      runAction.title = GrupizoI18n.t('automations.editor.canvas.executar_somente_este_node');
      runAction.querySelector('span').textContent = GrupizoI18n.t('automations.editor.canvas.executar');
      const pinAction = article.querySelector('[data-node-pin]');
      pinAction.title = GrupizoI18n.t(node.config?._pinned_output ? 'automations.editor.js.desfixar_os_dados_deste_node' : 'automations.editor.js.fixar_os_ultimos_dados_deste_node');
      pinAction.querySelector('span').textContent = GrupizoI18n.t(node.config?._pinned_output ? 'automations.editor.js.desfixar' : 'automations.editor.js.fixar');
      const toggleAction = article.querySelector('[data-node-toggle]');
      toggleAction.title = GrupizoI18n.t(node.disabled ? 'automations.editor.js.ativar_este_node' : 'automations.editor.js.desativar_este_node');
      toggleAction.querySelector('span').textContent = GrupizoI18n.t(node.disabled ? 'automations.editor.js.ativar' : 'automations.editor.js.desativar');
      const deleteAction = article.querySelector('[data-node-delete]');
      deleteAction.title = GrupizoI18n.t(definition.trigger ? 'automations.editor.js.o_gatilho_principal_nao_pode_ser_excluido' : 'automations.editor.js.excluir_este_node');
      deleteAction.querySelector('span').textContent = GrupizoI18n.t('automations.editor.canvas.excluir');
      const pinnedIndicator = article.querySelector('.graph-node-pinned-indicator');
      pinnedIndicator.title = GrupizoI18n.t('automations.editor.canvas.dados_fixados');
      pinnedIndicator.setAttribute('aria-label', GrupizoI18n.t('automations.editor.canvas.dados_fixados'));
      article.querySelector('strong').textContent = node.name || definition.label || GrupizoI18n.t('automations.editor.ui.node');
      article.querySelector('small').textContent = definition.label || definition.categoryLabel || definition.category || node.type;
      const inputs = article.querySelector('.graph-node-inputs');
      if (!definition.trigger) this.inputDescriptors(node).forEach(({ port, label, y }) => {
        const handle = document.createElement('button'); handle.type = 'button'; handle.className = 'graph-node-input'; handle.dataset.input = ''; handle.dataset.inputPort = port; handle.style.top = `${y}px`; handle.setAttribute('aria-label', GrupizoI18n.t('automations.editor.dynamic.connect', { label }));
        if (node.type === 'data.merge') { const text = document.createElement('span'); text.textContent = label; text.style.top = `${y}px`; inputs.append(text); }
        inputs.append(handle);
      });
      const outputs = article.querySelector('.graph-node-outputs'); const descriptors = branchDescriptors(node);
      article.classList.toggle('has-single-output', descriptors.length === 1);
      descriptors.forEach(({ branch, label }) => {
        const line = document.createElement('div'); line.className = 'graph-node-output'; line.dataset.branch = branch;
        const text = document.createElement('span'); text.textContent = label;
        const handle = document.createElement('button'); handle.type = 'button'; handle.className = 'graph-node-handle'; handle.dataset.output = branch; handle.setAttribute('aria-label', GrupizoI18n.t('automations.editor.dynamic.connect_output', { label: label || GrupizoI18n.t('automations.editor.dynamic.main_output') }));
        const add = document.createElement('button'); add.type = 'button'; add.className = 'graph-node-quick-add'; add.textContent = '+'; add.title = GrupizoI18n.t('automations.editor.js.adicionar_proxima_etapa');
        add.addEventListener('click', (event) => { event.stopPropagation(); if (this.readOnly) return; const point = this.outputPoint(node, branch); this.callbacks.openPicker?.({ position: { x: point.x + 110, y: point.y - 44 }, connection: { source: node.id, branch } }); });
        line.append(text, handle, add); outputs.append(line);
      });
      article.addEventListener('pointerdown', (event) => this.startNodeDrag(event, node));
      article.addEventListener('click', (event) => {
        if (event.target.closest('button') || this.suppressNodeClick) return;
        if (this.readOnly) return;
        this.state.selectNode(node.id, event.shiftKey || event.ctrlKey || event.metaKey);
      });
      article.addEventListener('dblclick', (event) => {
        if (event.target.closest('button') || this.suppressNodeClick) return;
        event.preventDefault(); event.stopPropagation();
        if (this.readOnly) this.callbacks.openExecutionNode?.(node.id);
        else { this.state.selectNode(node.id); this.callbacks.openInspector?.(node.id); }
      });
      article.querySelectorAll('[data-output]').forEach((handle) => handle.addEventListener('pointerdown', (event) => this.startConnection(event, node, handle.dataset.output)));
      article.querySelector('[data-node-run]').addEventListener('click', async (event) => {
        event.stopPropagation(); if (this.readOnly || event.currentTarget.disabled) return;
        const button = event.currentTarget; button.disabled = true; button.classList.add('is-running');
        try { await this.callbacks.runNode?.(node.id); }
        finally { button.disabled = false; button.classList.remove('is-running'); }
      });
      article.querySelector('[data-node-pin]').addEventListener('click', async (event) => {
        event.stopPropagation(); if (this.readOnly || event.currentTarget.disabled) return;
        const button = event.currentTarget; button.disabled = true;
        try { await this.callbacks.togglePin?.(node.id); }
        finally { button.disabled = false; }
      });
      article.querySelector('[data-node-toggle]').addEventListener('click', (event) => {
        event.stopPropagation(); if (!this.readOnly) this.callbacks.toggleNode?.(node.id);
      });
      article.querySelector('[data-node-delete]').addEventListener('click', (event) => {
        event.stopPropagation(); if (!this.readOnly && !definition.trigger) this.callbacks.deleteNode?.(node.id);
      });
      this.nodesLayer.append(article);
    });
    this.updateNodeStates();
  }

  updateNodeStates() {
    this.state.nodes.forEach((node) => {
      const element = this.nodesLayer.querySelector(`[data-node-id="${CSS.escape(node.id)}"]`); if (!element) return;
      element.style.transform = `translate(${node.position.x}px,${node.position.y}px)`;
      element.classList.toggle('is-selected', this.state.selectedNodes.has(node.id)); element.classList.toggle('is-disabled', node.disabled === true); element.classList.toggle('is-pinned', Boolean(node.config?._pinned_output));
      ['pending', 'running', 'success', 'error', 'waiting', 'skipped'].forEach((status) => element.classList.toggle(`is-execution-${status}`, this.executionNodes.get(node.id)?.status === status));
    });
  }

  renderEdges() {
    this.edgesSvg.querySelectorAll('[data-edge-index]').forEach((path) => path.remove());
    this.state.edges.forEach((edge, index) => {
      const source = this.state.getNode(edge.source); const target = this.state.getNode(edge.target); if (!source || !target) return;
      const from = this.outputPoint(source, edge.branch || 'default'); const to = this.inputPoint(target, edge.target_port || null);
      const path = document.createElementNS('http://www.w3.org/2000/svg', 'path'); path.dataset.edgeIndex = String(index);
      path.setAttribute('d', this.path(from, to));
      const sourceStatus = this.executionNodes.get(source.id)?.status;
      const sourceRan = this.executionNodes.has(source.id) && sourceStatus !== 'skipped';
      const targetStatus = this.executionNodes.get(target.id)?.status;
      const routeKnown = this.executionBranches.size > 0;
      const activeRoute = this.executionBranches.has(`${source.id}:${edge.branch || 'default'}`) && targetStatus !== 'skipped';
      const skippedRoute = routeKnown && !activeRoute && (sourceRan || sourceStatus === 'skipped' || targetStatus === 'skipped');
      path.setAttribute('class', `graph-edge${this.state.selectedEdge === index && !this.readOnly ? ' is-selected' : ''}${activeRoute ? ' is-execution-active' : ''}${skippedRoute ? ' is-execution-skipped' : ''}`);
      path.addEventListener('pointerdown', (event) => { if (this.readOnly || event.button !== 0) return; event.stopPropagation(); this.state.selectEdge(index); });
      path.addEventListener('dblclick', (event) => { if (this.readOnly) return; event.preventDefault(); event.stopPropagation(); this.state.removeEdge(index); });
      this.edgesSvg.insertBefore(path, this.tempPath);
      const sourceExecution = this.executionNodes.get(source.id);
      const outputCountValue = sourceExecution?.output_items_count ?? sourceExecution?.outputItems;
      const outputCount = Number(outputCountValue);
      const canShowCount = sourceRan && Number.isFinite(outputCount) && (!routeKnown || activeRoute) && targetStatus !== 'skipped';
      if (canShowCount) {
        const badge = document.createElementNS('http://www.w3.org/2000/svg', 'g');
        badge.dataset.edgeIndex = String(index); badge.setAttribute('class', 'graph-edge-items');
        badge.setAttribute('transform', `translate(${(from.x + to.x) / 2} ${(from.y + to.y) / 2})`);
        const labelText = GrupizoI18n.t(outputCount === 1 ? 'automations.editor.count.item_one' : 'automations.editor.count.item_other', { count: outputCount });
        const width = Math.max(42, labelText.length * 5.4 + 14);
        const background = document.createElementNS('http://www.w3.org/2000/svg', 'rect');
        background.setAttribute('x', String(-width / 2)); background.setAttribute('y', '-10'); background.setAttribute('width', String(width)); background.setAttribute('height', '20'); background.setAttribute('rx', '10');
        const label = document.createElementNS('http://www.w3.org/2000/svg', 'text'); label.textContent = labelText; label.setAttribute('y', '.5');
        badge.append(background, label); this.edgesSvg.insertBefore(badge, this.tempPath);
      }
      if (this.state.selectedEdge === index) {
        const remove = document.createElementNS('http://www.w3.org/2000/svg', 'g');
        remove.dataset.edgeIndex = String(index); remove.setAttribute('class', 'graph-edge-remove');
        remove.setAttribute('transform', `translate(${(from.x + to.x) / 2} ${(from.y + to.y) / 2})`);
        const circle = document.createElementNS('http://www.w3.org/2000/svg', 'circle'); circle.setAttribute('r', '10');
        const label = document.createElementNS('http://www.w3.org/2000/svg', 'text'); label.textContent = '×'; label.setAttribute('y', '-.5');
        remove.append(circle, label); remove.addEventListener('pointerdown', (event) => { if (event.button !== 0) return; event.preventDefault(); event.stopPropagation(); this.state.removeEdge(index); });
        this.edgesSvg.insertBefore(remove, this.tempPath);
      }
    });
  }

  startNodeDrag(event, node) {
    if (this.readOnly || event.button !== 0 || event.target.closest('button')) return;
    event.stopPropagation();
    const draggedElement = event.currentTarget instanceof HTMLElement ? event.currentTarget : event.target.closest('[data-node-id]');
    draggedElement?.classList.add('is-node-dragging');
    this.suppressNodeClick = false;
    const additive = event.shiftKey || event.ctrlKey || event.metaKey;
    if (!this.state.selectedNodes.has(node.id)) { this.state.selectNode(node.id, additive); this.suppressNodeClick = true; }
    const start = { x: event.clientX, y: event.clientY }; const origins = {}; let moved = false;
    this.state.selectedNodes.forEach((id) => { const selected = this.state.getNode(id); if (selected) origins[id] = { ...selected.position }; });
    const move = (moveEvent) => { const screenDx = moveEvent.clientX - start.x; const screenDy = moveEvent.clientY - start.y; if (Math.hypot(screenDx, screenDy) > 4) { moved = true; this.suppressNodeClick = true; } if (!moved) return; const dx = screenDx / this.zoom; const dy = screenDy / this.zoom; const positions = {}; Object.entries(origins).forEach(([id, origin]) => { positions[id] = { x: origin.x + dx, y: origin.y + dy }; }); this.state.setPositions(positions); };
    const up = () => { draggedElement?.classList.remove('is-node-dragging'); window.removeEventListener('pointermove', move); window.removeEventListener('pointerup', up); window.removeEventListener('pointercancel', up); if (moved) { this.state.checkpoint(); this.state.emit('position-commit'); } setTimeout(() => { this.suppressNodeClick = false; }, 0); };
    window.addEventListener('pointermove', move); window.addEventListener('pointerup', up, { once: true }); window.addEventListener('pointercancel', up, { once: true });
  }

  startConnection(event, node, branch) {
    if (this.readOnly || event.button !== 0) return;
    event.preventDefault(); event.stopPropagation();
    const from = this.outputPoint(node, branch); const start = { x: event.clientX, y: event.clientY };
    this.connection = { source: node.id, branch, from }; this.root.classList.add('is-connecting');
    const move = (moveEvent) => {
      const to = this.screenToWorld(moveEvent.clientX, moveEvent.clientY);
      this.tempPath.setAttribute('d', this.path(from, to)); this.tempPath.hidden = false;
      this.highlightConnectionTarget(this.connectionTargetAt(moveEvent.clientX, moveEvent.clientY, node.id));
    };
    const up = (upEvent) => {
      window.removeEventListener('pointermove', move); window.removeEventListener('pointerup', up);
      const candidate = this.connectionTargetAt(upEvent.clientX, upEvent.clientY, node.id);
      if (candidate) this.state.connect(node.id, candidate.nodeId, branch, true, candidate.port);
      this.highlightConnectionTarget(null); this.root.classList.remove('is-connecting'); this.connection = null; this.tempPath.hidden = true;
    };
    window.addEventListener('pointermove', move); window.addEventListener('pointerup', up, { once: true });
  }

  // A entrada visual continua compacta, mas o encaixe usa uma área confortável.
  // Soltar em qualquer ponto do card também seleciona sua entrada mais próxima.
  connectionTargetAt(clientX, clientY, sourceId) {
    const handles = [...this.nodesLayer.querySelectorAll('[data-input-port]')]
      .filter((handle) => handle.closest('[data-node-id]')?.dataset.nodeId !== sourceId);
    let nearest = null;
    handles.forEach((handle) => {
      const rect = handle.getBoundingClientRect(); const centerX = rect.left + rect.width / 2; const centerY = rect.top + rect.height / 2;
      const distance = Math.hypot(clientX - centerX, clientY - centerY);
      if (!nearest || distance < nearest.distance) nearest = { handle, distance };
    });
    let selected = nearest?.distance <= 34 ? nearest.handle : null;
    if (!selected) {
      const card = document.elementFromPoint(clientX, clientY)?.closest?.('[data-node-id]');
      if (card && card.dataset.nodeId !== sourceId) {
        const cardInputs = [...card.querySelectorAll('[data-input-port]')];
        selected = cardInputs.sort((left, right) => {
          const leftRect = left.getBoundingClientRect(), rightRect = right.getBoundingClientRect();
          return Math.abs(clientY - (leftRect.top + leftRect.height / 2)) - Math.abs(clientY - (rightRect.top + rightRect.height / 2));
        })[0] || null;
      }
    }
    const target = selected?.closest?.('[data-node-id]');
    return target && selected ? { nodeId: target.dataset.nodeId, port: selected.dataset.inputPort, handle: selected, card: target } : null;
  }

  highlightConnectionTarget(candidate) {
    this.nodesLayer.querySelectorAll('.is-connect-target').forEach((element) => element.classList.remove('is-connect-target'));
    candidate?.handle?.classList.add('is-connect-target'); candidate?.card?.classList.add('is-connect-target');
  }
  bind() {
    let panStart = null;
    this.root.addEventListener('pointerdown', (event) => {
      if (event.button === 2) {
        event.preventDefault();
        panStart = { x: event.clientX, y: event.clientY, pan: { ...this.pan } }; this.root.classList.add('is-panning');
        const move = (moveEvent) => { this.pan.x = panStart.pan.x + moveEvent.clientX - panStart.x; this.pan.y = panStart.pan.y + moveEvent.clientY - panStart.y; this.transform(); };
        const up = () => { this.root.classList.remove('is-panning'); window.removeEventListener('pointermove', move); window.removeEventListener('pointerup', up); };
        window.addEventListener('pointermove', move); window.addEventListener('pointerup', up, { once: true }); return;
      }
      if (event.button !== 0 || event.target.closest('[data-node-id],button,input,textarea,select')) return;
      if (this.readOnly) return;
      event.preventDefault();
      const additive = event.shiftKey || event.ctrlKey || event.metaKey;
      const rect = this.root.getBoundingClientRect(); const worldStart = this.screenToWorld(event.clientX, event.clientY);
      const screenStart = { x: event.clientX - rect.left, y: event.clientY - rect.top }; let moved = false;
      if (!additive) this.state.clearSelection();
      const move = (moveEvent) => {
        const x = moveEvent.clientX - rect.left, y = moveEvent.clientY - rect.top;
        if (!moved && Math.hypot(x - screenStart.x, y - screenStart.y) < 3) return;
        moved = true; this.selectionBox.hidden = false;
        Object.assign(this.selectionBox.style, { left: `${Math.min(screenStart.x, x)}px`, top: `${Math.min(screenStart.y, y)}px`, width: `${Math.abs(x - screenStart.x)}px`, height: `${Math.abs(y - screenStart.y)}px` });
      };
      const up = (upEvent) => {
        window.removeEventListener('pointermove', move); window.removeEventListener('pointerup', up); this.selectionBox.hidden = true;
        if (!moved) return;
        const worldEnd = this.screenToWorld(upEvent.clientX, upEvent.clientY); const left = Math.min(worldStart.x, worldEnd.x), right = Math.max(worldStart.x, worldEnd.x), top = Math.min(worldStart.y, worldEnd.y), bottom = Math.max(worldStart.y, worldEnd.y);
        const ids = this.state.nodes.filter((node) => node.position.x < right && node.position.x + NODE_WIDTH > left && node.position.y < bottom && node.position.y + nodeHeight(node) > top).map((node) => node.id);
        this.state.selectNodes(ids, additive);
      };
      window.addEventListener('pointermove', move); window.addEventListener('pointerup', up, { once: true });
    });
    this.root.addEventListener('wheel', (event) => {
      event.preventDefault(); const before = this.screenToWorld(event.clientX, event.clientY); const factor = Math.exp(-event.deltaY * .0012); this.zoom = Math.max(.35, Math.min(2, this.zoom * factor)); const rect = this.root.getBoundingClientRect(); this.pan.x = event.clientX - rect.left - before.x * this.zoom; this.pan.y = event.clientY - rect.top - before.y * this.zoom; this.transform();
    }, { passive: false });
    this.root.querySelector('[data-zoom-in]')?.addEventListener('click', () => { this.zoom = Math.min(2, this.zoom + .1); this.transform(); });
    this.root.querySelector('[data-zoom-out]')?.addEventListener('click', () => { this.zoom = Math.max(.35, this.zoom - .1); this.transform(); });
    this.root.querySelector('[data-fit-graph]')?.addEventListener('click', () => this.fit());
    this.root.addEventListener('contextmenu', (event) => event.preventDefault());
  }

  fit() {
    if (!this.state.nodes.length) return;
    const rect = this.root.getBoundingClientRect(); const xs = this.state.nodes.map((node) => node.position.x); const ys = this.state.nodes.map((node) => node.position.y);
    const minX = Math.min(...xs), maxX = Math.max(...xs) + NODE_WIDTH, minY = Math.min(...ys), maxY = Math.max(...this.state.nodes.map((node) => node.position.y + nodeHeight(node)));
    const width = Math.max(1, maxX - minX), height = Math.max(1, maxY - minY); this.zoom = Math.max(.35, Math.min(1.2, Math.min((rect.width - 180) / width, (rect.height - 160) / height)));
    this.pan.x = (rect.width - width * this.zoom) / 2 - minX * this.zoom; this.pan.y = (rect.height - height * this.zoom) / 2 - minY * this.zoom; this.transform();
  }
}
