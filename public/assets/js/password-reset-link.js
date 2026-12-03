(() => {
  const form = document.querySelector('form[data-password-reset-link]');
  const token = new URLSearchParams(location.hash.slice(1)).get('token');
  if (!(form instanceof HTMLFormElement) || !/^[a-f0-9]{64}$/.test(token || '')) return;

  history.replaceState(null, '', location.pathname);
  form.elements.namedItem('token').value = token;
  form.submit();
})();
