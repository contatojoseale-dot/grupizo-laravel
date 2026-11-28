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
  const toast = (message, type = 'success') => {
    if (!message) return;
    if (window.GrupizoToast?.show) {
      window.GrupizoToast.show(type, message);
      return;
    }
    let element = document.querySelector('.mcp-toast');
    if (!element) {
      element = document.createElement('div');
      element.className = 'mcp-toast';
      element.setAttribute('role', type === 'error' ? 'alert' : 'status');
      if (typeof element.showPopover === 'function') element.setAttribute('popover', 'manual');
      document.body.append(element);
    }
    element.textContent = message;
    element.hidden = false;
    if (typeof element.showPopover === 'function') {
      if (element.matches(':popover-open')) element.hidePopover();
      element.showPopover();
    }
    clearTimeout(toastTimer);
    toastTimer = setTimeout(() => {
      if (typeof element.hidePopover === 'function' && element.matches(':popover-open')) element.hidePopover();
      element.hidden = true;
    }, 4000);
  };
  const copyText = async (value, host) => {
    if (navigator.clipboard?.writeText) {
      try {
        await navigator.clipboard.writeText(value);
        return true;
      } catch (_) {
        // Segue para o fallback de seleção quando a API de área de transferência é recusada.
      }
    }
    const field = document.createElement('textarea');
    field.value = value;
    field.setAttribute('readonly', '');
    field.style.position = 'fixed';
    field.style.opacity = '0';
    (host || document.body).append(field);
    field.select();
    let copied = false;
    try {
      copied = document.execCommand('copy');
    } catch (_) {
      copied = false;
    }
    field.remove();
    return copied;
  };
  document.querySelectorAll('[data-mcp-copy]').forEach((button) => button.addEventListener('click', async () => {
    const url = button.closest('[data-mcp-url]')?.dataset.mcpUrl;
    if (!url) return;
    const ok = await copyText(url, button.closest('dialog') || document.body);
    if (ok) {
      toast(document.body.dataset.mcpCopySuccess, 'success');
    } else {
      toast(document.body.dataset.mcpCopyError, 'error');
    }
  }));
})();
