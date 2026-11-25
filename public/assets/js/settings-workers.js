// External workers page: meter bars, "last seen" times, revoke confirmation and the auto refresh (every 5 s).
(() => {
  const card = document.querySelector('.workers-card');
  if (!card) return;
  const data = card.dataset;
  const toggle = card.querySelector('[data-workers-auto-refresh]');
  const storageKey = 'grupizo.workers.autoRefresh';

  const bytes = (value) => {
    if (typeof value !== 'number') return '—';
    const units = ['B', 'KB', 'MB', 'GB', 'TB'];
    let size = value;
    let unit = 0;
    while (size >= 1024 && unit < units.length - 1) { size /= 1024; unit += 1; }
    return `${size.toLocaleString(document.documentElement.lang || 'pt-BR', { maximumFractionDigits: unit === 0 || size >= 100 ? 0 : 1 })} ${units[unit]}`;
  };
  const ago = (iso) => {
    const at = iso ? new Date(String(iso).replace(' ', 'T').replace(/\+00$/, 'Z')) : null;
    if (!at || Number.isNaN(at.getTime())) return '—';
    const seconds = Math.max(0, Math.round((Date.now() - at.getTime()) / 1000));
    const value = seconds < 60 ? `${seconds} s` : seconds < 3600 ? `${Math.round(seconds / 60)} min` : `${Math.round(seconds / 3600)} h`;
    return (data.labelSeen || ':time').replace(':time', value);
  };
  // Bars are sized through the CSSOM: the page's CSP allows no inline style attributes.
  const paintMeter = (meter, percent) => {
    const bar = meter.querySelector('[data-meter-bar]');
    const value = typeof percent === 'number' ? Math.max(0, Math.min(100, percent)) : null;
    if (bar) bar.style.width = value === null ? '0%' : `${value}%`;
    meter.classList.toggle('is-high', value !== null && value >= 70 && value < 85);
    meter.classList.toggle('is-critical', value !== null && value >= 85);
    const label = meter.querySelector('[data-meter-value]');
    if (label) label.textContent = value === null ? '—' : `${Math.round(value)}%`;
  };

  card.querySelectorAll('[data-meter]').forEach((meter) => paintMeter(meter, meter.dataset.percent === '' ? null : Number(meter.dataset.percent)));
  card.querySelectorAll('[data-worker-seen]').forEach((node) => { node.textContent = ago(node.dataset.seenAt); });
  document.querySelectorAll('form[data-confirm]').forEach((form) => form.addEventListener('submit', (event) => {
    if (!window.confirm(form.dataset.confirm)) event.preventDefault();
  }));

  const render = (payload) => {
    (payload.workers || []).forEach((worker) => {
      const node = card.querySelector(`[data-worker-id="${worker.id}"]`);
      if (!node) return;
      node.classList.remove('is-online', 'is-offline', 'is-pending');
      node.classList.add(`is-${worker.state}`);
      node.classList.toggle('is-busy', Boolean(worker.busy));
      const state = node.querySelector('[data-worker-state]');
      if (state) state.textContent = data[`label${worker.state.charAt(0).toUpperCase()}${worker.state.slice(1)}`] || worker.state;
      const pending = worker.state === 'pending';
      const pairingHelp = node.querySelector('[data-worker-pairing-help]');
      if (pairingHelp) pairingHelp.hidden = !pending;
      const paired = node.querySelector('[data-worker-paired]');
      if (paired) paired.hidden = pending;
      const seen = node.querySelector('[data-worker-seen]');
      if (seen) { seen.dataset.seenAt = worker.last_seen || ''; seen.textContent = ago(worker.last_seen); }
      const version = node.querySelector('[data-worker-version]');
      if (version) version.textContent = worker.version || '—';
      const m = worker.metrics || {};
      const details = {
        cpu: typeof m.cpu_count === 'number' ? `${m.cpu_count} ${data.labelCores}` : '',
        memory: typeof m.mem_total === 'number' ? `${bytes(m.mem_used)} ${data.labelOf} ${bytes(m.mem_total)}` : '',
        disk: typeof m.disk_total === 'number' ? `${bytes(m.disk_used)} ${data.labelOf} ${bytes(m.disk_total)}` : '',
      };
      node.querySelectorAll('[data-meter]').forEach((meter) => {
        const key = meter.dataset.meter;
        paintMeter(meter, worker.usage ? worker.usage[key] : null);
        const detail = meter.querySelector('[data-meter-detail]');
        if (detail) detail.textContent = details[key] || '';
      });
      const set = (key, text) => { const target = node.querySelector(`[data-stat="${key}"]`); if (target) target.textContent = text; };
      set('network', `↓ ${bytes(m.net_rx_bps)}/s · ↑ ${bytes(m.net_tx_bps)}/s`);
      const perMinute = typeof m.jobs_last_minute === 'number' ? m.jobs_last_minute : 0;
      set('executions', `${(perMinute / 60).toLocaleString(document.documentElement.lang || 'pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 2 })} ${data.labelPerSecond} · ${perMinute} ${data.labelLastMinute}`);
      set('whatsapp', (data.labelNumbers || '').replace(':numbers', String(worker.whatsapp?.numbers ?? 0)).replace(':streams', String(worker.whatsapp?.streams ?? 0)));
      const busy = node.querySelector('[data-worker-busy]');
      if (busy) busy.hidden = !worker.busy;
      const waiting = node.querySelector('[data-worker-no-metrics]');
      if (waiting) waiting.hidden = Object.keys(m).length > 0;
    });
    const summary = (key, text) => { const target = document.querySelector(`[data-summary="${key}"]`); if (target) target.textContent = text; };
    const workers = payload.workers || [];
    summary('online', `${workers.filter((w) => w.state === 'online').length}/${workers.filter((w) => w.state !== 'pending').length}`);
    if (payload.queue) summary('queue', String((payload.queue.queued || 0) + (payload.queue.claimed || 0)));
  };

  let timer = null;
  const syncStatus = card.querySelector('[data-workers-sync]');
  // Keeps the last values on failure, but says so: the next tick tries again.
  const refresh = async () => {
    try {
      render(await GrupizoFeedback.json(data.workersStatusUrl, { cache: 'no-store', timeout: 8000 }));
      if (syncStatus) syncStatus.hidden = true;
    } catch (_) {
      if (syncStatus) { syncStatus.textContent = data.labelSyncFailed || ''; syncStatus.hidden = false; }
    }
  };
  const schedule = () => {
    window.clearInterval(timer);
    timer = toggle && toggle.checked ? window.setInterval(() => { if (!document.hidden) refresh(); }, 5000) : null;
  };
  try { if (toggle && window.localStorage.getItem(storageKey) === 'off') toggle.checked = false; } catch (_) { /* storage unavailable */ }
  toggle?.addEventListener('change', () => {
    try { window.localStorage.setItem(storageKey, toggle.checked ? 'on' : 'off'); } catch (_) { /* storage unavailable */ }
    if (toggle.checked) refresh();
    schedule();
  });
  schedule();
  window.setInterval(() => card.querySelectorAll('[data-worker-seen]').forEach((node) => { node.textContent = ago(node.dataset.seenAt); }), 1000);
})();
