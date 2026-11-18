const campaignDialog = document.querySelector('[data-campaign-dialog]');
const campaignForm = campaignDialog?.querySelector('[data-campaign-form]');
const campaignSteps = [...(campaignDialog?.querySelectorAll('[data-campaign-step]') ?? [])];
const campaignClient = campaignDialog?.querySelector('[data-campaign-client]');
const campaignAccount = campaignDialog?.querySelector('[data-campaign-account]');
const campaignAccountHelp = campaignDialog?.querySelector('[data-campaign-account-help]');
const campaignName = campaignDialog?.querySelector('[data-campaign-name]');
const campaignMessage = campaignDialog?.querySelector('[data-campaign-message]');
const campaignConsent = campaignDialog?.querySelector('[data-campaign-consent]');
const campaignStructure = campaignDialog?.querySelector('[data-campaign-structure]');
const campaignStructureHelp = campaignDialog?.querySelector('[data-campaign-structure-help]');
const campaignGroupName = campaignDialog?.querySelector('[data-campaign-group-name]');
const campaignGroupAccess = campaignDialog?.querySelector('[data-campaign-group-access]');
const campaignGroupCapacity = campaignDialog?.querySelector('[data-campaign-group-capacity]');
const campaignGroupAdminOnly = campaignDialog?.querySelector('[data-campaign-group-admin-only]');
const campaignMessageCount = campaignDialog?.querySelector('[data-campaign-message-count]');
const campaignReviewOrigin = campaignDialog?.querySelector('[data-campaign-review-origin]');
const campaignReviewName = campaignDialog?.querySelector('[data-campaign-review-name]');
const campaignReviewGroup = campaignDialog?.querySelector('[data-campaign-review-group]');
const campaignReviewMessage = campaignDialog?.querySelector('[data-campaign-review-message]');
const campaignSubmitButton = campaignDialog?.querySelector('button[type="submit"]');

const showCampaignStep = (step) => {
  campaignSteps.forEach((section) => { section.hidden = section.dataset.campaignStep !== step; });
};

const updateCampaignAccounts = () => {
  if (!campaignAccount) return;
  const availableCount = campaignAccount.querySelectorAll('option:not([value=""])').length;
  campaignAccount.value = '';
  campaignAccount.disabled = availableCount === 0;
  const placeholder = campaignAccount.querySelector('option[value=""]');
  if (placeholder) placeholder.textContent = availableCount === 0 ? GrupizoI18n.t('campaigns.sender.empty') : GrupizoI18n.t('campaigns.sender.placeholder');
};

const updateCampaignMessageCount = () => {
  if (campaignMessageCount) campaignMessageCount.textContent = String(campaignMessage?.value.length || 0);
};

const updateCampaignStructureHelp = () => {
  if (!campaignStructureHelp) return;
  campaignStructureHelp.textContent = campaignStructure?.value === 'community'
    ? GrupizoI18n.t('campaigns.structure.community_help')
    : GrupizoI18n.t('campaigns.structure.group_help');
};

const validateCampaignAccountStep = () => {
  if (!campaignAccount?.value) {
    campaignAccount?.focus();
    campaignAccount?.reportValidity();
    return false;
  }
  return true;
};

const validateCampaignContentStep = () => {
  const fields = [campaignName, campaignMessage, campaignStructure, campaignGroupName, campaignGroupAccess, campaignGroupCapacity, campaignConsent];
  for (const field of fields) {
    if (field && !field.checkValidity()) {
      field.reportValidity();
      return false;
    }
  }
  return true;
};

const updateCampaignReview = () => {
  const selectedAccount = campaignAccount?.selectedOptions?.[0];
  const selectedClient = campaignClient?.selectedOptions?.[0];
  if (campaignReviewOrigin) {
    const clientLabel = selectedClient?.value ? selectedClient.textContent?.trim() : '—';
    const accountLabel = selectedAccount?.value ? selectedAccount.textContent?.split(' · ')[0].trim() : '—';
    campaignReviewOrigin.textContent = GrupizoI18n.t('campaigns.review.origin', { client: clientLabel, account: accountLabel });
  }
  if (campaignReviewName) campaignReviewName.textContent = campaignName?.value.trim() || '—';
  if (campaignReviewGroup) {
    const type = campaignStructure?.value === 'community' ? GrupizoI18n.t('campaigns.structure.community') : GrupizoI18n.t('campaigns.structure.group');
    const access = campaignGroupAccess?.value === 'open' ? GrupizoI18n.t('campaigns.review.access_open') : GrupizoI18n.t('campaigns.review.access_admins');
    const messaging = campaignGroupAdminOnly?.checked ? GrupizoI18n.t('campaigns.review.messages_admins') : GrupizoI18n.t('campaigns.review.messages_open');
    campaignReviewGroup.textContent = GrupizoI18n.t('campaigns.review.group', { type, name: campaignGroupName?.value.trim() || '—', capacity: campaignGroupCapacity?.value || '—', access, messaging });
  }
  if (campaignReviewMessage) campaignReviewMessage.textContent = campaignMessage?.value.trim() || '—';
};

