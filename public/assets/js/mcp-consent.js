(() => {
  const form = document.querySelector('[data-mcp-consent-form]');
  if (!form) return;
  const rows = [...form.querySelectorAll('[data-mcp-permission]')];
  const permissionSearch = form.querySelector('[data-mcp-permission-search]');
  const normalize = (value) => value.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLocaleLowerCase();
  const clearGroupValidity = (name) => {
    form.querySelectorAll(`input[name="${name}"]`).forEach((option) => option.setCustomValidity(''));
  };
  const updatePermissions = () => {
    const write = form.querySelector('[data-mcp-mode]:checked')?.value === 'write';
    const term = normalize(permissionSearch?.value.trim() || '');
    rows.forEach((row) => {
      const input = row.querySelector('input');
      const unavailable = !write && row.dataset.write === 'true';
      if (unavailable) input.checked = false;
      input.disabled = unavailable;
      row.hidden = unavailable || !normalize(row.textContent).includes(term);
    });
    const empty = form.querySelector('[data-mcp-permission-empty]');
    if (empty) empty.hidden = rows.some((row) => !row.hidden);
    clearGroupValidity('scopes[]');
  };
  form.querySelectorAll('[data-mcp-mode]').forEach((input) => input.addEventListener('change', updatePermissions));
  permissionSearch?.addEventListener('input', updatePermissions);
  form.querySelector('[data-mcp-select-all]')?.addEventListener('click', () => {
    rows.forEach((row) => {
      if (!row.hidden) row.querySelector('input').checked = true;
    });
    clearGroupValidity('scopes[]');
  });
  form.querySelector('[data-mcp-clear-all]')?.addEventListener('click', () => {
    rows.forEach((row) => { row.querySelector('input').checked = false; });
    clearGroupValidity('scopes[]');
  });
  form.addEventListener('change', (event) => {
    if (event.target instanceof HTMLInputElement && (event.target.name === 'scopes[]' || event.target.name === 'client_ids[]')) {
      clearGroupValidity(event.target.name);
    }
  });
  // Enter em campos de busca, rádios ou caixas não deve disparar o primeiro submit do formulário (Cancelar/deny).
  form.addEventListener('keydown', (event) => {
    if (event.key === 'Enter' && event.target instanceof HTMLInputElement) {
      event.preventDefault();
    }
  });
  updatePermissions();

  const search = form.querySelector('[data-mcp-client-search]');
  const updateClients = () => {
    if (!search) return;
    const term = search.value.trim().toLocaleLowerCase();
    form.querySelectorAll('[data-mcp-client-name]').forEach((row) => {
      row.hidden = !row.dataset.mcpClientName.includes(term);
    });
  };
  if (search) {
    search.addEventListener('input', updateClients);
  }

  form.addEventListener('submit', (event) => {
    clearGroupValidity('scopes[]');
    clearGroupValidity('client_ids[]');
    if (event.submitter?.value !== 'approve') return;
    for (const [name, message] of [
      ['scopes[]', form.dataset.scopeError],
      ['client_ids[]', form.dataset.clientError],
    ]) {
      const options = [...form.querySelectorAll(`input[name="${name}"]`)];
      if (options.some((option) => option.checked)) continue;
      event.preventDefault();
      let target = options.find((option) => !option.disabled && !option.closest('[hidden]'));
      if (!target) {
        if (name === 'scopes[]' && permissionSearch && permissionSearch.value !== '') {
          permissionSearch.value = '';
          updatePermissions();
        } else if (name === 'client_ids[]' && search && search.value !== '') {
          search.value = '';
          updateClients();
        }
        target = options.find((option) => !option.disabled && !option.closest('[hidden]')) || options[0];
      }
      if (target) {
        target.setCustomValidity(message || '');
        target.reportValidity();
      }
      return;
    }
  });
})();
