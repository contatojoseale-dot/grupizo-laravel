// Toasts da Grupizo. Os que vêm da sessão já chegam no HTML (components/auth-toasts.blade.php); GrupizoToast.show cria
// o mesmo componente a partir do JavaScript, para respostas de requisições assíncronas.
(() => {
  // Mesmos tipos, ícones e tempos do componente Blade. Erros ficam até a pessoa fechar.
  const TYPES = {
    success: { icon: '✓', duration: 4000, role: 'status', live: 'polite' },
    error: { icon: '!', duration: 0, role: 'alert', live: 'assertive' },
    info: { icon: 'i', duration: 4000, role: 'status', live: 'polite' },
    warning: { icon: '!', duration: 6000, role: 'status', live: 'polite' },
  };
  const t = (key, fallback) => {
    const value = window.GrupizoI18n ? window.GrupizoI18n.t(key) : key;
    return value && value !== key ? value : fallback;
  };

  const bind = (toast) => {
    const duration = Number.parseInt(toast.dataset.toastDuration || '0', 10);
    let dismissed = false;
    let remaining = duration;
    let startedAt = 0;
    let timer = null;
    const dismiss = () => {
      if (dismissed) return;
      dismissed = true;
      toast.classList.add('is-leaving');
      const remove = () => {
        toast.remove();
        const container = document.querySelector('.grupizo-toast-container');
        if (container && !container.querySelector('[data-auth-toast]')) container.remove();
      };
      if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) remove();
      else toast.addEventListener('animationend', remove, { once: true });
    };
    const pauseTimer = () => {
      if (timer === null) return;
      window.clearTimeout(timer);
      timer = null;
      remaining = Math.max(0, remaining - (performance.now() - startedAt));
    };
    const startTimer = () => {
      if (duration <= 0 || dismissed || timer !== null) return;
      startedAt = performance.now();
      timer = window.setTimeout(dismiss, remaining);
    };
    toast.querySelector('[data-toast-close]')?.addEventListener('click', dismiss);
    toast.addEventListener('pointerenter', pauseTimer);
    toast.addEventListener('pointerleave', startTimer);
    toast.addEventListener('focusin', pauseTimer);
    toast.addEventListener('focusout', (event) => {
      if (!toast.contains(event.relatedTarget)) startTimer();
    });
    startTimer();
    return { element: toast, dismiss };
  };

  const supportsPopover = typeof HTMLElement.prototype.showPopover === 'function';
  const container = () => {
    let node = document.querySelector('.grupizo-toast-container');
    if (!node) {
      node = document.createElement('div');
      node.className = 'grupizo-toast-container';
      node.setAttribute('aria-label', t('common.notifications', 'Notificações'));
      document.body.append(node);
    }
    // Um <dialog> modal fica na camada superior do navegador, acima de qualquer z-index. Como popover, o contêiner
    // entra na mesma camada e, reaberto a cada toast, fica acima do diálogo aberto mais recente.
    if (supportsPopover && !node.hasAttribute('popover')) node.setAttribute('popover', 'manual');
    return node;
  };
  const raise = (node) => {
    if (!supportsPopover) return;
    if (node.matches(':popover-open')) node.hidePopover();
    node.showPopover();
  };

  /**
   * @param {'success'|'error'|'info'|'warning'} type
   * @param {string} message
   * @param {{duration?: number}} [options]
   * @returns {{element: HTMLElement, dismiss: () => void}}
   */
  const show = (type, message, options = {}) => {
    const config = TYPES[type] || TYPES.info;
    const host = container();
    // A mesma mensagem não se empilha: falhas repetidas de rede gerariam uma coluna de toasts iguais.
    const existing = [...host.querySelectorAll('[data-auth-toast]:not(.is-leaving)')]
      .find((node) => node.dataset.toastType === type && node.querySelector('.grupizo-toast-message')?.textContent === message);
    if (existing) return existing.gzToast;

    const toast = document.createElement('div');
    toast.className = `grupizo-toast is-${type in TYPES ? type : 'info'}`;
    toast.setAttribute('role', config.role);
    toast.setAttribute('aria-live', config.live);
    toast.setAttribute('aria-atomic', 'true');
    toast.dataset.authToast = '';
    toast.dataset.toastType = type;
    toast.dataset.toastDuration = String(options.duration ?? config.duration);
    const icon = document.createElement('span');
    icon.className = 'grupizo-toast-icon';
    icon.setAttribute('aria-hidden', 'true');
    icon.textContent = config.icon;
    const text = document.createElement('span');
    text.className = 'grupizo-toast-message';
    text.textContent = message;
    const close = document.createElement('button');
    close.className = 'grupizo-toast-close';
    close.type = 'button';
    close.dataset.toastClose = '';
    close.setAttribute('aria-label', t('common.close', 'Fechar'));
    close.textContent = '×';
    toast.append(icon, text, close);
    host.append(toast);
    raise(host);
    toast.gzToast = bind(toast);
    return toast.gzToast;
  };

  document.querySelectorAll('[data-auth-toast]').forEach((toast) => { toast.gzToast = bind(toast); });
  window.GrupizoToast = Object.freeze({ show });
})();