document.querySelectorAll('[data-campaign-modal-open]').forEach((button) => button.addEventListener('click', () => {
  campaignForm?.reset();
  updateCampaignAccounts();
  updateCampaignMessageCount();
  updateCampaignStructureHelp();
  campaignDialog?.querySelectorAll('[data-campaign-image-input], [data-group-image-input]').forEach((input) => input.dispatchEvent(new Event('change')));
  showCampaignStep('account');
  campaignDialog?.showModal();
}));
campaignDialog?.querySelectorAll('[data-campaign-modal-close]').forEach((button) => button.addEventListener('click', () => campaignDialog.close()));
campaignMessage?.addEventListener('input', updateCampaignMessageCount);
campaignStructure?.addEventListener('change', updateCampaignStructureHelp);
campaignForm?.addEventListener('submit', () => {
  if (campaignForm.checkValidity() && campaignSubmitButton) {
    campaignSubmitButton.disabled = true;
    campaignSubmitButton.textContent = GrupizoI18n.t('campaigns.loading.creating');
  }
});

const setupCampaignImageInput = (inputSelector, dropzoneSelector, titleSelector, nameSelector, defaultTitle) => {
  const input = campaignDialog?.querySelector(inputSelector);
  const dropzone = campaignDialog?.querySelector(dropzoneSelector);
  const title = campaignDialog?.querySelector(titleSelector);
  const name = campaignDialog?.querySelector(nameSelector);
  input?.addEventListener('change', () => {
    const file = input.files?.[0];
    if (title) title.textContent = file ? GrupizoI18n.t('campaigns.image.selected') : defaultTitle;
    if (name) name.textContent = file ? GrupizoI18n.t('campaigns.image.file_size', { name: file.name, size: (file.size / 1024 / 1024).toFixed(1) }) : GrupizoI18n.t('campaigns.image.types');
    dropzone?.classList.toggle('is-selected', Boolean(file));
  });
};

setupCampaignImageInput('[data-campaign-image-input]', '[data-campaign-image-dropzone]', '[data-campaign-image-title]', '[data-campaign-image-name]', GrupizoI18n.t('campaigns.image.add_campaign'));
setupCampaignImageInput('[data-group-image-input]', '[data-group-image-dropzone]', '[data-group-image-title]', '[data-group-image-name]', GrupizoI18n.t('campaigns.image.add_group'));
campaignDialog?.querySelectorAll('[data-campaign-next]').forEach((button) => button.addEventListener('click', () => {
  const currentStep = button.closest('[data-campaign-step]')?.dataset.campaignStep;
  if (currentStep === 'account' && validateCampaignAccountStep()) showCampaignStep('content');
  if (currentStep === 'content' && validateCampaignContentStep()) {
    updateCampaignReview();
    showCampaignStep('review');
  }
}));
campaignDialog?.querySelectorAll('[data-campaign-previous]').forEach((button) => button.addEventListener('click', () => {
  const currentStep = button.closest('[data-campaign-step]')?.dataset.campaignStep;
  showCampaignStep(currentStep === 'review' ? 'content' : 'account');
}));

// O mesmo modal atende todos os cards. Os dados seguros da campanha selecionada
// chegam pelos atributos data-* e o servidor valida novamente propriedade e CSRF.
const editCampaignDialog = document.querySelector('[data-edit-campaign-dialog]');
const editCampaignForm = editCampaignDialog?.querySelector('[data-edit-campaign-form]');
const editCampaignId = editCampaignDialog?.querySelector('[data-edit-campaign-id]');
const editCampaignName = editCampaignDialog?.querySelector('[data-edit-campaign-name]');
const editCampaignImageInput = editCampaignDialog?.querySelector('[data-edit-campaign-image-input]');
const editCampaignImageDropzone = editCampaignDialog?.querySelector('[data-edit-campaign-image-dropzone]');
const editCampaignImageTitle = editCampaignDialog?.querySelector('[data-edit-campaign-image-title]');
const editCampaignImageName = editCampaignDialog?.querySelector('[data-edit-campaign-image-name]');
const editCampaignImageHelp = editCampaignDialog?.querySelector('[data-edit-campaign-image-help]');
const editCampaignRemoveWrap = editCampaignDialog?.querySelector('[data-edit-campaign-remove-wrap]');
const editCampaignRemove = editCampaignDialog?.querySelector('[data-edit-campaign-remove]');
const editCampaignSubmit = editCampaignDialog?.querySelector('[data-edit-campaign-submit]');

