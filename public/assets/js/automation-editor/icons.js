/**
 * Biblioteca SVG do editor.
 *
 * Os desenhos ficam separados do canvas e das regras de cada node. Assim um
 * ícone pode ser refinado sem alterar conexões, executor ou formulários.
 */
const drawings = {
  'trigger.manual': '<path d="m8 5 11 7-11 7z"/>',
  'trigger.community_member_joined': '<circle cx="9" cy="8" r="3"/><path d="M3.5 19c.5-4 2.3-6 5.5-6s5 2 5.5 6M18 7v6M15 10h6"/>',
  'trigger.community_member_left': '<circle cx="9" cy="8" r="3"/><path d="M3.5 19c.5-4 2.3-6 5.5-6s5 2 5.5 6M15 10h6"/>',
  'trigger.contact_created': '<path d="M5 4h14v16H5zM9 9h6M9 13h4"/><path d="M18 15v6M15 18h6"/>',
  'trigger.whatsapp_disconnected': '<path d="M20 11.5a8 8 0 0 1-11.8 7L4 20l1.5-4.1A8 8 0 0 1 17 5"/><path d="m4 4 16 16"/>',
  'trigger.schedule': '<circle cx="12" cy="12" r="8"/><path d="M12 7v5l3 2"/>',
  'trigger.webhook': '<path d="M7 7h5V2M17 17h-5v5"/><path d="M5 12a7 7 0 0 1 11-5M19 12a7 7 0 0 1-11 5"/>',
  'trigger.whatsapp_message_received': '<path d="M20 11.5a8 8 0 0 1-11.8 7L4 20l1.5-4.1A8 8 0 1 1 20 11.5Z"/><path d="M8 9h8M8 12h5"/>',
  'contact.save': '<circle cx="9" cy="8" r="3"/><path d="M3.5 19c.5-4 2.3-6 5.5-6 1.4 0 2.5.4 3.4 1.1M18 13v6M15 16h6"/>',
  'contact.find': '<circle cx="9" cy="8" r="3"/><path d="M3 19c.6-4 2.6-6 6-6 2.2 0 3.8.8 4.8 2.2M17 17l4 4M18 13a4 4 0 1 0 0 8 4 4 0 0 0 0-8z"/>',
  'contact.exists': '<circle cx="10" cy="9" r="4"/><path d="M3.5 20c.6-4 2.7-6 6.5-6 1.9 0 3.4.5 4.5 1.5M17 17l2 2 4-5"/>',
  'tag.add': '<path d="M3 12 12 3h7v7l-9 9z"/><circle cx="16" cy="7" r="1"/><path d="M16 14v6M13 17h6"/>',
  'tag.remove': '<path d="M3 12 12 3h7v7l-9 9z"/><circle cx="16" cy="7" r="1"/><path d="M13 17h6"/>',
  'community.member': '<circle cx="8" cy="9" r="3"/><circle cx="17" cy="10" r="2.5"/><path d="M2.5 20c.4-4 2.2-6 5.5-6s5.1 2 5.5 6M14 15c3.8-.6 6 .9 6.5 4"/>',
  'community.is_admin': '<path d="m12 3 7 3v5c0 4.5-2.5 7.5-7 10-4.5-2.5-7-5.5-7-10V6z"/><path d="m9 12 2 2 4-5"/>',
  'community.list_members': '<circle cx="8" cy="8" r="3"/><circle cx="17" cy="9" r="2"/><path d="M3 20c.4-4 2.2-6 5-6s4.6 2 5 6M14 15h7M14 18h7"/>',
  'whatsapp.connected': '<path d="M20 11.5a8 8 0 0 1-11.8 7L4 20l1.5-4.1A8 8 0 1 1 20 11.5Z"/><path d="m9 12 2 2 4-5"/>',
  'whatsapp.send': '<path d="M20 11.5a8 8 0 0 1-11.8 7L4 20l1.5-4.1A8 8 0 1 1 20 11.5Z"/><path d="m8 12 8-4-3 8-1.5-2.5z"/>',
  'whatsapp.send_group': '<path d="M20 11.5a8 8 0 0 1-11.8 7L4 20l1.5-4.1A8 8 0 1 1 20 11.5Z"/><circle cx="10" cy="10" r="2"/><circle cx="15" cy="10" r="1.6"/><path d="M7 16c.3-2.3 1.5-3.5 3-3.5s2.7 1.2 3 3.5M14 13.5c1.8 0 2.8.9 3 2.5"/>',
  'whatsapp.send_community': '<path d="M20 11.5a8 8 0 0 1-11.8 7L4 20l1.5-4.1A8 8 0 1 1 20 11.5Z"/><path d="m8 13 7-3v6l-7-3zM15 12l2-1v4l-2-1"/>',
  'logic.if': '<path d="M5 4v5c0 2 1 3 3 3h10M11 12c0 4 2 6 7 6"/><path d="m15 8 4 4-4 4M15 15l4 3-4 3"/>',
  'logic.switch': '<path d="M4 6h7M4 12h12M4 18h7"/><circle cx="14" cy="6" r="2"/><circle cx="19" cy="12" r="2"/><circle cx="14" cy="18" r="2"/>',
  'logic.filter': '<path d="M4 5h16l-6 7v6l-4 2v-8z"/>',
  'logic.loop': '<path d="M17 2l4 4-4 4"/><path d="M3 11V9a3 3 0 0 1 3-3h15M7 22l-4-4 4-4"/><path d="M21 13v2a3 3 0 0 1-3 3H3"/>',
  'logic.wait': '<circle cx="12" cy="13" r="8"/><path d="M9 2h6M12 5v8l4 2"/>',
  'logic.wait_until': '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M7 2v6M17 2v6M3 10h18M12 13v4l3 1"/>',
  'logic.rate_limit': '<path d="M5 18a8 8 0 1 1 14 0"/><path d="m12 13 4-4M8 18h8"/>',
  'logic.deduplicate': '<rect x="4" y="4" width="11" height="11" rx="2"/><rect x="9" y="9" width="11" height="11" rx="2"/>',
  'logic.noop': '<path d="M4 12h14M14 8l4 4-4 4"/><circle cx="5" cy="12" r="2"/>',
  'logic.stop': '<path d="m8 3-5 5v8l5 5h8l5-5V8l-5-5z"/><path d="M12 7v6M12 17h.01"/>',
  'data.edit_fields': '<path d="M4 5h16M4 12h16M4 19h16M8 3v4M15 10v4M11 17v4"/>',
  'data.merge': '<path d="M4 5h4c3 0 4 3 4 7s1 7 4 7h4"/><path d="M4 19h4c2 0 3-1.5 3.5-4M16 2l4 3-4 3M16 16l4 3-4 3"/>',
  'data.set_variable': '<path d="M5 6h14v12H5zM8 10h3M8 14h8"/>',
  'data.format_phone': '<path d="M7 3h3l2 5-2 2c1.3 2.5 2.9 4.1 5.4 5.4l2-2 4.6 2v3c0 1.5-1 2.5-2.5 2.5C10.5 20.5 3.5 13.5 3 5.5 3 4 4 3 5.5 3z"/>',
  'data.format_text': '<path d="M5 5h14M12 5v14M8 19h8"/>',
  'data.format_date': '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M7 2v6M17 2v6M3 10h18M7 14h3M14 14h3M7 18h3"/>',
  'data.format_number': '<path d="M7 4 5 20M15 4l-2 16M3 9h17M2 15h17"/>',
  'data.math': '<path d="M5 7h5M7.5 4.5v5M14 6h5M14 17h5M16.5 14.5v.01M16.5 19.5v.01M5 15l5 5M10 15l-5 5"/>',
  'data.json_parse': '<path d="M9 4c-2 0-3 1-3 3v3c0 1-.7 2-2 2 1.3 0 2 1 2 2v3c0 2 1 3 3 3M15 4c2 0 3 1 3 3v3c0 1 .7 2 2 2-1.3 0-2 1-2 2v3c0 2-1 3-3 3"/>',
  'data.unique_id': '<path d="M8 3 6 21M18 3l-2 18M3 9h18M2 15h18"/>',
  'webhook.send': '<path d="M7 7h5V2M17 17h-5v5"/><path d="M5 12a7 7 0 0 1 11-5M19 12a7 7 0 0 1-11 5"/><path d="m14 9 5 3-5 3"/>',
  'webhook.respond': '<path d="M17 7h-5V2M7 17h5v5"/><path d="M19 12A7 7 0 0 0 8 7M5 12a7 7 0 0 0 11 5"/><path d="m10 9-5 3 5 3"/>',
  'http.request': '<circle cx="12" cy="12" r="9"/><path d="M3 12h18M12 3c3 3 3 15 0 18M12 3c-3 3-3 15 0 18"/>',
  'google.sheets_add_row': '<rect x="4" y="3" width="16" height="18" rx="2"/><path d="M4 9h16M10 9v12M15 13v5M12.5 15.5h5"/>',
  'google.calendar_create_event': '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M7 2v6M17 2v6M3 10h18M12 13v6M9 16h6"/>',
};

