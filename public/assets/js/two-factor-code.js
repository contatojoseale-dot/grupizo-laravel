// Código de verificação em duas etapas: seis células visuais sobre um único campo real.
// Sem JavaScript, o campo de texto original continua valendo para o código do app e para a recuperação.
(() => {
  const field = document.querySelector('[data-otp-field]');
  if (!field) return;

  const input = field.querySelector('[data-otp-input]');
  const cells = Array.from(field.querySelectorAll('[data-otp-cell]'));
  const toggle = field.querySelector('[data-otp-toggle]');
  if (!input || !toggle || cells.length === 0) return;

  const CODE_LENGTH = cells.length;
  const RECOVERY_MAX_LENGTH = input.maxLength;
  let mode = 'authenticator';

  const digitsOnly = (value) => value.replace(/\D/g, '');

  const render = () => {
    const value = input.value;
    const activeIndex = Math.min(value.length, CODE_LENGTH - 1);
    cells.forEach((cell, index) => {
      cell.textContent = value[index] ?? '';
      cell.classList.toggle('is-filled', index < value.length);
      cell.classList.toggle('is-active', index === activeIndex);
    });
  };

  const setMode = (next) => {
    mode = next;
    const authenticator = mode === 'authenticator';
    field.classList.toggle('is-otp', authenticator);
    input.maxLength = authenticator ? CODE_LENGTH : RECOVERY_MAX_LENGTH;
    input.inputMode = authenticator ? 'numeric' : 'text';
    input.placeholder = '';
    if (authenticator) input.value = digitsOnly(input.value).slice(0, CODE_LENGTH);
    toggle.textContent = authenticator ? toggle.dataset.labelRecovery : toggle.dataset.labelAuthenticator;
    render();
  };

  input.addEventListener('input', () => {
    if (mode === 'authenticator') {
      const digits = digitsOnly(input.value).slice(0, CODE_LENGTH);
      if (digits !== input.value) input.value = digits;
    }
    render();
  });

  input.addEventListener('paste', (event) => {
    if (mode !== 'authenticator') return;
    event.preventDefault();
    const pasted = digitsOnly(event.clipboardData?.getData('text') ?? '');
    const start = input.selectionStart ?? input.value.length;
    const end = input.selectionEnd ?? start;
    const digits = digitsOnly(input.value.slice(0, start) + pasted + input.value.slice(end)).slice(0, CODE_LENGTH);
    input.value = digits;
    input.setSelectionRange(digits.length, digits.length);
    render();
  });

  toggle.addEventListener('click', () => {
    setMode(mode === 'authenticator' ? 'recovery' : 'authenticator');
    input.focus();
  });

  toggle.hidden = false;
  setMode('authenticator');
})();
