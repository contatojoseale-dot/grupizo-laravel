import { applyNodeAccent, nodeContainerIconSvg, nodeIconSvg } from './icons.js?v=9';

export class NodePicker {
  constructor(root, catalog, onSelect) {
    this.root = root; this.catalog = catalog; this.onSelect = onSelect; this.pending = null; this.activeContainer = '';
    this.search = root.querySelector('[data-picker-search]'); this.list = root.querySelector('[data-picker-list]'); this.title = root.querySelector('[data-picker-title]'); this.back = root.querySelector('[data-picker-back]');
    root.querySelector('[data-picker-close]')?.addEventListener('click', () => this.close());
    root.addEventListener('pointerdown', (event) => { if (event.target === root) this.close(); });
    this.search?.addEventListener('input', () => this.render());
    this.back?.addEventListener('click', () => { this.activeContainer = ''; this.search.value = ''; this.render(); });
  }

  open(context) { this.pending = context; this.activeContainer = ''; this.root.hidden = false; this.search.value = ''; this.render(); requestAnimationFrame(() => this.search.focus()); }
  close() { this.root.hidden = true; this.pending = null; }

  render() {
    const term = (this.search?.value || '').trim().toLocaleLowerCase('pt-BR'); this.list.replaceChildren();
    const available = Object.entries(this.catalog).filter(([, definition]) => definition.hidden !== true && (definition.trigger !== true || !this.pending?.connection));
    const matches = available.filter(([, definition]) => {
      const keywords = Array.isArray(definition.keywords) ? definition.keywords.join(' ') : '';
      return !term || `${definition.label} ${definition.categoryLabel || definition.category} ${definition.containerLabel || definition.container || ''} ${definition.description} ${keywords}`.toLocaleLowerCase('pt-BR').includes(term);
    });
    this.back.hidden = !this.activeContainer || Boolean(term); this.title.textContent = term ? GrupizoI18n.t('automations.editor.js.resultados') : (this.activeContainer ? (available.find(([, definition]) => definition.container === this.activeContainer)?.[1]?.containerLabel || this.activeContainer) : GrupizoI18n.t('automations.editor.ui.adicionar_no'));

    if (term) {
      this.appendGroup(GrupizoI18n.t('automations.editor.js.resultados'), matches, true);
      return this.ensureContent();
    }
    if (this.activeContainer) {
      const children = available.filter(([, definition]) => definition.container === this.activeContainer);
      const grouped = new Map();
      children.forEach((item) => { const section = item[1].section || GrupizoI18n.t('automations.editor.catalog.google_calendar_create_event.section'); if (!grouped.has(section)) grouped.set(section, []); grouped.get(section).push(item); });
      grouped.forEach((items, section) => this.appendGroup(items[0]?.[1]?.sectionLabel || section, items, false));
      return this.ensureContent();
    }

    const native = available.filter(([, definition]) => !definition.container);
    this.appendGroup(GrupizoI18n.t('automations.editor.js.nodes'), native, false);
    const containers = [...new Set(available.map(([, definition]) => definition.container).filter(Boolean))];
    if (containers.length) {
      const section = document.createElement('section'); section.className = 'node-picker-group'; const heading = document.createElement('h3'); heading.textContent = GrupizoI18n.t('automations.editor.catalog.http_request.section'); section.append(heading);
      containers.forEach((container) => {
        const first = available.find(([, definition]) => definition.container === container);
        const button = document.createElement('button'); button.type = 'button'; button.className = 'node-picker-option is-container';
        button.innerHTML = `<i aria-hidden="true">${nodeContainerIconSvg(container, first?.[0] || '')}</i><span><strong></strong><small></small></span><em>›</em>`;
        button.querySelector('strong').textContent = first?.[1]?.containerLabel || container; button.querySelector('small').textContent = GrupizoI18n.t(available.filter(([, definition]) => definition.container === container).length === 1 ? 'automations.editor.count.operation_one' : 'automations.editor.count.operation_other', { count: available.filter(([, definition]) => definition.container === container).length });
        button.addEventListener('click', () => { this.activeContainer = container; this.render(); }); section.append(button);
      });
      this.list.append(section);
    }
    this.ensureContent();
  }

  appendGroup(label, items, showBreadcrumb) {
    if (!items.length) return;
    const section = document.createElement('section'); section.className = 'node-picker-group'; const heading = document.createElement('h3'); heading.textContent = label; section.append(heading);
    items.forEach(([type, definition]) => {
      const button = document.createElement('button'); button.type = 'button'; button.className = 'node-picker-option'; button.disabled = !definition.executable; button.dataset.nodeType = type;
      applyNodeAccent(button, type);
      button.innerHTML = `<i aria-hidden="true">${nodeIconSvg(type)}</i><span><strong></strong><small></small></span><em></em>`;
      button.querySelector('strong').textContent = showBreadcrumb && definition.container ? `${definition.containerLabel || definition.container} › ${definition.label}` : definition.label;
      button.querySelector('small').textContent = definition.description;
      button.querySelector('em').textContent = definition.executable ? (definition.trigger ? '↻' : '＋') : GrupizoI18n.t('automations.editor.js.em_breve');
      button.addEventListener('click', () => { if (!definition.executable || !this.pending) return; this.onSelect(type, this.pending); this.close(); }); section.append(button);
    });
    this.list.append(section);
  }

  ensureContent() {
    if (this.list.children.length) return;
    const empty = document.createElement('p'); empty.className = 'node-picker-empty'; empty.textContent = GrupizoI18n.t('automations.editor.js.nenhum_node_encontrado_para_esta_busca'); this.list.append(empty);
  }
}
