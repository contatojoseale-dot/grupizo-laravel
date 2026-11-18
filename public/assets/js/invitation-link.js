// The token is read only from the URL fragment and posted in the body, never queried over GET.
(() => {
  const token = new URLSearchParams(location.hash.slice(1)).get('token');
  const selector = new URLSearchParams(location.search).get('selector');
  if (!/^[a-f0-9]{64}$/.test(token || '') || !/^[a-f0-9]{18}$/.test(selector || '')) return;
  history.replaceState(null, '', location.pathname + location.search);
  const form = document.createElement('form');
  form.method = 'post'; form.action = location.pathname;
  const payload = {selector, token, invite_preview: '1'};
  const csrf = document.querySelector?.('meta[name="csrf-token"]')?.getAttribute?.('content');
  if (csrf) payload._token = csrf;
  for (const [name, value] of Object.entries(payload)) {
    const input = document.createElement('input'); input.type = 'hidden'; input.name = name; input.value = value; form.append(input);
  }
  document.body.append(form); form.submit();
})();
