(() => {
  const openDialog = (id) => {
    const dialog = document.getElementById(id);
    if (dialog instanceof HTMLDialogElement && !dialog.open) dialog.showModal();
  };
  document.querySelectorAll('[data-mcp-open]').forEach((button) => button.addEventListener('click', () => openDialog(button.dataset.mcpOpen)));
  document.querySelectorAll('[data-mcp-close]').forEach((button) => button.addEventListener('click', () => button.closest('dialog')?.close()));
  document.querySelectorAll('[data-mcp-confirm]').forEach((button) => button.addEventListener('click', () => {
    button.closest('dialog')?.close();
    openDialog(button.dataset.mcpConfirm);
  }));
  document.querySelectorAll('.mcp-dialog').forEach((dialog) => dialog.addEventListener('click', (event) => {
    if (event.target === dialog) dialog.close();
  }));
  const tabs = [...document.querySelectorAll('.mcp-tabs [role=tab]')];
  const selectTab = (tab) => {
    tabs.forEach((item) => {
      const selected = item === tab;
      item.setAttribute('aria-selected', String(selected));
      item.tabIndex = selected ? 0 : -1;
      document.getElementById(item.getAttribute('aria-controls')).hidden = !selected;
    });
    tab.focus();
  };
  tabs.forEach((tab, index) => {
    tab.addEventListener('click', () => selectTab(tab));
    tab.addEventListener('keydown', (event) => {
      if (event.key === 'ArrowRight' || event.key === 'ArrowLeft') {
        event.preventDefault();
        selectTab(tabs[(index + (event.key === 'ArrowRight' ? 1 : tabs.length - 1)) % tabs.length]);
      }
    });
  });
  let toastTimer;
  const toast = (message) => {
    let element = document.querySelector('.mcp-toast');
    if (!element) {
      element = document.createElement('div');
      element.className = 'mcp-toast';
      element.setAttribute('role', 'status');
      document.body.append(element);
    }
    element.textContent = message;
    element.hidden = false;
    clearTimeout(toastTimer);
    toastTimer = setTimeout(() => { element.hidden = true; }, 4000);
  };
  document.querySelectorAll('[data-mcp-copy]').forEach((button) => button.addEventListener('click', async () => {
    const url = button.closest('[data-mcp-url]')?.dataset.mcpUrl;
    if (!url) return;
    try {
      await navigator.clipboard.writeText(url);
      toast(document.body.dataset.mcpCopySuccess);
    } catch (_) {
      toast(document.body.dataset.mcpCopyError);
    }
  }));
})();
