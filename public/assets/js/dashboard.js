// Native popovers escape card clipping and retain the existing action handlers.
document.querySelectorAll('[data-card-action-menu]').forEach((container, index) => {
  const actions = [...container.querySelectorAll(':scope > button')];
  if (!actions.length || !('showPopover' in HTMLElement.prototype)) return;
  const trigger = document.createElement('button');
  trigger.type = 'button';
  trigger.className = 'card-action-menu-trigger';
  trigger.setAttribute('aria-label', container.dataset.menuLabel);
  trigger.setAttribute('aria-haspopup', 'menu');
  trigger.setAttribute('aria-expanded', 'false');
  trigger.innerHTML = '<svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="5" cy="12" r="1.5"/><circle cx="12" cy="12" r="1.5"/><circle cx="19" cy="12" r="1.5"/></svg>';
  const panel = document.createElement('div');
  panel.id = `card-action-menu-${index}`;
  panel.className = 'card-action-menu-panel';
  panel.setAttribute('popover', 'auto');
  panel.setAttribute('role', 'menu');
  trigger.setAttribute('aria-controls', panel.id);
  actions.forEach(action => {
    action.setAttribute('role', 'menuitem');
    const label = document.createElement('span');
    label.textContent = action.dataset.menuActionLabel || (action.classList.contains('is-danger') ? container.dataset.removeLabel : container.dataset.configureLabel);
    action.append(label);
    panel.append(action);
    action.addEventListener('click', () => panel.hidePopover());
  });
  container.append(trigger, panel);
  const position = () => {
    const rect = trigger.getBoundingClientRect();
    const panelWidth = panel.offsetWidth || 184;
    panel.style.left = `${Math.max(8, Math.min(rect.right - panelWidth, innerWidth - panelWidth - 8))}px`;
    panel.style.top = `${Math.max(8, Math.min(rect.bottom + 5, innerHeight - panel.offsetHeight - 8))}px`;
  };
  trigger.addEventListener('click', () => {
    if (panel.matches(':popover-open')) panel.hidePopover();
    else { panel.showPopover(); position(); }
  });
  panel.addEventListener('toggle', () => trigger.setAttribute('aria-expanded', String(panel.matches(':popover-open'))));
  panel.addEventListener('keydown', event => {
    if (event.key === 'Escape') {
      event.preventDefault();
      panel.hidePopover();
      trigger.focus();
      return;
    }
    if (!['ArrowDown', 'ArrowUp', 'Home', 'End'].includes(event.key)) return;
    event.preventDefault();
    const enabled = actions.filter(action => !action.disabled);
    if (!enabled.length) return;
    const current = enabled.indexOf(document.activeElement);
    const next = event.key === 'Home' ? 0 : event.key === 'End' ? enabled.length - 1 : (current + (event.key === 'ArrowUp' ? -1 : 1) + enabled.length) % enabled.length;
    enabled[next].focus();
  });
  trigger.addEventListener('keydown', event => {
    if (event.key === 'Escape' && panel.matches(':popover-open')) {
      event.preventDefault();
      panel.hidePopover();
      return;
    }
    if (event.key !== 'ArrowDown') return;
    event.preventDefault();
    if (!panel.matches(':popover-open')) { panel.showPopover(); position(); }
    actions.find(action => !action.disabled)?.focus();
  });
  window.addEventListener('resize', () => { if (panel.matches(':popover-open')) position(); });
  window.addEventListener('scroll', () => { if (panel.matches(':popover-open')) position(); }, {passive:true,capture:true});
});

document.querySelectorAll('[data-floating-field]').forEach((field) => {
  const input = field.querySelector('[data-floating-field-input]');
  if (!(input instanceof HTMLInputElement)) return;

  const syncFilledState = () => {
    field.dataset.filled = input.value.length > 0 ? 'true' : 'false';
  };

  ['input', 'change', 'search'].forEach((eventName) => input.addEventListener(eventName, syncFilledState));
  window.addEventListener('pageshow', syncFilledState);
  syncFilledState();
});

document.querySelectorAll('[data-overview-filters]').forEach((form) => {
  const period = form.querySelector('[data-overview-period]');
  const dates = form.querySelector('[data-overview-custom]');
  const campaign = form.querySelector('[data-overview-campaign]');
  const submitter = form.querySelector('button[type=submit]');
  const updateDates = () => { if (dates) dates.hidden = period?.value !== 'custom'; };
  period?.addEventListener('change', () => {
    updateDates();
    if (period.value !== 'custom') form.requestSubmit(submitter ?? undefined);
  });
  campaign?.addEventListener('change', () => form.requestSubmit(submitter ?? undefined));
  updateDates();
});