const fallback = '<rect x="4" y="4" width="16" height="16" rx="3"/><path d="M8 12h8M12 8v8"/>';

/* Ícones fornecidos para os nodes principais. O sprite mantém currentColor,
   permitindo que canvas, catálogo e modal usem a mesma identidade cromática. */
const suppliedSprites = {
  'trigger.manual': 'manual-trigger',
  'trigger.webhook': 'webhook',
  'webhook.send': 'webhook',
  'webhook.respond': 'webhook',
  'contact.save': 'save-contact',
  'logic.if': 'if-else',
  'logic.switch': 'switch',
  'logic.deduplicate': 'deduplicate',
  'logic.noop': 'no-operation',
  'data.merge': 'merge',
  'data.format_phone': 'format-text',
  'data.format_text': 'format-text',
  'data.format_date': 'format-text',
  'data.format_number': 'format-text',
  'http.request': 'http-request',
};

const suppliedImages = {
  'trigger.whatsapp_message_received': '/assets/icons/automation/whatsapp.svg',
  'trigger.community_member_joined': '/assets/icons/automation/whatsapp.svg',
  'trigger.community_member_left': '/assets/icons/automation/whatsapp.svg',
  'whatsapp.connected': '/assets/icons/automation/whatsapp.svg',
  'whatsapp.send': '/assets/icons/automation/whatsapp.svg',
  'whatsapp.send_group': '/assets/icons/automation/whatsapp.svg',
  'whatsapp.send_community': '/assets/icons/automation/whatsapp.svg',
  'google.sheets_add_row': '/assets/icons/automation/google-sheets.webp',
  'google.calendar_create_event': '/assets/icons/automation/google-calendar.webp',
};

