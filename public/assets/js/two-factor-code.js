// Código de verificação em duas etapas: seis células visuais sobre um único campo real.
// Sem JavaScript, o campo de texto original continua valendo para o código do app e para a recuperação.
(() => {
  const field = document.querySelector('[data-otp-field]');
  if (!field) return;

  const input = field.querySelector('[data-otp-input]');
  const cellsContainer = field.querySelector('[data-otp-cells]');
  const cells = Array.from(field.querySelectorAll('[data-otp-cell]'));
  const toggle = field.querySelector('[data-otp-toggle]');
  const label = field.querySelector('[data-otp-label]');
  const hint = field.querySelector('[data-otp-hint]');
  if (!input || !toggle || cells.length === 0) return;

  const CODE_LENGTH = cells.length;
  const RECOVERY_MAX_LENGTH = input.maxLength;
  let mode = 'authenticator';

  const digitsOnly = (value) => value.replace(/\D/g, '');

  const clearErrorState = () => {
    field.classList.remove('is-error');
    input.removeAttribute('aria-invalid');
  };

  const resolveSelection = () => {
    const length = input.value.length;
    const rawStart = typeof input.selectionStart === 'number' ? input.selectionStart : length;
    const rawEnd = typeof input.selectionEnd === 'number' ? input.selectionEnd : rawStart;
    const start = Math.max(0, Math.min(rawStart, length));
    const end = Math.max(start, Math.min(rawEnd, length));
    return {
      start,
      end,
      hasRange: end > start,
      activeIndex: Math.min(start, CODE_LENGTH - 1),
    };
  };

  const render = () => {
    const value = input.value;
    const { start, end, hasRange, activeIndex } = resolveSelection();
    cells.forEach((cell, index) => {
      cell.textContent = value[index] ?? '';
      cell.classList.toggle('is-filled', index < value.length);
      cell.classList.toggle('is-selected', hasRange && index >= start && index < end);
      cell.classList.toggle('is-active', !hasRange && index === activeIndex);
    });
  };

  const setMode = (next) => {
    mode = next;
    const authenticator = mode === 'authenticator';
    field.classList.toggle('is-otp', authenticator);
    field.classList.toggle('is-recovery', !authenticator);
    input.maxLength = authenticator ? CODE_LENGTH : RECOVERY_MAX_LENGTH;
    input.inputMode = authenticator ? 'numeric' : 'text';
    input.autocomplete = authenticator ? 'one-time-code' : 'off';
    input.placeholder = '';
    if (authenticator) input.value = digitsOnly(input.value).slice(0, CODE_LENGTH);
    if (label) {
      label.textContent = authenticator
        ? (label.dataset.labelAuthenticator || label.textContent)
        : (label.dataset.labelRecovery || label.textContent);
    }
    if (hint) {
      hint.hidden = authenticator;
      if (authenticator) {
        input.removeAttribute('aria-describedby');
      } else {
        input.setAttribute('aria-describedby', hint.id);
        if (hint.dataset.hintRecovery) hint.textContent = hint.dataset.hintRecovery;
      }
    }
    toggle.textContent = authenticator ? toggle.dataset.labelRecovery : toggle.dataset.labelAuthenticator;
    render();
  };

  input.addEventListener('input', () => {
    clearErrorState();
    if (mode === 'authenticator') {
      const raw = input.value;
      const caret = typeof input.selectionStart === 'number' ? input.selectionStart : raw.length;
      const digits = digitsOnly(raw).slice(0, CODE_LENGTH);
      if (digits !== raw) {
        const nextCaret = Math.min(digitsOnly(raw.slice(0, caret)).length, digits.length);
        input.value = digits;
        input.setSelectionRange(nextCaret, nextCaret);
      }
    }
    render();
  });

  input.addEventListener('paste', (event) => {
    if (mode !== 'authenticator') return;
    event.preventDefault();
    clearErrorState();
    const pasted = digitsOnly(event.clipboardData?.getData('text') ?? '');
    const start = input.selectionStart ?? input.value.length;
    const end = input.selectionEnd ?? start;
    const before = digitsOnly(input.value.slice(0, start));
    const after = digitsOnly(input.value.slice(end));
    const digits = (before + pasted + after).slice(0, CODE_LENGTH);
    const nextCaret = Math.min(before.length + pasted.length, digits.length);
    input.value = digits;
    input.setSelectionRange(nextCaret, nextCaret);
    render();
  });

  input.addEventListener('pointerup', (event) => {
    if (mode !== 'authenticator' || !cellsContainer) return;
    if ((input.selectionEnd ?? 0) > (input.selectionStart ?? 0)) {
      render();
      return;
    }
    const rect = cellsContainer.getBoundingClientRect();
    if (rect.width <= 0) return;
    const relative = Math.max(0, Math.min(event.clientX - rect.left, rect.width - 1));
    const cellIndex = Math.min(Math.floor((relative / rect.width) * CODE_LENGTH), CODE_LENGTH - 1);
    const targetCaret = Math.min(cellIndex, input.value.length);
    input.setSelectionRange(targetCaret, targetCaret);
    render();
  });

  ['keyup', 'focus', 'select', 'click'].forEach((eventName) => {
    input.addEventListener(eventName, () => {
      if (mode === 'authenticator') render();
    });
  });

  document.addEventListener('selectionchange', () => {
    if (mode === 'authenticator' && document.activeElement === input) render();
  });

  toggle.addEventListener('click', () => {
    clearErrorState();
    setMode(mode === 'authenticator' ? 'recovery' : 'authenticator');
    input.focus();
  });

  toggle.hidden = false;
  setMode('authenticator');
})();
