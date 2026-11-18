const localeTrigger = document.querySelector('[data-locale-trigger]');
const localeMenu = document.querySelector('#sidebar-language-menu');
if (localeTrigger && localeMenu) {
  const position = () => {
    const triggerRect = localeTrigger.getBoundingClientRect();
    const profileMenu = document.querySelector('[data-sidebar-profile-menu]');
    const profileRect = profileMenu?.matches(':popover-open') ? profileMenu.getBoundingClientRect() : triggerRect;
    const width = localeMenu.offsetWidth;
    const height = localeMenu.offsetHeight;
    const inset = 8;
    const gap = 8;
    const roomOnRight = profileRect.right + gap + width <= window.innerWidth - inset;
    const roomOnLeft = profileRect.left - gap - width >= inset;
    const besideProfile = window.innerWidth > 760 && (roomOnRight || roomOnLeft);
    const left = besideProfile
      ? (roomOnRight ? profileRect.right + gap : profileRect.left - width - gap)
      : Math.max(inset, Math.min(triggerRect.left, window.innerWidth - width - inset));
    const centeredTop = triggerRect.top + (triggerRect.height / 2) - (height / 2);
    const fallbackTop = profileRect.top - height - gap;
    const top = besideProfile ? centeredTop : fallbackTop;
    localeMenu.classList.toggle('opens-left', besideProfile && !roomOnRight);
    localeMenu.classList.toggle('is-stacked', !besideProfile);
    localeMenu.style.left = `${Math.round(Math.max(inset, Math.min(left, window.innerWidth - width - inset)))}px`;
    localeMenu.style.top = `${Math.round(Math.max(inset, Math.min(top, window.innerHeight - height - inset)))}px`;
  };
  const close = () => { if (localeMenu.matches(':popover-open')) localeMenu.hidePopover(); };
  localeMenu.addEventListener('toggle', (event) => {
    localeTrigger.setAttribute('aria-expanded', String(event.newState === 'open'));
    if (event.newState === 'open') {
      position();
      localeMenu.querySelector('button:not(:disabled)')?.focus();
    }
  });
  localeMenu.addEventListener('keydown', (event) => {
    if (event.key === 'Escape') { event.preventDefault(); close(); localeTrigger.focus(); }
    const buttons = [...localeMenu.querySelectorAll('button:not(:disabled)')];
    if (!buttons.length) return;
    const index = buttons.indexOf(document.activeElement);
    if (['ArrowDown', 'ArrowUp', 'Home', 'End'].includes(event.key)) {
      event.preventDefault();
      const next = event.key === 'Home' ? 0 : event.key === 'End' ? buttons.length - 1 : (index + (event.key === 'ArrowUp' ? -1 : 1) + buttons.length) % buttons.length;
      buttons[next].focus();
    }
  });
  window.addEventListener('resize', close);
  document.querySelector('[data-sidebar]')?.addEventListener('scroll', close);
}
const authLocaleTrigger = document.querySelector('[data-auth-locale-trigger]');
const authLocaleMenu = document.querySelector('#auth-language-menu');
if (authLocaleTrigger && authLocaleMenu) {
  const positionAuthLocaleMenu = () => {
    const triggerRect = authLocaleTrigger.getBoundingClientRect();
    const inset = 12;
    const width = authLocaleMenu.offsetWidth;
    const left = Math.max(inset, Math.min(triggerRect.right - width, window.innerWidth - width - inset));
    authLocaleMenu.style.left = `${Math.round(left)}px`;
    authLocaleMenu.style.top = `${Math.round(triggerRect.bottom + 8)}px`;
  };
  const closeAuthLocaleMenu = () => {
    if (authLocaleMenu.matches(':popover-open')) authLocaleMenu.hidePopover();
  };
  authLocaleMenu.addEventListener('toggle', (event) => {
    const open = event.newState === 'open';
    authLocaleTrigger.setAttribute('aria-expanded', String(open));
    if (open) {
      positionAuthLocaleMenu();
      authLocaleMenu.querySelector('[aria-checked="true"]')?.focus();
    }
  });
  authLocaleMenu.addEventListener('keydown', (event) => {
    const buttons = [...authLocaleMenu.querySelectorAll('button:not(:disabled)')];
    if (event.key === 'Escape') {
      event.preventDefault();
      closeAuthLocaleMenu();
      authLocaleTrigger.focus();
      return;
    }
    if (!['ArrowDown', 'ArrowUp', 'Home', 'End'].includes(event.key) || buttons.length === 0) return;
    event.preventDefault();
    const index = buttons.indexOf(document.activeElement);
    const next = event.key === 'Home' ? 0 : event.key === 'End' ? buttons.length - 1 : (index + (event.key === 'ArrowUp' ? -1 : 1) + buttons.length) % buttons.length;
    buttons[next].focus();
  });
  window.addEventListener('resize', closeAuthLocaleMenu);
}
document.querySelectorAll('[data-locale-form]').forEach((form) => {
  let saving = false;
  form.addEventListener('submit', async (event) => {
    event.preventDefault();
    if (saving) return;
    const data = new FormData(form);
    if (event.submitter?.name) data.set(event.submitter.name, event.submitter.value);
    const error = form.parentElement.querySelector('[data-locale-error]');
    saving = true;
    form.setAttribute('aria-busy', 'true');
    if (error) error.hidden = true;
    try {
      const response = await fetch(form.action, { method: 'POST', body: data, credentials: 'same-origin', headers: { Accept: 'application/json' } });
      const result = await response.json().catch(() => null);
      if (!response.ok || !result?.ok) throw new Error(result?.error || GrupizoI18n.t('common.language.save_failed'));
      // Preserve the route, query parameters and fragment; locale never enters the URL.
      window.location.reload();
    } catch (exception) {
      if (error) { error.textContent = exception instanceof TypeError ? GrupizoI18n.t('common.language.save_failed') : (exception.message || GrupizoI18n.t('common.language.save_failed')); error.hidden = false; }
    } finally {
      saving = false;
      form.removeAttribute('aria-busy');
    }
  });
});
