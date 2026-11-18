document.querySelector('[data-copy-invitation]')?.addEventListener('click', async (event) => {
  const input = document.querySelector('[data-invitation-link]');
  const status = document.querySelector('[data-invitation-copy-status]');
  const button = event.currentTarget;
  if (!input || !status || !button) return;
  try {
    await navigator.clipboard.writeText(input.value);
    status.textContent = button.dataset.copied;
  } catch {
    input.focus(); input.select(); status.textContent = button.dataset.copyFallback;
  }
});
