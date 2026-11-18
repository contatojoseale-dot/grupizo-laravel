(() => {
  'use strict';
  const dialog = document.querySelector('[data-team-dialog]');
  if (!(dialog instanceof HTMLDialogElement)) return;
  const form = dialog.querySelector('form');
  const title = dialog.querySelector('[data-team-title]');
  const kicker = dialog.querySelector('[data-team-kicker]');
  const name = dialog.querySelector('[data-team-name]');
  const email = dialog.querySelector('[data-team-email]');
  const memberId = dialog.querySelector('[data-team-id]');
  const action = dialog.querySelector('[data-team-action]');
  const submit = dialog.querySelector('[data-team-submit]');
  const clientList = dialog.querySelector('[data-team-clients]');
  const danger = dialog.querySelector('[data-team-danger]');
  const status = dialog.querySelector('[data-team-status]');
  const statusButton = dialog.querySelector('[data-team-status-button]');
  const setClientVisibility = () => {
    const selected = dialog.querySelector('[data-team-scope]:checked');
    if (clientList) clientList.hidden = !(selected instanceof HTMLInputElement) || selected.value !== 'specific';
  };
  const reset = () => {
    form?.reset();
    if (title) title.textContent = GrupizoI18n.t('settings.team.add_member');
    if (kicker) kicker.textContent = GrupizoI18n.t('settings.team.new_access');
    if (name instanceof HTMLInputElement) name.value = '';
    if (email instanceof HTMLInputElement) { email.value = ''; email.disabled = false; }
    if (memberId instanceof HTMLInputElement) memberId.value = '';
    if (action instanceof HTMLInputElement) action.value = 'invite';
    if (submit) submit.textContent = GrupizoI18n.t('settings.team.send_invite');
    if (danger instanceof HTMLElement) danger.hidden = true;
    dialog.querySelectorAll('[name="client_ids[]"]').forEach((input) => { if (input instanceof HTMLInputElement) input.checked = false; });
    setClientVisibility();
  };
  document.querySelectorAll('[data-team-add]').forEach((button) => button.addEventListener('click', () => { reset(); dialog.showModal(); }));
  document.querySelectorAll('[data-team-edit]').forEach((button) => button.addEventListener('click', () => {
    reset();
    let member; try { member = JSON.parse(button.getAttribute('data-member') || '{}'); } catch { return; }
    if (title) title.textContent = GrupizoI18n.t('settings.team.edit_member');
    if (kicker) kicker.textContent = GrupizoI18n.t('settings.team.team_permissions');
    if (name instanceof HTMLInputElement) name.value = member.name || '';
    if (email instanceof HTMLInputElement) { email.value = member.email || ''; email.disabled = true; }
    if (memberId instanceof HTMLInputElement) memberId.value = String(member.id || '');
    if (action instanceof HTMLInputElement) action.value = 'update';
    if (submit) submit.textContent = GrupizoI18n.t('common.save_changes');
    const scope = dialog.querySelector(`[data-team-scope][value="${member.allClients ? 'all' : 'specific'}"]`);
    if (scope instanceof HTMLInputElement) scope.checked = true;
    const ids = new Set((member.clientIds || []).map(String));
    dialog.querySelectorAll('[name="client_ids[]"]').forEach((input) => { if (input instanceof HTMLInputElement) input.checked = ids.has(input.value); });
    if (danger instanceof HTMLElement) danger.hidden = member.status === 'pending';
    const disabled = member.status === 'disabled';
    if (status instanceof HTMLInputElement) status.value = disabled ? 'active' : 'disabled';
    if (statusButton) statusButton.textContent = GrupizoI18n.t(disabled ? 'settings.team.reactivate_access' : 'settings.team.disable_access');
    setClientVisibility(); dialog.showModal();
  }));
  dialog.querySelectorAll('[data-team-close]').forEach((button) => button.addEventListener('click', () => dialog.close()));
  dialog.querySelectorAll('[data-team-scope]').forEach((input) => input.addEventListener('change', setClientVisibility));
  dialog.addEventListener('click', (event) => { if (event.target === dialog) dialog.close(); });
  dialog.querySelector('[data-team-remove]')?.addEventListener('click', (event) => {
    if (!window.confirm(GrupizoI18n.t('settings.team.confirm_remove'))) { event.preventDefault(); return; }
    if (action instanceof HTMLInputElement) action.value = 'remove';
  });
  statusButton?.addEventListener('click', (event) => {
    if (!window.confirm(GrupizoI18n.t('settings.team.confirm_status'))) { event.preventDefault(); return; }
    if (action instanceof HTMLInputElement) action.value = 'status';
  });
})();