document.querySelectorAll('[data-overview-chart]').forEach((chart) => {
  const svg = chart.querySelector('svg');
  const tooltip = chart.querySelector('[data-overview-chart-tooltip]');
  if (!svg || !tooltip) return;
  const points = [...svg.querySelectorAll('.overview-chart-point.is-entries')];
  if (!points.length) return;
  const show = (point, x) => {
    tooltip.textContent = `${point.dataset.chartDate} · ${chart.dataset.entryLabel}: ${point.dataset.chartEntries} · ${chart.dataset.exitLabel}: ${point.dataset.chartExits}`;
    tooltip.hidden = false;
    tooltip.style.left = `${Math.max(8, Math.min(x + chart.scrollLeft + 12, chart.scrollWidth - tooltip.offsetWidth - 8))}px`;
  };
  svg.addEventListener('pointermove', (event) => {
    if (event.pointerType === 'touch') return;
    const bounds = svg.getBoundingClientRect();
    const x = event.clientX - bounds.left;
    const svgX = x * 1080 / bounds.width;
    const index = Math.max(0, Math.min(points.length - 1, Math.round((svgX - 44) * (points.length - 1) / 1012)));
    show(points[index], x);
  });
  svg.addEventListener('pointerdown', (event) => {
    if (event.pointerType !== 'touch') return;
    const bounds = svg.getBoundingClientRect();
    const x = event.clientX - bounds.left;
    const index = Math.max(0, Math.min(points.length - 1, Math.round(((x * 1080 / bounds.width) - 44) * (points.length - 1) / 1012)));
    show(points[index], x);
  });
  svg.addEventListener('pointerleave', () => { tooltip.hidden = true; });
  svg.addEventListener('focusin', (event) => {
    const point = event.target.closest?.('.overview-chart-point');
    if (!point) return;
    const x = Number(point.getAttribute('cx')) * svg.getBoundingClientRect().width / 1080;
    show(point, x);
  });
  svg.addEventListener('focusout', () => { tooltip.hidden = true; });
});

