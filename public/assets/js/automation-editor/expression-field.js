/**
 * Camada visual e de persistência das expressões do editor.
 *
 * O usuário enxerga chips legíveis, enquanto o workflow persiste nodeId,
 * accessor e path. A representação textual continua disponível para edição
 * avançada e é compilada para a AST antes de salvar o rascunho.
 */

const stableReferencePattern = /\{\{\s*\$node\[(["'])([A-Za-z0-9_-]{1,64})\1\]\.(item|first\(\)|last\(\)|all\(\))((?:\.[A-Za-z_][A-Za-z0-9_-]*|\[(?:\d+|["'][^"']+["'])\])*)\s*\}\}/g;

const pathFromText = (value = '') => {
  const path = [];
  value.replace(/\.([A-Za-z_][A-Za-z0-9_-]*)|\[(\d+)|\[(["'])(.*?)\3\]/g, (_, property, index, _quote, quoted) => {
    path.push(property || (index !== undefined ? Number(index) : quoted));
    return '';
  });
  return path;
};

const pathToText = (path = []) => path.map((part) => typeof part === 'number' ? `[${part}]` : `.${part}`).join('');

export const referenceToText = (reference) => {
  const accessor = reference?.accessor === 'first' || reference?.accessor === 'last' || reference?.accessor === 'all'
    ? `${reference.accessor}()`
    : 'item';
  return `{{ $node["${String(reference?.nodeId || '')}"].${accessor}${pathToText(reference?.path || [])} }}`;
};

const normalizedReference = (nodeId, accessor, path) => ({
  type: 'nodeReference',
  nodeId,
  accessor: String(accessor).replace('()', ''),
  path: pathFromText(path),
});

export const parseExpressionText = (rawValue) => {
  const raw = String(rawValue ?? '');
  const parts = [];
  let cursor = 0;
  stableReferencePattern.lastIndex = 0;
  let match;
  while ((match = stableReferencePattern.exec(raw)) !== null) {
    if (match.index > cursor) parts.push({ type: 'text', value: raw.slice(cursor, match.index) });
    parts.push(normalizedReference(match[2], match[3], match[4]));
    cursor = match.index + match[0].length;
  }
  if (cursor < raw.length) parts.push({ type: 'text', value: raw.slice(cursor) });
  const references = parts.filter((part) => part.type === 'nodeReference');
  if (!references.length) return raw;
  if (parts.length === 1) return { mode: 'expression', expression: references[0] };
  return { mode: 'template', parts };
};

export const expressionToText = (value) => {
  if (!value || typeof value !== 'object' || Array.isArray(value)) return String(value ?? '');
  if (value.mode === 'fixed') return String(value.value ?? '');
  if (value.mode === 'expression') return referenceToText(value.expression || {});
  if (value.mode === 'template') return (value.parts || []).map((part) => part?.type === 'text' ? String(part.value ?? '') : referenceToText(part)).join('');
  return String(value ?? '');
};

export const referencesInText = (rawValue) => {
  const references = [];
  const raw = String(rawValue ?? '');
  stableReferencePattern.lastIndex = 0;
  let match;
  while ((match = stableReferencePattern.exec(raw)) !== null) {
    references.push({
      start: match.index,
      end: match.index + match[0].length,
      textual: match[0],
      reference: normalizedReference(match[2], match[3], match[4]),
    });
  }
  return references;
};

const typeOf = (value) => value === null ? 'null' : Array.isArray(value) ? 'array' : typeof value;

export class ExpressionField {
  constructor({ control, state, nodeLogs = [], field = {}, onActivate = null, onDrop = null }) {
    this.control = control;
    this.state = state;
    this.nodeLogs = nodeLogs;
    this.field = field;
    this.onActivate = onActivate;
    this.onDrop = onDrop;
    this.preview = document.createElement('div');
    this.preview.className = 'graph-expression-visual';
    this.preview.tabIndex = 0;
    this.preview.setAttribute('role', 'button');
    this.preview.setAttribute('aria-label', GrupizoI18n.t('automations.editor.js.expressao_visual_pressione_enter_para_editar_o_codigo'));
    this.currentValue = document.createElement('small');
    this.currentValue.className = 'graph-expression-current';
    this.preview.addEventListener('click', () => this.editRaw());
    this.preview.addEventListener('keydown', (event) => { if (event.key === 'Enter' || event.key === ' ') { event.preventDefault(); this.editRaw(); } });
    this.preview.addEventListener('dragover', (event) => {
      if (event.dataTransfer?.types.includes('application/x-grupizo-node-reference') || event.dataTransfer?.types.includes('text/plain')) {
        event.preventDefault();
        this.preview.classList.add('is-token-target');
      }
    });
    this.preview.addEventListener('dragleave', () => this.preview.classList.remove('is-token-target'));
    this.preview.addEventListener('drop', (event) => {
      event.preventDefault();
      this.preview.classList.remove('is-token-target');
      let reference = null;
      try { reference = JSON.parse(event.dataTransfer?.getData('application/x-grupizo-node-reference') || 'null'); } catch {}
      const textual = event.dataTransfer?.getData('text/plain') || '';
      if (textual.startsWith('{{')) this.onDrop?.({ reference, textual });
    });
    this.control.addEventListener('input', () => this.refresh());
    this.control.addEventListener('blur', () => setTimeout(() => this.refresh(), 80));
  }

  mount(shell) {
    this.preview.__refresh = () => this.refresh();
    shell.append(this.preview, this.currentValue);
    this.refresh();
    return this;
  }

  editRaw() {
    this.preview.hidden = true;
    this.currentValue.hidden = true;
    this.control.hidden = false;
    this.control.focus();
    this.onActivate?.();
  }

  refresh() {
    const raw = this.control.value;
    const references = referencesInText(raw);
    if (!references.length || document.activeElement === this.control) {
      this.control.hidden = false;
      this.preview.hidden = true;
      this.currentValue.hidden = true;
      return;
    }
    this.preview.replaceChildren();
    let cursor = 0;
    references.forEach((entry) => {
      if (entry.start > cursor) this.preview.append(document.createTextNode(raw.slice(cursor, entry.start)));
      this.preview.append(this.chip(entry.reference));
      cursor = entry.end;
    });
    if (cursor < raw.length) this.preview.append(document.createTextNode(raw.slice(cursor)));
    this.control.hidden = true;
    this.preview.hidden = false;
    const resolved = this.resolvePreview(raw, references);
    this.currentValue.textContent = resolved.error ? resolved.error : GrupizoI18n.t('automations.editor.expression.preview', { value: resolved.value });
    this.currentValue.classList.toggle('is-error', Boolean(resolved.error));
    this.currentValue.hidden = false;
  }

  chip(reference) {
    const chip = document.createElement('span');
    chip.className = 'graph-variable-chip';
    const node = this.state.getNode(reference.nodeId);
    if (!node) chip.classList.add('is-error');
    const displayPath = (reference.path || []).filter((part, index) => !(index === 0 && part === 'json')).join(' → ') || 'item';
    chip.textContent = `${node?.name || GrupizoI18n.t('automations.editor.js.node_removido')} → ${displayPath}`;
    chip.title = node ? GrupizoI18n.t('automations.editor.expression.reference_id', { id: reference.nodeId }) : GrupizoI18n.t('automations.editor.expression.node_missing', { id: reference.nodeId });
    const badge = document.createElement('em');
    const result = this.resolveReference(reference);
    badge.textContent = result.error ? GrupizoI18n.t('automations.editor.js.erro') : typeOf(result.value);
    chip.append(badge);
    return chip;
  }

  resolvePreview(raw, references) {
    let output = raw;
    for (const entry of references) {
      const resolved = this.resolveReference(entry.reference);
      if (resolved.error) return resolved;
      const value = resolved.value;
      const text = value === null ? 'null' : typeof value === 'object' ? JSON.stringify(value) : String(value);
      output = output.replace(entry.textual, text);
    }
    return { value: output.length > 180 ? `${output.slice(0, 180)}…` : output };
  }

  resolveReference(reference) {
    const node = this.state.getNode(reference.nodeId);
    if (!node) return { error: GrupizoI18n.t('automations.editor.expression.invalid_reference') };
    const log = [...this.nodeLogs].reverse().find((item) => item.node_id === reference.nodeId);
    if (!log) return { error: GrupizoI18n.t('automations.editor.expression.run_previous') };
    let items = [];
    try { items = JSON.parse(log.output_items_json || '[]'); } catch {}
    if (!Array.isArray(items) || !items.length) {
      try { items = [{ json: JSON.parse(log.output_json || '{}') }]; } catch { return { error: GrupizoI18n.t('automations.editor.expression.invalid_json') }; }
    }
    if (reference.accessor === 'all') {
      const values = [];
      for (const item of items) {
        let selected = item;
        for (const segment of reference.path || []) {
          if (selected === null || typeof selected !== 'object' || !(segment in selected)) return { error: GrupizoI18n.t('automations.editor.expression.field_missing', { field: (reference.path || []).join('.') }) };
          selected = selected[segment];
        }
        values.push(selected);
      }
      return { value: values };
    }
    let selected = reference.accessor === 'last' ? items.at(-1) : items[0];
    for (const segment of reference.path || []) {
      if (selected === null || typeof selected !== 'object' || !(segment in selected)) return { error: GrupizoI18n.t('automations.editor.expression.field_missing', { field: (reference.path || []).join('.') }) };
      selected = selected[segment];
    }
    return { value: selected };
  }
}
