const themeTrigger = document.querySelector('[data-theme-trigger]');
const themeMenu = document.querySelector('#sidebar-theme-menu');

if (themeTrigger && themeMenu) {
  const position = () => {
    const triggerRect = themeTrigger.getBoundingClientRect();
    const profileMenu = document.querySelector('[data-sidebar-profile-menu]');
    const profileRect = profileMenu?.matches(':popover-open') ? profileMenu.getBoundingClientRect() : triggerRect;
    const width = themeMenu.offsetWidth;
    const height = themeMenu.offsetHeight;
    const inset = 8;
    const gap = 8;
    const roomOnRight = profileRect.right + gap + width <= window.innerWidth - inset;
    const roomOnLeft = profileRect.left - gap - width >= inset;
    const besideProfile = window.innerWidth > 960 && (roomOnRight || roomOnLeft);
    const left = besideProfile
      ? (roomOnRight ? profileRect.right + gap : profileRect.left - width - gap)
      : Math.max(inset, Math.min(triggerRect.left, window.innerWidth - width - inset));
    const top = besideProfile
      ? triggerRect.top + (triggerRect.height / 2) - (height / 2)
      : profileRect.top - height - gap;
    themeMenu.classList.toggle('opens-left', besideProfile && !roomOnRight);
    themeMenu.classList.toggle('is-stacked', !besideProfile);
    themeMenu.style.left = `${Math.round(Math.max(inset, Math.min(left, window.innerWidth - width - inset)))}px`;
    themeMenu.style.top = `${Math.round(Math.max(inset, Math.min(top, window.innerHeight - height - inset)))}px`;
  };
  const close = () => { if (themeMenu.matches(':popover-open')) themeMenu.hidePopover(); };
  themeMenu.addEventListener('toggle', (event) => {
    themeTrigger.setAttribute('aria-expanded', String(event.newState === 'open'));
    if (event.newState === 'open') {
      position();
      themeMenu.querySelector('[aria-checked="true"]')?.focus();
    }
  });
  themeMenu.addEventListener('keydown', (event) => {
    if (event.key === 'Escape') { event.preventDefault(); close(); themeTrigger.focus(); return; }
    const buttons = [...themeMenu.querySelectorAll('button:not(:disabled)')];
    if (!buttons.length || !['ArrowDown', 'ArrowUp', 'Home', 'End'].includes(event.key)) return;
    event.preventDefault();
    const index = buttons.indexOf(document.activeElement);
    const next = event.key === 'Home' ? 0 : event.key === 'End' ? buttons.length - 1 : (index + (event.key === 'ArrowUp' ? -1 : 1) + buttons.length) % buttons.length;
    buttons[next].focus();
  });
  window.addEventListener('resize', close);
}

document.querySelectorAll('[data-theme-form]').forEach((form) => {
  let saving = false;
  form.addEventListener('submit', async (event) => {
    event.preventDefault();
    if (saving) return;
    const requestedTheme = event.submitter?.value;
    if (!['dark', 'sky'].includes(requestedTheme)) return;
    const previousTheme = document.documentElement.dataset.theme || 'dark';
    const data = new FormData(form);
    data.set('theme', requestedTheme);
    const error = form.parentElement.querySelector('[data-theme-error]');
    saving = true;
    form.setAttribute('aria-busy', 'true');
    if (error) error.hidden = true;
    document.documentElement.classList.add('theme-is-switching');
    document.documentElement.dataset.theme = requestedTheme;
    document.querySelector('meta[name="color-scheme"]')?.setAttribute('content', requestedTheme === 'sky' ? 'light' : 'dark');
    try {
      const response = await fetch(form.action, { method: 'POST', body: data, credentials: 'same-origin', keepalive: true, headers: { Accept: 'application/json' } });
      const result = await response.json().catch(() => null);
      if (!response.ok || !result?.ok) throw new Error(result?.error || 'Unable to save theme.');
      form.querySelectorAll('[role="menuitemradio"]').forEach((button) => {
        const active = button.value === requestedTheme;
        button.setAttribute('aria-checked', String(active));
        const mark = button.querySelector('span');
        if (mark) mark.textContent = active ? '✓' : '';
      });
      themeTrigger.setAttribute('aria-label', `${themeMenu.querySelector(':scope > strong')?.textContent || 'Appearance'}: ${event.submitter.textContent.trim()}`);
      themeMenu.hidePopover();
      document.dispatchEvent(new CustomEvent('grupizo:themechange', { detail: { theme: requestedTheme } }));
    } catch (exception) {
      document.documentElement.dataset.theme = previousTheme;
      document.querySelector('meta[name="color-scheme"]')?.setAttribute('content', previousTheme === 'sky' ? 'light' : 'dark');
      if (error) { error.textContent = exception.message || 'Unable to save theme.'; error.hidden = false; }
    } finally {
      saving = false;
      form.removeAttribute('aria-busy');
      window.setTimeout(() => document.documentElement.classList.remove('theme-is-switching'), 240);
    }
  });
});