document.querySelectorAll('[data-sidebar]').forEach((sidebar) => {
  const toggle = sidebar.querySelector('[data-sidebar-toggle]');
  if (!toggle) return;

  const tooltip = document.createElement('div');
  tooltip.className = 'sidebar-floating-tooltip';
  tooltip.setAttribute('role', 'tooltip');
  tooltip.setAttribute('aria-hidden', 'true');
  document.body.append(tooltip);

  let activeTooltipTarget = null;
  // O menu vira trilho de ícones até 960px (mesma quebra do dashboard-shell.css); lá os rótulos somem e a dica aparece.
  const railMedia = window.matchMedia('(max-width: 960px)');
  const tooltipMedia = window.matchMedia('(hover: hover) and (pointer: fine)');
  const tooltipTargets = sidebar.querySelectorAll('nav a, .sidebar-client-switcher, .sidebar-profile-trigger');
  const profileTrigger = sidebar.querySelector('[data-sidebar-profile-trigger]');
  const profileMenu = document.querySelector('[data-sidebar-profile-menu]');

  const hideTooltip = () => {
    activeTooltipTarget = null;
    tooltip.classList.remove('is-visible');
    tooltip.setAttribute('aria-hidden', 'true');
  };

  const positionTooltip = (target) => {
    const targetBounds = target.getBoundingClientRect();
    const sidebarBounds = sidebar.getBoundingClientRect();
    const gap = 10;
    const viewportInset = 10;
    const left = Math.min(sidebarBounds.right + gap, window.innerWidth - tooltip.offsetWidth - viewportInset);
    const top = Math.min(
      window.innerHeight - tooltip.offsetHeight - viewportInset,
      Math.max(viewportInset, targetBounds.top + ((targetBounds.height - tooltip.offsetHeight) / 2)),
    );

    tooltip.style.left = `${Math.round(left)}px`;
    tooltip.style.top = `${Math.round(top)}px`;
  };

  const showTooltip = (target) => {
    const compact = sidebar.classList.contains('is-collapsed') || railMedia.matches;
    if (!compact || !tooltipMedia.matches) return;

    const label = target.dataset.sidebarTooltip;
    if (!label) return;

    activeTooltipTarget = target;
    tooltip.textContent = label;
    tooltip.setAttribute('aria-hidden', 'false');
    tooltip.classList.remove('is-visible');
    positionTooltip(target);
    tooltip.getBoundingClientRect();
    if (activeTooltipTarget === target) tooltip.classList.add('is-visible');
  };

  tooltipTargets.forEach((target) => {
    const visibleLabel = target.querySelector('.sidebar-nav-label, .sidebar-plan-label strong, .sidebar-client-copy strong')?.textContent?.trim();
    const label = target.dataset.sidebarTooltip || target.getAttribute('aria-label') || target.getAttribute('title') || visibleLabel;
    if (!label) return;

    target.dataset.sidebarTooltip = label;
    target.removeAttribute('title');
    target.addEventListener('pointerenter', () => showTooltip(target));
    target.addEventListener('pointerleave', hideTooltip);
    target.addEventListener('focus', () => showTooltip(target));
    target.addEventListener('blur', hideTooltip);
  });

  const storageKey = 'grupizo.sidebar.collapsed';
  const profileItems = () => [...(profileMenu?.querySelectorAll('[role="menuitem"]') || [])].filter((item) => !item.disabled);
  const profileMenuOpen = () => profileMenu?.matches(':popover-open') || false;
  const positionProfileMenu = () => {
    if (!profileTrigger || !profileMenu || !profileMenuOpen()) return;
    const triggerBounds = profileTrigger.getBoundingClientRect();
    const sidebarBounds = sidebar.getBoundingClientRect();
    const menuBounds = profileMenu.getBoundingClientRect();
    const inset = 8;
    const gap = 10;
    const sideOpening = sidebar.classList.contains('is-collapsed') || railMedia.matches;
    const left = sideOpening
      ? Math.min(sidebarBounds.right + gap, window.innerWidth - menuBounds.width - inset)
      : Math.min(Math.max(inset, triggerBounds.left), window.innerWidth - menuBounds.width - inset);
    const top = sideOpening
      ? Math.min(window.innerHeight - menuBounds.height - inset, Math.max(inset, triggerBounds.bottom - menuBounds.height))
      : Math.max(inset, triggerBounds.top - menuBounds.height - gap);
    profileMenu.classList.toggle('is-side-opening', sideOpening);
    profileMenu.style.left = `${Math.round(left)}px`;
    profileMenu.style.top = `${Math.round(top)}px`;
  };
  const closeProfileMenu = (restoreFocus = false) => {
    if (!profileMenu || !profileMenuOpen()) return;
    profileMenu.hidePopover();
    profileTrigger?.setAttribute('aria-expanded', 'false');
    if (restoreFocus) profileTrigger?.focus();
  };
  const openProfileMenu = () => {
    if (!profileMenu || !profileTrigger || profileMenuOpen()) return;
    hideTooltip();
    profileMenu.showPopover();
    profileTrigger.setAttribute('aria-expanded', 'true');
    positionProfileMenu();
    window.requestAnimationFrame(() => profileItems()[0]?.focus());
  };
  const setCollapsed = (collapsed) => {
    hideTooltip();
    closeProfileMenu();
    sidebar.classList.toggle('is-collapsed', collapsed);
    toggle.setAttribute('aria-expanded', String(!collapsed));
    const label = collapsed ? GrupizoI18n.t('sidebar.expand_menu') : GrupizoI18n.t('sidebar.collapse_menu');
    toggle.setAttribute('aria-label', label);
    toggle.setAttribute('title', label);
  };

  try {
    setCollapsed(window.localStorage.getItem(storageKey) === 'true');
  } catch {
    setCollapsed(false);
  }

  window.requestAnimationFrame(() => {
    window.requestAnimationFrame(() => sidebar.classList.add('is-ready'));
  });

  toggle.addEventListener('click', () => {
    const collapsed = !sidebar.classList.contains('is-collapsed');
    setCollapsed(collapsed);
    try {
      window.localStorage.setItem(storageKey, String(collapsed));
    } catch {
      // The menu remains functional if the browser blocks local storage.
    }
  });

  profileTrigger?.addEventListener('click', () => {
    if (profileMenuOpen()) closeProfileMenu(true);
    else openProfileMenu();
  });
  profileMenu?.addEventListener('toggle', (event) => {
    const open = event.newState === 'open';
    profileTrigger?.setAttribute('aria-expanded', String(open));
    if (open) positionProfileMenu();
  });
  profileMenu?.addEventListener('keydown', (event) => {
    if (event.key === 'Escape') {
      event.preventDefault();
      closeProfileMenu(true);
      return;
    }
    if (!['ArrowDown', 'ArrowUp', 'Home', 'End'].includes(event.key)) return;
    const items = profileItems();
    if (!items.length) return;
    event.preventDefault();
    const current = items.indexOf(document.activeElement);
    const next = event.key === 'Home' ? 0 : event.key === 'End' ? items.length - 1 : (current + (event.key === 'ArrowUp' ? -1 : 1) + items.length) % items.length;
    items[next].focus();
  });
  document.addEventListener('pointerdown', (event) => {
    if (!profileMenuOpen() || profileMenu?.contains(event.target) || profileTrigger?.contains(event.target) || document.querySelector('#sidebar-language-menu')?.contains(event.target) || document.querySelector('#sidebar-theme-menu')?.contains(event.target)) return;
    closeProfileMenu();
  });

  sidebar.addEventListener('scroll', hideTooltip, { passive: true });
  sidebar.querySelector('.sidebar-navigation-scroll')?.addEventListener('scroll', hideTooltip, { passive: true });
  window.addEventListener('resize', () => { hideTooltip(); positionProfileMenu(); }, { passive: true });
});

