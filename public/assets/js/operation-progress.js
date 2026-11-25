// Live "X de N comunidades" progress for an operation over several Communities. Polls a read-only endpoint.
(() => {
  const dialog = document.querySelector('[data-operation-progress]');
  if (!(dialog instanceof HTMLDialogElement)) return;
  const $ = (selector) => dialog.querySelector(selector);
  const state = $('[data-op-state]');
  const count = $('[data-op-count]');
  const percent = $('[data-op-percent]');
  const barWrap = $('[data-op-bar-wrap]');
  const title = $('[data-op-title]');
  const text = $('[data-op-text]');
  const stats = { succeeded: $('[data-op-succeeded]'), failed: $('[data-op-failed]'), unconfirmed: $('[data-op-unconfirmed]') };
  const fill = (template, values) => Object.entries(values).reduce((out, [key, value]) => out.replace(`{${key}}`, String(value)), template || '');
  let timer = 0;
  let failures = 0;
  let stopped = false;

  const stop = () => { stopped = true; window.clearTimeout(timer); };

  const render = (data) => {
    const total = Math.max(0, Number(data.total) || 0);
    const processed = Math.min(total, Math.max(0, Number(data.processed) || 0));
    // Sem total ainda, não há porcentagem real: a barra fica indeterminada em vez de parada em 0%.
    const ratio = total > 0 ? processed / total : (data.terminal ? 1 : null);
    count.textContent = fill(dialog.dataset.countTemplate, { done: processed, total });
    if (ratio !== null) percent.textContent = fill(dialog.dataset.percentTemplate, { percent: Math.round(ratio * 100) });
    window.GrupizoFeedback.progress(barWrap, ratio);
    for (const key of Object.keys(stats)) stats[key].textContent = String(Number(data[key]) || 0);
    if (data.terminal) {
      const issues = (Number(data.failed) || 0) + (Number(data.unconfirmed) || 0) > 0;
      state.classList.remove('is-running');
      state.classList.add(issues ? 'is-issues' : 'is-done');
      barWrap.classList.add(issues ? 'is-warning' : 'is-success');
      title.textContent = issues ? dialog.dataset.issuesTitle : dialog.dataset.doneTitle;
      text.textContent = issues ? dialog.dataset.issuesText : dialog.dataset.doneText;
      stop();
    }
  };

  const poll = async () => {
    if (stopped) return;
    try {
      const data = await window.GrupizoFeedback.json(dialog.dataset.url, { cache: 'no-store', timeout: 10000 });
      failures = 0;
      render(data);
    } catch (error) {
      // Operação que não existe mais: para de consultar. Outras falhas contam até o limite e tentam de novo.
      if (error instanceof window.GrupizoFeedback.RequestError && error.status === 404) { stop(); return; }
      failures += 1;
      if (failures >= 5) { text.textContent = dialog.dataset.unavailable; stop(); return; }
    }
    if (!stopped) timer = window.setTimeout(poll, document.hidden ? 4000 : 1500);
  };

  dialog.querySelectorAll('[data-op-close]').forEach((button) => button.addEventListener('click', () => { stop(); dialog.close(); }));
  dialog.addEventListener('cancel', stop);
  dialog.addEventListener('click', (event) => { if (event.target === dialog) { stop(); dialog.close(); } });
  dialog.showModal();
  poll();
})();
