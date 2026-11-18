document.querySelectorAll('[data-auth-toast]').forEach((toast) => {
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
});
