// Central de tarefas no menu lateral. Consulta GET /tasks (App\Domain\Tasks\BackgroundTasks), que devolve o
// progresso gravado pelo backend: nada aqui estima ou simula porcentagem. Uma consulta por vez; ritmo maior com o
// painel aberto, menor sem tarefa ativa, pausa com a aba escondida e espaça os intervalos quando falha.
(() => {
  const panel = document.querySelector('[data-task-center]');
  const trigger = document.querySelector('[data-task-center-trigger]');
  if (!(panel instanceof HTMLElement) || !(trigger instanceof HTMLElement) || !window.GrupizoFeedback) return;
  const list = panel.querySelector('[data-task-center-list]');
  const sync = panel.querySelector('[data-task-center-sync]');
  const count = trigger.querySelector('[data-task-center-count]');
  const t = (key, parameters) => window.GrupizoI18n.t(key, parameters);
  const plural = (key, value) => t(`${key}_${Number(value) === 1 ? 'one' : 'other'}`, { count: value });
  const sidebar = document.querySelector('[data-sidebar]');

  const INTERVAL_OPEN = 3000;
  const INTERVAL_ACTIVE = 15000;
  const INTERVAL_IDLE = 60000;
  const INTERVAL_MAX = 60000;

  let timer = 0;
  let inFlight = false;
  let failures = 0;
  let loaded = false;
  let active = 0;
  let stopped = false;
  const lastStates = new Map();

  const isOpen = () => panel.matches(':popover-open');
  const formatDate = (value) => {
    const parsed = value ? new Date(String(value).replace(' ', 'T')) : null;
    return parsed && !Number.isNaN(parsed.getTime())
      ? new Intl.DateTimeFormat(document.documentElement.lang || undefined, { day: '2-digit', month: 'short', hour: '2-digit', minute: '2-digit' }).format(parsed)
      : '';
  };
  const element = (tag, className, text) => {
    const node = document.createElement(tag);
    if (className) node.className = className;
    if (text !== undefined) node.textContent = text;
    return node;
  };
  const STATUS = { queued: 'idle', running: 'processing', completed: 'success', issues: 'warning', failed: 'error' };

  const renderTask = (task) => {
    const item = element('article', 'task-center-item');
    item.dataset.state = task.state;
    const header = element('header');
    header.append(element('strong', '', `${t(`tasks.kind_${task.kind}`)}: ${task.campaign_name}`));
    const measurable = task.total > 0;
    const ratio = measurable ? task.processed / task.total : (task.state === 'completed' ? 1 : null);
    if (ratio !== null) header.append(element('small', '', t('tasks.percent', { percent: Math.round(ratio * 100) })));
    item.append(header);

    const bar = element('span', 'gz-progress');
    bar.setAttribute('role', 'progressbar');
    bar.setAttribute('aria-label', `${t(`tasks.kind_${task.kind}`)}: ${task.campaign_name}`);
    bar.append(element('span', 'gz-progress__bar'));
    // Aguardando sem nada processado: barra vazia (valor real 0), não animação de carregando.
    window.GrupizoFeedback.progress(bar, ratio === null && task.state !== 'running' ? 0 : ratio);
    if (task.state === 'completed') bar.classList.add('is-success');
    if (task.state === 'issues') bar.classList.add('is-warning');
    if (task.state === 'failed') bar.classList.add('is-error');
    item.append(bar);

    const meta = element('div', 'task-center-item-meta');
    const status = element('span', 'gz-status', t(`tasks.state_${task.state}`));
    status.dataset.state = STATUS[task.state] || 'idle';
    meta.append(status);
    if (task.state === 'queued' && task.scheduled_for) meta.append(element('span', '', t('tasks.scheduled', { date: formatDate(task.scheduled_for) })));
    if (measurable) meta.append(element('span', '', t('tasks.count', { done: task.processed.toLocaleString(document.documentElement.lang || undefined), total: task.total.toLocaleString(document.documentElement.lang || undefined) })));
    if (task.failed > 0) meta.append(element('span', 'is-failed', plural('tasks.failed', task.failed)));
    if (task.unconfirmed > 0) meta.append(element('span', 'is-unconfirmed', plural('tasks.unconfirmed', task.unconfirmed)));
    item.append(meta);

    const link = element('a', '', t('tasks.open_campaign'));
    link.href = task.url;
    item.append(link);
    return item;
  };

  // Tarefa que terminou com a página aberta: avisa uma vez, com o resultado real.
  const notifyFinished = (tasks) => {
    tasks.forEach((task) => {
      const previous = lastStates.get(task.id);
      const finished = ['completed', 'issues', 'failed'].includes(task.state);
      if (previous && ['queued', 'running'].includes(previous) && finished) {
        const type = { completed: 'success', issues: 'warning', failed: 'error' }[task.state];
        window.GrupizoToast?.show(type, t(`tasks.done_${task.state}`, { kind: t(`tasks.kind_${task.kind}`), campaign: task.campaign_name }));
      }
      lastStates.set(task.id, task.state);
    });
  };

  const render = (payload) => {
    const tasks = Array.isArray(payload?.tasks) ? payload.tasks : [];
    active = Number(payload?.active) || 0;
    count.hidden = active === 0;
    count.textContent = String(active);
    trigger.setAttribute('aria-label', active > 0 ? `${trigger.dataset.label} (${plural('tasks.active', active)})` : trigger.dataset.label);
    if (loaded) notifyFinished(tasks); else tasks.forEach((task) => lastStates.set(task.id, task.state));
    if (tasks.length === 0) {
      window.GrupizoFeedback.state(list, { title: t('tasks.empty_title'), message: t('tasks.empty_message') });
    } else {
      list.replaceChildren(...tasks.map(renderTask));
    }
    loaded = true;
  };

  const nextDelay = () => {
    if (failures > 0) return Math.min(INTERVAL_MAX, INTERVAL_OPEN * 2 ** failures);
    if (isOpen()) return INTERVAL_OPEN;
    return active > 0 ? INTERVAL_ACTIVE : INTERVAL_IDLE;
  };

  const schedule = () => {
    window.clearTimeout(timer);
    if (!stopped && !document.hidden) timer = window.setTimeout(refresh, nextDelay());
  };

  async function refresh() {
    if (inFlight || stopped) return;
    inFlight = true;
    try {
      render(await window.GrupizoFeedback.json(panel.dataset.url, { cache: 'no-store', timeout: 10000 }));
      failures = 0;
      sync.hidden = true;
    } catch (error) {
      failures += 1;
      if (loaded) {
        // Mantém a última lista e diz que ela pode estar velha.
        sync.textContent = t('tasks.unavailable');
        sync.hidden = false;
      } else if (isOpen()) {
        window.GrupizoFeedback.errorState(list, error, () => refresh());
      }
    } finally {
      inFlight = false;
      schedule();
    }
  }

  trigger.dataset.label = trigger.getAttribute('aria-label') || '';
  panel.addEventListener('toggle', (event) => {
    if (event.newState !== 'open') { schedule(); return; }
    // O painel abre ao lado do menu, aberto ou recolhido.
    const right = sidebar instanceof HTMLElement ? sidebar.getBoundingClientRect().right : 0;
    panel.style.setProperty('--task-center-left', `${Math.round(right + 12)}px`);
    if (!loaded) window.GrupizoFeedback.skeleton(list, { rows: 3 });
    refresh();
  });
  document.addEventListener('visibilitychange', () => {
    if (document.hidden) window.clearTimeout(timer);
    else refresh();
  });
  window.addEventListener('pagehide', () => { stopped = true; window.clearTimeout(timer); });
  // Voltando pelo histórico, a página restaurada retoma as consultas.
  window.addEventListener('pageshow', (event) => { if (!event.persisted) return; stopped = false; refresh(); });

  refresh();
})();
