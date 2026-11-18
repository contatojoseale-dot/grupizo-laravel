const domainDialog = document.querySelector('#domain-dialog');
const domainClientId = domainDialog?.querySelector('[data-domain-client-id]');
const domainHostname = domainDialog?.querySelector('[data-domain-hostname-input]');
const domainTitle = domainDialog?.querySelector('[data-domain-dialog-title]');

document.querySelectorAll('[data-domain-open]').forEach((button) => button.addEventListener('click', () => {
  if (!(domainDialog instanceof HTMLDialogElement)) return;
  if (domainClientId instanceof HTMLInputElement) domainClientId.value = button.dataset.clientId || '';
  if (domainHostname instanceof HTMLInputElement) domainHostname.value = button.dataset.currentHostname || '';
  if (domainTitle) domainTitle.textContent = GrupizoI18n.t('settings.domains.domain_for_client', { client: button.dataset.clientName || GrupizoI18n.t('settings.domains.unknown_client') });
  domainDialog.showModal();
  window.setTimeout(() => domainHostname?.focus(), 40);
}));
domainDialog?.querySelectorAll('[data-domain-dialog-close]').forEach((button) => button.addEventListener('click', () => domainDialog.close()));

const removeDialog = document.querySelector('#domain-remove-dialog');
const removeId = removeDialog?.querySelector('[data-domain-remove-id]');
const removeHost = removeDialog?.querySelector('[data-domain-remove-host]');
document.querySelectorAll('[data-domain-remove-open]').forEach((button) => button.addEventListener('click', () => {
  if (!(removeDialog instanceof HTMLDialogElement)) return;
  if (removeId instanceof HTMLInputElement) removeId.value = button.dataset.domainId || '';
  if (removeHost) removeHost.textContent = button.dataset.domainHostname || '';
  removeDialog.showModal();
}));
removeDialog?.querySelectorAll('[data-domain-remove-close]').forEach((button) => button.addEventListener('click', () => removeDialog.close()));

[domainDialog, removeDialog].forEach((dialog) => dialog?.addEventListener('click', (event) => {
  if (event.target === dialog) dialog.close();
}));