const resetEditCampaignImageCopy = (hasImage = false) => {
  const file = editCampaignImageInput?.files?.[0];
  if (editCampaignImageTitle) editCampaignImageTitle.textContent = file ? GrupizoI18n.t('campaigns.image.new_selected') : (hasImage ? GrupizoI18n.t('campaigns.image.replace') : GrupizoI18n.t('campaigns.image.add'));
  if (editCampaignImageName) editCampaignImageName.textContent = file ? GrupizoI18n.t('campaigns.image.file_size', { name: file.name, size: (file.size / 1024 / 1024).toFixed(1) }) : GrupizoI18n.t('campaigns.image.types');
  editCampaignImageDropzone?.classList.toggle('is-selected', Boolean(file));
};

document.querySelectorAll('[data-edit-campaign-open]').forEach((button) => button.addEventListener('click', () => {
  editCampaignForm?.reset();
  const hasImage = button.dataset.campaignHasImage === 'true';
  if (editCampaignId) editCampaignId.value = button.dataset.campaignId || '';
  if (editCampaignName) editCampaignName.value = button.dataset.campaignName || '';
  if (editCampaignRemoveWrap) editCampaignRemoveWrap.hidden = !hasImage;
  if (editCampaignImageHelp) editCampaignImageHelp.textContent = hasImage
    ? GrupizoI18n.t('campaigns.image.replace_help')
    : GrupizoI18n.t('campaigns.image.add_help');
  resetEditCampaignImageCopy(hasImage);
  editCampaignDialog?.showModal();
  window.setTimeout(() => editCampaignName?.focus(), 0);
}));

editCampaignImageInput?.addEventListener('change', () => {
  if (editCampaignImageInput.files?.[0] && editCampaignRemove) editCampaignRemove.checked = false;
  resetEditCampaignImageCopy(!editCampaignRemoveWrap?.hidden);
});

editCampaignRemove?.addEventListener('change', () => {
  if (!editCampaignRemove.checked || !editCampaignImageInput) return;
  editCampaignImageInput.value = '';
  resetEditCampaignImageCopy(true);
});

editCampaignDialog?.querySelectorAll('[data-edit-campaign-close]').forEach((button) => button.addEventListener('click', () => editCampaignDialog.close()));
editCampaignForm?.addEventListener('submit', () => {
  if (editCampaignForm.checkValidity() && editCampaignSubmit) {
    editCampaignSubmit.disabled = true;
    editCampaignSubmit.textContent = GrupizoI18n.t('campaigns.loading.saving');
  }
});

const deleteCampaignDialog = document.querySelector('[data-delete-campaign-dialog]');
const deleteCampaignId = deleteCampaignDialog?.querySelector('[data-delete-campaign-id]');
const deleteCampaignName = deleteCampaignDialog?.querySelector('[data-delete-campaign-name]');
document.querySelectorAll('[data-delete-campaign-open]').forEach((button) => button.addEventListener('click', () => {
  if (deleteCampaignId) deleteCampaignId.value = button.dataset.campaignId || '';
  if (deleteCampaignName) deleteCampaignName.textContent = button.dataset.campaignName || GrupizoI18n.t('campaigns.delete.fallback_name');
  deleteCampaignDialog?.showModal();
}));
deleteCampaignDialog?.querySelectorAll('[data-delete-campaign-close]').forEach((button) => button.addEventListener('click', () => deleteCampaignDialog.close()));

document.querySelectorAll('[data-copy-smart-link]').forEach((button) => button.addEventListener('click', async () => {
  const link = button.dataset.smartLink || '';
  if (!link) return;
  try {
    await navigator.clipboard.writeText(link);
  } catch {
    const temporaryInput = document.createElement('input');
    temporaryInput.value = link;
    temporaryInput.setAttribute('readonly', '');
    temporaryInput.style.position = 'fixed';
    temporaryInput.style.opacity = '0';
    document.body.append(temporaryInput);
    temporaryInput.select();
    document.execCommand('copy');
    temporaryInput.remove();
  }
  const label = button.textContent;
  button.textContent = GrupizoI18n.t('campaigns.link.copied');
  window.setTimeout(() => { button.textContent = label; }, 1800);
}));
