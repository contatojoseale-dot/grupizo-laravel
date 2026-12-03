// Toasts da Grupizo. Os que vêm da sessão já chegam no HTML (components/auth-toasts.blade.php); GrupizoToast.show cria
// o mesmo componente a partir do JavaScript, para respostas de requisições assíncronas.
(() => {
  // Mesmos tipos e tempos do componente Blade. O estado "processando" fica até a pessoa fechar ou o estado mudar.
  const TYPES = {
    success: { duration: 5000, role: 'status', live: 'polite' },
    error: { duration: 5000, role: 'alert', live: 'assertive' },
    info: { duration: 5000, role: 'status', live: 'polite' },
    warning: { duration: 5000, role: 'status', live: 'polite' },
    processing: { duration: 0, role: 'status', live: 'polite' },
  };
  // Ícones Lucide renderizados pelo servidor em components/feedback/toast-icons.blade.php.
  const iconFor = (type) => {
    const source = document.getElementById('grupizo-toast-icons')?.content.querySelector(`[data-toast-icon="${type}"] svg`);
    return source ? source.cloneNode(true) : document.createTextNode('');
  };
  const t = (key, fallback) => {
    const value = window.GrupizoI18n ? window.GrupizoI18n.t(key) : key;
    return value && value !== key ? value : fallback;
  };

  const bind = (toast, inline = false) => {
    let dismissed = false;
    let remaining = Number.parseInt(toast.dataset.toastDuration || '0', 10);
    let startedAt = 0;
    let timer = null;
    const dismiss = () => {
      if (dismissed) return;
      dismissed = true;
      if (inline) { toast.remove(); return; }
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
      if (Number(toast.dataset.toastDuration || '0') <= 0 || dismissed || timer !== null || toast.matches(':hover, :focus-within')) return;
      startedAt = performance.now();
      timer = window.setTimeout(dismiss, remaining);
    };
    toast.querySelector('[data-toast-close]')?.addEventListener('click', dismiss);
    toast.addEventListener('pointerenter', pauseTimer);
    toast.addEventListener('pointerleave', () => queueMicrotask(startTimer));
    toast.addEventListener('focusin', pauseTimer);
    toast.addEventListener('focusout', (event) => {
      if (!toast.contains(event.relatedTarget)) queueMicrotask(startTimer);
    });
    startTimer();
    const restart = (newDuration) => {
      window.clearTimeout(timer);
      timer = null;
      remaining = newDuration;
      toast.dataset.toastDuration = String(newDuration);
      if (newDuration > 0) startTimer();
    };
    return { element: toast, dismiss, restart };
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
   * @param {'success'|'error'|'info'|'warning'|'processing'} type
   * @param {string} message
   * @param {{duration?: number}} [options]
   * @returns {{element: HTMLElement, dismiss: () => void, restart: (duration: number) => void, update: (type: string, message: string, options?: {duration?: number}) => void}}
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
    icon.append(iconFor(type in TYPES ? type : 'info'));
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
    const handle = bind(toast);
    /** Troca o estado do mesmo toast: "Enviando…" (processing) vira "Enviado" (success) sem empilhar outro. */
    handle.update = (nextType, nextMessage, nextOptions = {}) => {
      const next = TYPES[nextType] || TYPES.info;
      toast.className = `grupizo-toast is-${nextType in TYPES ? nextType : 'info'}`;
      toast.dataset.toastType = nextType;
      toast.setAttribute('role', next.role);
      toast.setAttribute('aria-live', next.live);
      icon.replaceChildren(iconFor(nextType in TYPES ? nextType : 'info'));
      text.textContent = nextMessage;
      handle.restart(nextOptions.duration ?? next.duration);
    };
    toast.gzToast = handle;
    return handle;
  };

  document.querySelectorAll('[data-auth-toast]').forEach((toast) => { toast.gzToast = bind(toast); });
  const bindNotice = (notice) => {
    if (notice.gzToast) return;
    notice.dataset.toastDuration = String(TYPES.info.duration);
    notice.gzToast = bind(notice, true);
  };
  document.querySelectorAll('[data-notification]').forEach(bindNotice);
  new MutationObserver((records) => {
    for (const record of records) {
      for (const node of record.addedNodes) {
        if (!(node instanceof Element)) continue;
        if (node.matches('[data-notification]')) bindNotice(node);
        node.querySelectorAll('[data-notification]').forEach(bindNotice);
      }
    }
  }).observe(document.body, { childList: true, subtree: true });
  window.GrupizoToast = Object.freeze({ show });
})();