const containerIcons = {
  Grupizo: { image: '/assets/brand/app-icon.svg', className: 'is-grupizo-brand' },
  WhatsApp: { image: '/assets/icons/automation/whatsapp.svg' },
  Formatar: { sprite: 'format-text' },
};

/* Paleta exclusiva dos nodes nativos. Integrações mantêm suas marcas. */
const nodeAccents = {
  'trigger.manual': '#a78bfa',
  'trigger.schedule': '#38bdf8',
  'trigger.webhook': '#f472b6',
  'logic.if': '#fbbf24',
  'logic.switch': '#fb923c',
  'logic.filter': '#34d399',
  'logic.loop': '#818cf8',
  'logic.wait': '#2dd4bf',
  'logic.wait_until': '#14b8a6',
  'logic.rate_limit': '#fb7185',
  'logic.deduplicate': '#a3e635',
  'logic.noop': '#94a3b8',
  'logic.stop': '#ef4444',
  'data.edit_fields': '#60a5fa',
  'data.merge': '#c084fc',
  'data.math': '#f59e0b',
  'data.json_parse': '#22d3ee',
  'http.request': '#f97316',
};

const imageMarkup = (source, className = '') => `<img class="node-icon-image ${className}" src="${source}" alt="" aria-hidden="true" draggable="false" decoding="async">`;
const spriteMarkup = (symbol, className = '') => `<svg class="${className}" viewBox="0 0 24 24" aria-hidden="true"><use href="/assets/icons/automation/node-icons.svg?v=1#${symbol}"></use></svg>`;

export const nodeIconSvg = (type, className = '') => {
  if (suppliedImages[type]) return imageMarkup(suppliedImages[type], className);
  if (suppliedSprites[type]) return spriteMarkup(suppliedSprites[type], className);
  return `<svg class="${className}" viewBox="0 0 24 24" aria-hidden="true">${drawings[type] || fallback}</svg>`;
};

export const nodeContainerIconSvg = (container, fallbackType = '', className = '') => {
  const icon = containerIcons[container];
  const iconClassName = [icon?.className, className].filter(Boolean).join(' ');
  if (icon?.image) return imageMarkup(icon.image, iconClassName);
  if (icon?.sprite) return spriteMarkup(icon.sprite, className);
  return nodeIconSvg(fallbackType, className);
};

export const applyNodeAccent = (element, type) => {
  if (!element) return;
  const accent = nodeAccents[type] || '';
  element.classList.toggle('has-node-accent', Boolean(accent));
  if (accent) element.style.setProperty('--node-type-accent', accent);
  else element.style.removeProperty('--node-type-accent');
};
