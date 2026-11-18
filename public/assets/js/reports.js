(() => {
  'use strict';
  const dialog = document.querySelector('[data-report-dialog]');
  if (!(dialog instanceof HTMLDialogElement)) return;
  const form = dialog.querySelector('[data-report-form]');
  const campaign = dialog.querySelector('[data-report-campaign]');
  const period = dialog.querySelector('[data-report-period]');
  const customDates = dialog.querySelector('[data-report-custom-dates]');
  const error = dialog.querySelector('[data-report-form-error]');
  const submit = dialog.querySelector('[data-report-submit]');

  const updatePeriod = () => {
    const custom = period instanceof HTMLSelectElement && period.value === 'custom';
    if (customDates instanceof HTMLElement) customDates.hidden = !custom;
    customDates?.querySelectorAll('input').forEach((input) => { input.required = custom; });
  };
  const open = () => { updatePeriod(); if (!dialog.open) dialog.showModal(); };
  document.querySelectorAll('[data-report-dialog-open]').forEach((button) => button.addEventListener('click', open));
  dialog.querySelectorAll('[data-report-dialog-close]').forEach((button) => button.addEventListener('click', () => dialog.close()));
  dialog.addEventListener('click', (event) => { if (event.target === dialog) dialog.close(); });
  period?.addEventListener('change', updatePeriod);
  dialog.querySelector('[data-report-sections-toggle]')?.addEventListener('click', (event) => {
    const inputs = Array.from(dialog.querySelectorAll('input[name="sections[]"]'));
    const shouldCheck = inputs.some((input) => !input.checked);
    inputs.forEach((input) => { input.checked = shouldCheck; });
    event.currentTarget.textContent = GrupizoI18n.t(shouldCheck ? 'reports.dialog.deselect_all' : 'reports.dialog.select_all');
  });
  form?.addEventListener('submit', (event) => {
    if (!(campaign instanceof HTMLSelectElement) || campaign.value === '') {
      event.preventDefault();
      if (error instanceof HTMLElement) { error.textContent = GrupizoI18n.t('reports.feedback.select_campaign'); error.hidden = false; }
      campaign?.focus();
      return;
    }
    const checked = dialog.querySelectorAll('input[name="sections[]"]:checked').length;
    if (checked < 1) {
      event.preventDefault();
      if (error instanceof HTMLElement) { error.textContent = GrupizoI18n.t('reports.feedback.select_section'); error.hidden = false; }
      return;
    }
    if (error instanceof HTMLElement) error.hidden = true;
    if (submit instanceof HTMLButtonElement) { submit.disabled = true; submit.textContent = GrupizoI18n.t('reports.feedback.generating'); }
  });
  updatePeriod();
  if (dialog.hasAttribute('data-auto-open')) open();
})();
