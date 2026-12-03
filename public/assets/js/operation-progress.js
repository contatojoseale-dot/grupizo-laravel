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

  const showOutcome = (selector) => {
    const template = document.querySelector(selector);
    if (template instanceof HTMLTemplateElement) {
      document.querySelector('[data-op-outcome]')?.replaceChildren(template.content.cloneNode(true));
    }
  };

  const refreshCampaign = async (attempt = 1) => {
    try {
      const response = await window.GrupizoFeedback.request(dialog.dataset.refreshUrl, {
        cache: 'no-store', headers: { Accept: 'text/html' },
      });
      const fresh = new DOMParser().parseFromString(await response.text(), 'text/html');
      if (!fresh.querySelector('[data-campaign-refresh="operation-alerts"]')) throw Error('Campaign unavailable');

      // Keep the dialog, forms, live metrics and listeners in place. Only update server-rendered content.
      for (const element of document.querySelectorAll('[data-campaign-refresh]')) {
        const replacement = fresh.querySelector(`[data-campaign-refresh="${CSS.escape(element.dataset.campaignRefresh)}"]`);
        if (!replacement) continue;
        if (element.className !== replacement.className) element.className = replacement.className;
        if (element.innerHTML !== replacement.innerHTML) element.replaceChildren(...replacement.childNodes);
      }
      for (const element of document.querySelectorAll('[data-campaign-refresh-attributes]')) {
        const replacement = fresh.querySelector(`[data-campaign-refresh-attributes="${CSS.escape(element.dataset.campaignRefreshAttributes)}"]`);
        if (!replacement) continue;
        for (const attribute of ['data-instance-name', 'data-instance-description', 'aria-label']) {
          if (replacement.hasAttribute(attribute)) element.setAttribute(attribute, replacement.getAttribute(attribute));
        }
      }
      // Update the values used by form.reset() without replacing the inputs or their current edits.
      for (const name of ['community_name', 'community_description']) {
        const selector = `[data-community-model-form] [name="${name}"]`;
        const input = document.querySelector(selector);
        const replacement = fresh.querySelector(selector);
        if (input && replacement) input.defaultValue = replacement.defaultValue;
      }
    } catch (error) {
      if (attempt < 5) {
        window.setTimeout(() => { void refreshCampaign(attempt + 1); }, 1500 * attempt);
      } else {
        const template = document.querySelector('[data-op-refresh-error]');
        document.querySelector('[data-op-outcome]')?.append(template?.content.cloneNode(true) ?? '');
      }
    }
  };

  const render = (data) => {
    if (data.terminal && data.status === 'rejected_before_reservation') {
      state.classList.remove('is-running');
      state.classList.add('is-issues');
      title.textContent = dialog.dataset.rejectedTitle;
      text.textContent = dialog.dataset.rejectedText;
      dialog.querySelectorAll('[data-op-delivery]').forEach((element) => { element.hidden = true; });
      stop();
      // The campaign fragment already has the durable rejection alert.
      void refreshCampaign();
      return;
    }

    const total = Math.max(0, Number(data.total) || 0);
    const processed = Math.min(total, Math.max(0, Number(data.processed) || 0));
    // Sem total ainda, não há porcentagem real: a barra fica indeterminada em vez de parada em 0%.
    const ratio = total > 0 ? processed / total : (data.terminal ? 1 : null);
    count.textContent = fill(dialog.dataset.countTemplate, { done: processed, total });
    if (ratio !== null) percent.textContent = fill(dialog.dataset.percentTemplate, { percent: Math.round(ratio * 100) });
    window.GrupizoFeedback.progress(barWrap, ratio);
    for (const key of Object.keys(stats)) stats[key].textContent = String(Number(data[key]) || 0);
    if (data.terminal) {
      const issues = (Number(data.failed) || 0) + (Number(data.unconfirmed) || 0) > 0
        || ['failed', 'cancelled', 'unconfirmed', 'create_uncertain', 'rejected'].includes(data.status);
      state.classList.remove('is-running');
      state.classList.add(issues ? 'is-issues' : 'is-done');
      barWrap.classList.add(issues ? 'is-warning' : 'is-success');
      title.textContent = issues ? dialog.dataset.issuesTitle : dialog.dataset.doneTitle;
      text.textContent = issues ? dialog.dataset.issuesText : dialog.dataset.doneText;
      stop();
      showOutcome(issues ? '[data-op-issues-alert]' : '[data-op-done-alert]');
      void refreshCampaign();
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
      if (failures >= 5) { text.textContent = dialog.dataset.unavailable; showOutcome('[data-op-refresh-error]'); stop(); return; }
    }
    if (!stopped) timer = window.setTimeout(poll, document.hidden ? 4000 : 1500);
  };

  dialog.querySelectorAll('[data-op-close]').forEach((button) => button.addEventListener('click', () => { dialog.close(); }));
  dialog.addEventListener('click', (event) => { if (event.target === dialog) dialog.close(); });
  dialog.showModal();
  poll();
})();
