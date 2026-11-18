(() => {
  const form = document.querySelector('[data-mcp-consent-form]');
  if (!form) return;
  const rows = [...form.querySelectorAll('[data-mcp-permission]')];
  const permissionSearch = form.querySelector('[data-mcp-permission-search]');
  const normalize = (value) => value.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLocaleLowerCase();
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
  };
  form.querySelectorAll('[data-mcp-mode]').forEach((input) => input.addEventListener('change', updatePermissions));
  permissionSearch?.addEventListener('input', updatePermissions);
  form.querySelector('[data-mcp-select-all]')?.addEventListener('click', () => rows.forEach((row) => {
    if (!row.hidden) row.querySelector('input').checked = true;
  }));
  form.querySelector('[data-mcp-clear-all]')?.addEventListener('click', () => rows.forEach((row) => { row.querySelector('input').checked = false; }));
  updatePermissions();

  const search = form.querySelector('[data-mcp-client-search]');
  if (search) {
    search.addEventListener('input', () => {
      const term = search.value.trim().toLocaleLowerCase();
      form.querySelectorAll('[data-mcp-client-name]').forEach((row) => {
        row.hidden = !row.dataset.mcpClientName.includes(term);
      });
    });
  }

  form.addEventListener('submit', (event) => {
    if (event.submitter?.value !== 'approve') return;
    for (const [name, message] of [
      ['scopes[]', form.dataset.scopeError],
      ['client_ids[]', form.dataset.clientError],
    ]) {
      const options = [...form.querySelectorAll(`input[name="${name}"]`)];
      if (options.some((option) => option.checked)) continue;
      event.preventDefault();
      if (options[0]) {
        options[0].setCustomValidity(message || '');
        options[0].reportValidity();
        options[0].addEventListener('change', () => options[0].setCustomValidity(''), { once: true });
      }
      return;
    }
  });
})();