const clientContextDialog = document.querySelector('[data-client-context-dialog]');
const clientContextAddDialog = document.querySelector('[data-client-context-add-dialog]');
const clientContextEditDialog = document.querySelector('[data-client-context-edit-dialog]');
const clientContextDeleteDialog = document.querySelector('[data-client-context-delete-dialog]');

const openClientDialog = (dialog) => {
  if (!dialog || dialog.open) return;
  dialog.showModal();
  if (dialog !== clientContextDialog) return;
  const active = document.activeElement;
  if (active === dialog || active?.classList.contains('client-context-list')) {
    const target = dialog.querySelector('.client-context-select[aria-current="true"], .client-context-select, [data-client-context-add], [data-client-context-close]');
    if (target instanceof HTMLElement) target.focus({ preventScroll: true });
  }
};

document.querySelectorAll('[data-client-context-open]').forEach((button) => button.addEventListener('click', () => openClientDialog(clientContextDialog)));
document.querySelectorAll('[data-client-context-close]').forEach((button) => button.addEventListener('click', () => clientContextDialog?.close()));

document.querySelectorAll('[data-client-context-add]').forEach((button) => button.addEventListener('click', () => {
  clientContextDialog?.close();
  openClientDialog(clientContextAddDialog);
  window.setTimeout(() => clientContextAddDialog?.querySelector('input[name="client_name"]')?.focus(), 30);
}));

document.querySelectorAll('[data-client-context-edit]').forEach((button) => button.addEventListener('click', () => {
  const idInput = clientContextEditDialog?.querySelector('[data-client-context-edit-id]');
  const nameInput = clientContextEditDialog?.querySelector('[data-client-context-edit-name]');
  if (idInput) idInput.value = button.dataset.clientId || '';
  if (nameInput) nameInput.value = button.dataset.clientName || '';
  clientContextDialog?.close();
  openClientDialog(clientContextEditDialog);
  window.setTimeout(() => nameInput?.focus(), 30);
}));

document.querySelectorAll('[data-client-context-delete]').forEach((button) => button.addEventListener('click', () => {
  const idInput = clientContextDeleteDialog?.querySelector('[data-client-context-delete-id]');
  const name = clientContextDeleteDialog?.querySelector('[data-client-context-delete-name]');
  if (idInput) idInput.value = button.dataset.clientId || '';
  if (name) name.textContent = button.dataset.clientName || GrupizoI18n.t('sidebar.clients.this_client');
  clientContextDialog?.close();
  openClientDialog(clientContextDeleteDialog);
}));

document.querySelectorAll('[data-client-context-form-close]').forEach((button) => button.addEventListener('click', () => {
  const dialog = button.closest('dialog');
  dialog?.close();
  openClientDialog(clientContextDialog);
}));

if (clientContextDialog?.dataset.selectionRequired === 'true') {
  clientContextDialog.addEventListener('cancel', (event) => event.preventDefault());
  window.requestAnimationFrame(() => openClientDialog(clientContextDialog));
}

document.querySelectorAll('[data-client-context-toast]').forEach((toast) => {
  const close = () => toast.remove();
  toast.querySelector('[data-client-context-toast-close]')?.addEventListener('click', close);
  window.setTimeout(() => {
    toast.classList.add('is-leaving');
    window.setTimeout(close, 220);
  }, 4200);
});
