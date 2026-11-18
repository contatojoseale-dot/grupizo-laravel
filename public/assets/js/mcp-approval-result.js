// Countdown back to the AI app after an approved MCP operation; "stay" cancels it.
(() => {
  const card = document.querySelector('[data-mcp-return]');
  if (!card) return;
  const target = card.dataset.mcpReturn || '';
  if (!/^https:\/\//.test(target)) return;
  const total = Math.max(1, Number(card.dataset.mcpSeconds) || 5);
  const template = card.dataset.mcpCountdownText || '';
  const label = card.querySelector('[data-mcp-countdown-label]');
  const bar = card.querySelector('[data-mcp-countdown-bar]');
  const countdown = card.querySelector('.mcp-result-countdown');
  const started = performance.now();
  let frame = 0;
  let cancelled = false;

  const tick = (now) => {
    if (cancelled) return;
    const elapsed = (now - started) / 1000;
    const remaining = Math.max(0, total - elapsed);
    if (label) label.textContent = template.replace('{s}', String(Math.ceil(remaining)));
    if (bar) bar.style.transform = `scaleX(${remaining / total})`;
    if (remaining <= 0) {
      window.location.assign(target);
      return;
    }
    frame = requestAnimationFrame(tick);
  };
  frame = requestAnimationFrame(tick);

  const cancel = () => {
    cancelled = true;
    cancelAnimationFrame(frame);
    if (countdown) countdown.hidden = true;
  };
  card.querySelector('[data-mcp-stay]')?.addEventListener('click', cancel);
  document.addEventListener('visibilitychange', () => { if (document.hidden) cancel(); }, { once: true });
})();
