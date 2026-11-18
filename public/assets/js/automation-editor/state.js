export class WorkflowState {
  constructor(initial, catalog) {
    this.catalog = catalog;
    this.nodes = structuredClone(Array.isArray(initial?.nodes) ? initial.nodes : []);
    this.edges = structuredClone(Array.isArray(initial?.edges) ? initial.edges : []);
    this.nodes.forEach((node, index) => {
      node.config ||= {};
      node.settings ||= {};
      node.position ||= { x: 120 + index * 300, y: 180 };
      node.disabled = node.disabled === true;
    });
    this.selectedNodes = new Set();
    this.selectedEdge = null;
    this.listeners = new Set();
    this.undoStack = [];
    this.redoStack = [];
    this.lastSnapshot = this.serialize();
  }

  subscribe(listener) { this.listeners.add(listener); return () => this.listeners.delete(listener); }
  emit(reason = 'change', detail = null) { this.listeners.forEach((listener) => listener(reason, this, detail)); }
  getNode(id) { return this.nodes.find((node) => node.id === id) || null; }
  definition(nodeOrType) { const type = typeof nodeOrType === 'string' ? nodeOrType : nodeOrType?.type; return this.catalog[type] || {}; }
  isTrigger(node) { return this.definition(node).trigger === true; }
  serialize() { return JSON.stringify(this.workflow()); }
  workflow() { return { schemaVersion: 1, nodes: structuredClone(this.nodes), edges: structuredClone(this.edges) }; }

  /** Retorna os predecessores conectados, do gatilho até o node atual. */
  ancestors(nodeId) {
    const found = new Set();
    const visit = (target) => {
      this.edges.filter((edge) => edge.target === target).forEach((edge) => {
        if (found.has(edge.source)) return;
        found.add(edge.source); visit(edge.source);
      });
    };
    visit(nodeId);
    return this.nodes.filter((node) => found.has(node.id));
  }

  checkpoint() {
    const snapshot = this.serialize();
    if (snapshot === this.lastSnapshot) return;
    this.undoStack.push(this.lastSnapshot);
    if (this.undoStack.length > 60) this.undoStack.shift();
    this.lastSnapshot = snapshot;
    this.redoStack = [];
  }

  restore(serialized, reason) {
    const workflow = JSON.parse(serialized);
    this.nodes = workflow.nodes;
    this.edges = workflow.edges;
    this.selectedNodes.clear();
    this.selectedEdge = null;
    this.lastSnapshot = this.serialize();
    this.emit(reason);
  }

  undo() { const previous = this.undoStack.pop(); if (!previous) return; this.redoStack.push(this.serialize()); this.restore(previous, 'undo'); }
  redo() { const next = this.redoStack.pop(); if (!next) return; this.undoStack.push(this.serialize()); this.restore(next, 'redo'); }

  selectNode(id, additive = false) {
    if (!additive) this.selectedNodes.clear();
    if (additive && this.selectedNodes.has(id)) this.selectedNodes.delete(id); else this.selectedNodes.add(id);
    this.selectedEdge = null;
    this.emit('selection');
  }

  selectAll() { this.selectedNodes = new Set(this.nodes.map((node) => node.id)); this.selectedEdge = null; this.emit('selection'); }
  selectNodes(ids, additive = false) {
    if (!additive) this.selectedNodes.clear();
    ids.forEach((id) => { if (this.getNode(id)) this.selectedNodes.add(id); });
    this.selectedEdge = null;
    this.emit('selection');
  }
  clearSelection() { this.selectedNodes.clear(); this.selectedEdge = null; this.emit('selection'); }
  selectEdge(index) { this.selectedNodes.clear(); this.selectedEdge = index; this.emit('selection'); }

  setPositions(positions, commit = false) {
    Object.entries(positions).forEach(([id, position]) => {
      const node = this.getNode(id); if (!node) return;
      node.position = { x: Math.round(position.x), y: Math.round(position.y) };
    });
    this.emit('position');
    if (commit) this.checkpoint();
  }

  updateNode(id, patch, reason = 'config') {
    const node = this.getNode(id); if (!node) return;
    Object.assign(node, patch);
    this.emit(reason, { nodeId: id, patch });
    this.checkpoint();
  }

  updateConfig(id, key, value) {
    const node = this.getNode(id); if (!node) return;
    node.config ||= {}; node.config[key] = value;
    this.emit('config', { nodeId: id, key }); this.checkpoint();
  }

  /** Fixa ou desafixa os dados deste node sem alterar os demais. */
  setPinnedOutput(id, pinnedData = null) {
    const target = this.getNode(id); if (!target) return false;
    target.config ||= {};
    delete target.config._pinned_output; delete target.config._pinned_output_items; delete target.config._pinned_branch;
    if (pinnedData && typeof pinnedData === 'object') Object.assign(target.config, structuredClone(pinnedData));
    this.emit('pin', { nodeId: id }); this.checkpoint(); return true;
  }

  createId() { return `node_${Date.now().toString(36)}_${Math.random().toString(36).slice(2, 8)}`; }

  addNode(type, position, connection = null) {
    const definition = this.catalog[type];
    if (!definition?.executable) return null;
    if (definition.trigger) return this.replaceTrigger(type);
    const node = { id: this.createId(), type, name: definition.label, config: this.defaultConfig(type), settings: {}, position: { x: Math.round(position.x), y: Math.round(position.y) }, disabled: false };
    this.nodes.push(node);
    if (connection?.source) this.connect(connection.source, node.id, connection.branch || 'default', false);
    this.selectedNodes = new Set([node.id]);
    this.selectedEdge = null;
    this.emit('add'); this.checkpoint();
    return node;
  }

  replaceTrigger(type) {
    const definition = this.catalog[type];
    if (!definition?.executable || definition.trigger !== true) return null;
    const current = this.nodes.find((node) => this.isTrigger(node));
    if (!current) return null;
    current.type = type;
    current.name = definition.label;
    current.config = this.defaultConfig(type);
    current.disabled = false;
    this.selectedNodes = new Set([current.id]);
    this.selectedEdge = null;
    this.emit('config', { nodeId: current.id, patch: { type } });
    this.checkpoint();
    return current;
  }

  defaultConfig(type) {
    const defaults = {
      'logic.wait': { mode: 'duration', duration: 10, unit: 'minutes', timezone: 'America/Sao_Paulo' }, 'logic.wait_until': { datetime: '', timezone: 'America/Sao_Paulo' },
      'logic.if': { conditions: [{ left: '', operator: 'equals', right: '' }], combine: 'and' }, 'logic.filter': { conditions: [{ left: '', operator: 'equals', right: '' }], combine: 'and' },
      'logic.loop': { items: '{{ $input.all() }}', batch_size: 1 },
      'logic.switch': { value: '', cases: [{ operator: 'equals', value: '', name: GrupizoI18n.t('automations.editor.dynamic.route', { number: 1 }) }], default_output: true }, 'logic.rate_limit': { amount: 1, interval: 3, unit: 'seconds' },
      'logic.deduplicate': { key: '{{event.participant_phone}}', scope: 'execution', expiration: 30, expiration_unit: 'days' },
      'community.member': { account_id: '', target_type: 'community', community_id: '{{event.community_id}}', participant: '{{event.participant_phone}}' },
      'community.is_admin': { account_id: '', target_type: 'community', community_id: '{{event.community_id}}', participant: '{{event.participant_phone}}' },
      'community.list_members': { account_id: '', target_type: 'community', community_id: '', include: 'all' },
      'contact.save': { phone: '{{event.participant_phone}}', name: '{{event.participant_name}}', email: '', tags: [], existing_policy: 'update' },
      'contact.find': { lookup_by: 'phone', lookup_value: '' }, 'contact.exists': { lookup_by: 'phone', lookup_value: '' },
      'tag.add': { contact_by: 'id', contact_value: '', tag: '' }, 'tag.remove': { contact_by: 'id', contact_value: '', tag: '' },
      'whatsapp.connected': { account_id: '' }, 'whatsapp.send': { account_id: '', recipient: '{{contact.phone}}', message_type: 'text', message: '' },
      'whatsapp.send_group': { account_id: '', group_id: '', message_type: 'text', message: '' }, 'whatsapp.send_community': { account_id: '', community_id: '', message_type: 'text', message: '' },
      'data.edit_fields': { fields: [] }, 'data.set_variable': { output: 'valor', value: '' },
      'data.format_phone': { phone: '', country: '55', format: 'e164', output: 'telefoneFormatado', strip_spaces: true, strip_special: true, add_country: true },
      'data.format_text': { value: '', operation: 'normalize_spaces', output: 'textoFormatado' },
      'data.merge': { mode: 'position' },
      'data.format_date': { value: 'now', source_timezone: 'UTC', target_timezone: 'America/Sao_Paulo', format: 'd/m/Y H:i:s', output: 'data' },
      'data.math': { left: '', operation: 'add', right: '', output: 'resultado' },
      'data.json_parse': { value: '', output: 'parsed', replace_item: false }, 'data.format_number': { value: '', operation: 'decimals', precision: 2, output: 'numeroFormatado' }, 'data.unique_id': { output: 'id_unico' },
      'google.sheets_add_row': { connection_id: '', spreadsheet_id: '', range: 'Leads', mapping_mode: 'manual', column_mapping: [] },
      'google.calendar_create_event': { connection_id: '', calendar_id: 'primary', summary: '', description: '', location: '', start: '', end: '', timezone: 'America/Sao_Paulo' },
      'trigger.manual': {},
      'trigger.schedule': { frequency: 'daily', time: '08:00', timezone: 'America/Sao_Paulo', cron: '0 8 * * *' }, 'trigger.webhook': { method: 'POST', authentication: 'none', response_mode: 'immediate', response_status: 200, response_body: '{"success":true}' },
      'trigger.whatsapp_message_received': { account_id: '', origin: 'all', ignore_self: true },
      'trigger.community_member_joined': { account_id: '', monitor: 'specific_community', target_id: '', campaign_id: '' },
      'trigger.community_member_left': { account_id: '', monitor: 'specific_community', target_id: '', campaign_id: '' },
      'webhook.send': { url: '', body: '{}', timeout: 15, retry_count: 0, retry_delay_seconds: 30 },
      'http.request': { method: 'GET', url: '', authentication: 'none', query: {}, headers: {}, body_type: 'none', body_fields: {}, timeout: 15, follow_redirects: true, response_type: 'auto', retry_count: 0, retry_delay_seconds: 30 }
    };
    return structuredClone(defaults[type] || {});
  }

  connect(source, target, branch = 'default', commit = true, targetPort = null) {
    if (source === target || !this.getNode(source) || !this.getNode(target)) return false;
    const targetNode = this.getNode(target);
    const normalizedPort = targetNode?.type === 'data.merge'
      ? (targetPort === 'input_2' ? 'input_2' : 'input_1')
      : null;
    // Cada entrada física recebe uma conexão. Uma mesma saída pode alimentar
    // vários nodes, como acontece em workflows com ramificação e Merge.
    this.edges = this.edges.filter((edge) => {
      if (edge.target !== target) return true;
      if (targetNode?.type === 'data.merge') return (edge.target_port || 'input_1') !== normalizedPort;
      return false;
    });
    const edge = { source, target, branch };
    if (normalizedPort) edge.target_port = normalizedPort;
    this.edges.push(edge);
    this.emit('connect'); if (commit) this.checkpoint(); return true;
  }

  removeEdge(index = this.selectedEdge) {
    if (!Number.isInteger(index) || index < 0 || index >= this.edges.length) return;
    this.edges.splice(index, 1); this.selectedEdge = null; this.emit('remove-edge'); this.checkpoint();
  }

  removeSelected() {
    const removable = new Set([...this.selectedNodes].filter((id) => !this.isTrigger(this.getNode(id))));
    if (!removable.size) { if (this.selectedEdge !== null) this.removeEdge(); return; }
    this.nodes = this.nodes.filter((node) => !removable.has(node.id));
    this.edges = this.edges.filter((edge) => !removable.has(edge.source) && !removable.has(edge.target));
    this.selectedNodes.clear(); this.emit('remove'); this.checkpoint();
  }

  duplicateSelected() {
    const selected = this.nodes.filter((node) => this.selectedNodes.has(node.id) && !this.isTrigger(node));
    if (!selected.length) return;
    const idMap = new Map();
    const copies = selected.map((node) => { const copy = structuredClone(node); copy.id = this.createId(); copy.name = GrupizoI18n.t('automations.editor.dynamic.copy_name', { name: node.name }); copy.position = { x: node.position.x + 36, y: node.position.y + 36 }; idMap.set(node.id, copy.id); return copy; });
    const copiedEdges = this.edges.filter((edge) => idMap.has(edge.source) && idMap.has(edge.target)).map((edge) => ({ ...edge, source: idMap.get(edge.source), target: idMap.get(edge.target) }));
    this.nodes.push(...copies); this.edges.push(...copiedEdges); this.selectedNodes = new Set(copies.map((node) => node.id)); this.emit('duplicate'); this.checkpoint();
  }

  copySelected() {
    const ids = new Set(this.selectedNodes);
    if (!ids.size) return null;
    return {
      nodes: structuredClone(this.nodes.filter((node) => ids.has(node.id) && !this.isTrigger(node))),
      edges: structuredClone(this.edges.filter((edge) => ids.has(edge.source) && ids.has(edge.target))),
    };
  }

  pasteCopied(copied) {
    if (!copied?.nodes?.length) return;
    const idMap = new Map();
    const nodes = copied.nodes.map((original) => {
      const node = structuredClone(original);
      node.id = this.createId(); node.position = { x: node.position.x + 44, y: node.position.y + 44 };
      idMap.set(original.id, node.id); return node;
    });
    const edges = (copied.edges || []).filter((edge) => idMap.has(edge.source) && idMap.has(edge.target)).map((edge) => ({ ...edge, source: idMap.get(edge.source), target: idMap.get(edge.target) }));
    this.nodes.push(...nodes); this.edges.push(...edges); this.selectedNodes = new Set(nodes.map((node) => node.id)); this.selectedEdge = null;
    this.emit('paste'); this.checkpoint();
  }
}
