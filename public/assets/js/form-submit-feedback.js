// Resposta ao envio de formulários que recarregam a página. O formulário fica ocupado na hora (cursor e bloqueio do
// segundo clique); o anel no botão só aparece se o servidor demorar, para não piscar em respostas rápidas.
(() => {
  const INDICATOR_DELAY_MS = 200;
  const BUSY_ATTRIBUTE = 'data-submit-busy';

  const opensElsewhere = (form, submitter) => {
    const target = submitter?.getAttribute('formtarget') || form.getAttribute('target') || '';
    return target !== '' && target !== '_self';
  };

  const showIndicator = (button) => {
    if (!button.isConnected || button.hasAttribute(BUSY_ATTRIBUTE) || button.form?.dataset.submitting !== 'true') return;
    const style = getComputedStyle(button);
    button.style.setProperty('--submit-busy-color', style.color);
    if (style.position === 'static') button.style.position = 'relative';
    // O texto some em vez de ser trocado: o botão mantém a largura e nada ao redor se desloca.
    if (!window.matchMedia('(prefers-reduced-motion: reduce)').matches) button.style.transition = 'color 120ms ease-out';
    button.style.color = 'transparent';
    const indicator = document.createElement('span');
    indicator.className = 'submit-busy-indicator';
    indicator.setAttribute('aria-hidden', 'true');
    button.append(indicator);
    button.setAttribute(BUSY_ATTRIBUTE, '');
  };

  const clearIndicator = (button) => {
    button.querySelector(':scope > .submit-busy-indicator')?.remove();
    button.style.removeProperty('--submit-busy-color');
    button.style.removeProperty('position');
    button.style.removeProperty('color');
    button.style.removeProperty('transition');
    button.removeAttribute(BUSY_ATTRIBUTE);
  };

  window.addEventListener('submit', (event) => {
    const form = event.target;
    if (!(form instanceof HTMLFormElement)) return;

    if (form.dataset.submitting === 'true') {
      event.preventDefault();
      return;
    }

    const submitter = event.submitter instanceof HTMLElement ? event.submitter : null;
    // Envios tratados por JavaScript (fetch), fechamento de diálogo e janelas novas não deixam a página.
    if (event.defaultPrevented || form.method === 'dialog' || opensElsewhere(form, submitter)) return;

    form.dataset.submitting = 'true';
    form.setAttribute('aria-busy', 'true');
    if (submitter instanceof HTMLButtonElement) {
      window.setTimeout(() => showIndicator(submitter), INDICATOR_DELAY_MS);
    }
  });

  // Ao voltar pelo histórico, o navegador pode restaurar a página como estava no envio.
  window.addEventListener('pageshow', () => {
    document.querySelectorAll('form[data-submitting="true"]').forEach((form) => {
      delete form.dataset.submitting;
      form.removeAttribute('aria-busy');
    });
    document.querySelectorAll(`[${BUSY_ATTRIBUTE}]`).forEach(clearIndicator);
  });
})();
