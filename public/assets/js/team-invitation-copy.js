document.querySelectorAll('[data-copy-invitation]').forEach((button) => {
  button.addEventListener('click', async () => {
    const card = button.closest('section');
    const input = card?.querySelector('[data-invitation-link]');
    const status = card?.querySelector('[data-invitation-copy-status]');
    if (!input || !status) return;
    try {
      await navigator.clipboard.writeText(input.value);
      status.textContent = button.dataset.copied;
    } catch {
      input.focus();
      input.select();
      status.textContent = button.dataset.copyFallback;
    }
  });
});
