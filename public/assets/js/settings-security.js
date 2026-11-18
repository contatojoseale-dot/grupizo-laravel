(() => {
  'use strict';

  document.querySelectorAll('[data-settings-password-toggle]').forEach((button) => {
    button.addEventListener('click', () => {
      const input = document.getElementById(button.getAttribute('data-settings-password-toggle') || '');
      if (!(input instanceof HTMLInputElement)) return;
      const willShow = input.type === 'password';
      input.type = willShow ? 'text' : 'password';
      button.classList.toggle('is-visible', willShow);
      button.setAttribute('aria-pressed', String(willShow));
      button.setAttribute('aria-label', GrupizoI18n.t(willShow ? 'settings.security.hide_password_button' : 'settings.security.show_password_button'));
      input.focus({ preventScroll: true });
      input.setSelectionRange(input.value.length, input.value.length);
    });
  });

  document.querySelectorAll('[data-session-disconnect]').forEach((form) => {
    form.addEventListener('submit', (event) => {
      const current = form.getAttribute('data-session-current') === 'true';
      const message = GrupizoI18n.t(current ? 'settings.security.confirm_current_disconnect' : 'settings.security.confirm_disconnect');
      if (!window.confirm(message)) event.preventDefault();
    });
  });
})();
