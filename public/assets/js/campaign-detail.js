const dialogs = new Map([...document.querySelectorAll('dialog[id]')].map((dialog) => [dialog.id, dialog]));
const validScheduleId = (value) => /^[1-9]\d*$/.test(String(value || ''));
const invalidScheduleSelection = () => window.GrupizoToast.show('warning', GrupizoI18n.t('campaigns.detail.feedback.agendamento_invalido'));
const scheduleEditReady = (form, idInput, intentInput) => {
  if (intentInput?.value !== '1' && !form.dataset.scheduleEditId) return true;
  if (validScheduleId(form.dataset.scheduleEditId) && idInput?.value === form.dataset.scheduleEditId) return true;
  invalidScheduleSelection();
  return false;
};

document.querySelectorAll('[data-dialog-open]').forEach((button) => button.addEventListener('click', () => {
  const dialog = dialogs.get(button.dataset.dialogOpen || '');
  if (dialog?.showModal) dialog.showModal();
}));

document.addEventListener('click', (event) => {
  const button = event.target instanceof Element ? event.target.closest('[data-dialog-close]') : null;
  if (!(button instanceof HTMLElement) || button.hasAttribute('disabled')) return;
  const dialog = button.closest('dialog');
  if (dialog instanceof HTMLDialogElement && dialog.open) dialog.close();
});

const engagementInfoButtons = [...document.querySelectorAll('.community-instance-stat.is-engagement > button')];
const positionEngagementTooltip = (button) => {
  const tooltip = button.querySelector('.engagement-tooltip');
  if (!tooltip) return;
  const anchor = button.getBoundingClientRect();
  const width = tooltip.getBoundingClientRect().width;
  const height = tooltip.getBoundingClientRect().height;
  const left = Math.max(12, Math.min(anchor.right - width + 8, window.innerWidth - width - 12));
  const above = anchor.top - height - 8;
  const top = above >= 12 ? above : Math.min(anchor.bottom + 8, window.innerHeight - height - 12);
  tooltip.style.setProperty('--engagement-tooltip-left', `${Math.round(left)}px`);
  tooltip.style.setProperty('--engagement-tooltip-top', `${Math.max(12, Math.round(top))}px`);
};
engagementInfoButtons.forEach((button) => {
  button.addEventListener('pointerenter', () => { delete button.dataset.tooltipDismissed; positionEngagementTooltip(button); });
  button.addEventListener('pointerleave', () => { delete button.dataset.tooltipDismissed; });
  button.addEventListener('focus', () => { delete button.dataset.tooltipDismissed; positionEngagementTooltip(button); });
  button.addEventListener('click', () => {
    const opening = button.getAttribute('aria-expanded') !== 'true';
    engagementInfoButtons.forEach((other) => other.setAttribute('aria-expanded', 'false'));
    button.setAttribute('aria-expanded', String(opening));
    if (opening) { delete button.dataset.tooltipDismissed; positionEngagementTooltip(button); }
    else button.dataset.tooltipDismissed = 'true';
  });
});
document.addEventListener('pointerdown', (event) => {
  if (event.target instanceof Element && event.target.closest('.community-instance-stat.is-engagement > button')) return;
  engagementInfoButtons.forEach((button) => { button.setAttribute('aria-expanded', 'false'); button.dataset.tooltipDismissed = 'true'; });
});
document.addEventListener('keydown', (event) => {
  if (event.key === 'Escape') engagementInfoButtons.forEach((button) => { button.setAttribute('aria-expanded', 'false'); button.dataset.tooltipDismissed = 'true'; });
});
window.addEventListener('resize', () => engagementInfoButtons.forEach((button) => {
  if (button.matches(':hover, :focus-visible, [aria-expanded="true"]')) positionEngagementTooltip(button);
}));
window.addEventListener('scroll', () => engagementInfoButtons.forEach((button) => {
  if (button.matches(':hover, :focus-visible, [aria-expanded="true"]')) positionEngagementTooltip(button);
}), { passive: true, capture: true });

document.querySelectorAll('[data-contact-new-tag-toggle]').forEach((button) => button.addEventListener('click', () => {
  const field = button.closest('form')?.querySelector('[data-contact-new-tag-field]');
  if (!field) return;
  field.hidden = !field.hidden;
  button.textContent = field.hidden ? GrupizoI18n.t('campaigns.detail.interface.criar_nova_tag') : GrupizoI18n.t('campaigns.detail.interaction.usar_tag_existente');
  if (!field.hidden) field.querySelector('input')?.focus();
}));

const contactSettingsForm = document.querySelector('[data-contact-settings-form]');
const automaticTagSelect = contactSettingsForm?.querySelector('[data-contact-automatic-tag]');
const updateAutomaticTagChoice = () => {
  const field = contactSettingsForm?.querySelector('[data-contact-automatic-new-tag]');
  const input = field?.querySelector('input');
  const creating = automaticTagSelect?.value === 'new';
  if (field) field.hidden = !creating;
  if (input) { input.disabled = !creating; input.required = creating; }
};
automaticTagSelect?.addEventListener('change', () => {
  updateAutomaticTagChoice();
  if (automaticTagSelect.value === 'new') contactSettingsForm.querySelector('[data-contact-automatic-new-tag] input')?.focus();
});
updateAutomaticTagChoice();
const updateContactCommunitySelection = () => {
  const selection = contactSettingsForm?.querySelector('[data-contact-community-selection]');
  const selectedMode = contactSettingsForm?.querySelector('[data-contact-monitor-mode]:checked');
  if (selection) selection.hidden = selectedMode?.value !== 'selected';
};
contactSettingsForm?.querySelectorAll('[data-contact-monitor-mode]').forEach((input) => input.addEventListener('change', updateContactCommunitySelection));
updateContactCommunitySelection();

document.querySelectorAll('[data-contact-sync-submit]').forEach((button) => {
  const form = button.closest('form');
  form?.addEventListener('submit', (event) => {
    if (event.defaultPrevented || form.dataset.submitting === 'true') return;
    const progress = form.querySelector('[data-contact-manual-progress]');
    if (progress) progress.hidden = false;
  });
  window.addEventListener('pageshow', () => {
    const progress = form?.querySelector('[data-contact-manual-progress]');
    if (progress) progress.hidden = true;
  });
});
const contactManagerDialog=document.querySelector('#campaign-contact-sync-dialog');
const contactConfigurationDialog=document.querySelector('#campaign-contact-settings-dialog');
if(contactManagerDialog?.hasAttribute('data-contact-manager-return')) contactManagerDialog.showModal();
contactConfigurationDialog?.addEventListener('close',()=>contactManagerDialog?.querySelector('[data-dialog-open="campaign-contact-settings-dialog"]')?.focus());
document.querySelector('#campaign-contact-tag-dialog')?.addEventListener('close',()=>contactManagerDialog?.querySelector('[data-dialog-open="campaign-contact-tag-dialog"]')?.focus());

const contactResultDialog = document.querySelector('[data-contact-result-auto-open]');
if (contactResultDialog instanceof HTMLDialogElement) {
  window.setTimeout(() => contactResultDialog.showModal(), 80);
}

const campaignDraftDeleteDialog = document.querySelector('#campaign-draft-delete-dialog');
const summarizeDraftDeleteTitle = (value, maximumLength = 72) => {
  const normalized = String(value || '').replace(/\s+/g, ' ').trim();
  if (normalized === '') return GrupizoI18n.t('campaigns.detail.interface.rascunho_selecionado');
  const characters = [...normalized];
  return characters.length > maximumLength
    ? `${characters.slice(0, maximumLength).join('').trimEnd()}...`
    : normalized;
};
document.querySelectorAll('[data-draft-delete]').forEach((button) => button.addEventListener('click', () => {
  if (!(campaignDraftDeleteDialog instanceof HTMLDialogElement)) return;
  const draftId = campaignDraftDeleteDialog.querySelector('[data-draft-delete-id]');
  const draftName = campaignDraftDeleteDialog.querySelector('[data-draft-delete-name]');
  const draftAction = campaignDraftDeleteDialog.querySelector('[data-draft-delete-action]');
  if (draftId instanceof HTMLInputElement) draftId.value = button.dataset.draftId || '';
  if (draftName) draftName.textContent = summarizeDraftDeleteTitle(button.dataset.draftTitle);
  if (draftAction instanceof HTMLInputElement) {
    draftAction.value = button.dataset.draftType === 'model_update'
      ? 'delete_community_model_draft'
      : 'delete_campaign_broadcast_draft';
  }
  campaignDraftDeleteDialog.showModal();
}));

const welcomeAutomationDialog = document.querySelector('#welcome-dialog');
const welcomeAutomationForm = document.querySelector('[data-welcome-automation-form]');

if (welcomeAutomationDialog && welcomeAutomationForm) {
  const welcomeSteps = [...welcomeAutomationForm.querySelectorAll('[data-welcome-step]')];
  const welcomeProgress = [...welcomeAutomationForm.querySelectorAll('[data-welcome-progress]')];
  const welcomeDeliveries = [...welcomeAutomationForm.querySelectorAll('[data-welcome-delivery]')];
  const welcomeMessages = new Map([...welcomeAutomationForm.querySelectorAll('[data-welcome-message]')]
    .filter((input) => input instanceof HTMLTextAreaElement)
    .map((input) => [input.dataset.welcomeMessage || '', input]));
  const welcomeImages = new Map([...welcomeAutomationForm.querySelectorAll('[data-welcome-image-input]')]
    .filter((input) => input instanceof HTMLInputElement)
    .map((input) => [input.dataset.welcomeImageInput || '', input]));
  const welcomeImageUrls = new Map();
  const welcomeSubmitButtons = [...welcomeAutomationForm.querySelectorAll('[data-welcome-submit]')];
  let welcomeStep = 'delivery';

  const appendWelcomeInlineText = (container, line) => {
    const pattern = /(\*[^*\n]+\*|_[^_\n]+_|~[^~\n]+~|```[^`\n]+```)/g;
    let offset = 0;
    let match;
    while ((match = pattern.exec(line)) !== null) {
      if (match.index > offset) container.append(document.createTextNode(line.slice(offset, match.index)));
      const token = match[0];
      const content = token.startsWith('```') ? token.slice(3, -3) : token.slice(1, -1);
      const element = document.createElement(token.startsWith('*') ? 'strong' : token.startsWith('_') ? 'em' : token.startsWith('~') ? 's' : 'code');
      element.textContent = content;
      container.append(element);
      offset = match.index + token.length;
    }
    if (offset < line.length) container.append(document.createTextNode(line.slice(offset)));
  };

  const selectedWelcomeDeliveries = () => welcomeDeliveries
    .filter((input) => input.checked)
    .map((input) => input.dataset.welcomeDelivery || '');

  const welcomeStages = () => ['delivery', ...selectedWelcomeDeliveries()];

  const updateWelcomeDelivery = () => {
    welcomeDeliveries.forEach((input) => input.closest('.welcome-delivery-option')?.classList.toggle('is-selected', input.checked));
  };

  const updateWelcomeMessage = (kind) => {
    const messageInput = welcomeMessages.get(kind);
    const message = messageInput?.value || '';
    const count = welcomeAutomationForm.querySelector(`[data-welcome-message-count="${kind}"]`);
    const preview = welcomeAutomationForm.querySelector(`[data-welcome-preview-text="${kind}"]`);
    const previewChat = welcomeAutomationForm.querySelector(`[data-welcome-preview-chat="${kind}"]`);
    if (count) count.textContent = String(message.length);
    if (!preview) return;
    preview.replaceChildren();
    if (message.trim() === '') {
      const hasSelectedImage = Boolean(welcomeImages.get(kind)?.files?.[0]);
      preview.hidden = hasSelectedImage;
      if (hasSelectedImage) return;
      preview.textContent = GrupizoI18n.t('campaigns.detail.interaction.o_texto_da_sua_mensagem_aparecera_aqui');
      return;
    }
    preview.hidden = false;
    message.split('\n').forEach((line, index) => {
      if (index > 0) preview.append(document.createElement('br'));
      appendWelcomeInlineText(preview, line);
    });
    if (previewChat instanceof HTMLElement) previewChat.scrollTop = previewChat.scrollHeight;
  };

  const updateWelcomeImage = (kind) => {
    const imageInput = welcomeImages.get(kind);
    const file = imageInput?.files?.[0] || null;
    const title = welcomeAutomationForm.querySelector(`[data-welcome-image-title="${kind}"]`);
    const name = welcomeAutomationForm.querySelector(`[data-welcome-image-name="${kind}"]`);
    const dropzone = welcomeAutomationForm.querySelector(`[data-welcome-image-dropzone="${kind}"]`);
    const preview = welcomeAutomationForm.querySelector(`[data-welcome-preview-image="${kind}"]`);
    const previousUrl = welcomeImageUrls.get(kind);
    if (previousUrl) URL.revokeObjectURL(previousUrl);
    welcomeImageUrls.delete(kind);
    if (file) {
      const objectUrl = URL.createObjectURL(file);
      welcomeImageUrls.set(kind, objectUrl);
      if (title) title.textContent = GrupizoI18n.t('campaigns.image.selected');
      if (name) name.textContent = GrupizoI18n.t('campaigns.image.file_size', { name: file.name, size: (file.size / 1024 / 1024).toFixed(1) });
      if (preview instanceof HTMLImageElement) {
        preview.src = objectUrl;
        preview.hidden = false;
      }
    } else {
      const hasExistingImage = imageInput?.dataset.welcomeExistingImage === 'true';
      if (title) title.textContent = hasExistingImage ? GrupizoI18n.t('campaigns.image.replace') : GrupizoI18n.t('campaigns.image.add');
      if (name) name.textContent = hasExistingImage ? GrupizoI18n.t('campaigns.detail.feedback.uma_imagem_ja_esta_configurada') : GrupizoI18n.t('campaigns.image.types');
      if (preview instanceof HTMLImageElement) {
        preview.removeAttribute('src');
        preview.hidden = true;
      }
    }
    dropzone?.classList.toggle('is-selected', Boolean(file));
    welcomeAutomationDialog.classList.toggle(
      'has-welcome-image',
      [...welcomeImages.values()].some((input) => Boolean(input.files?.[0])),
    );
  };

  const welcomeHasContent = (kind) => {
    const message = welcomeMessages.get(kind)?.value || '';
    const imageInput = welcomeImages.get(kind);
    return message.trim() !== '' || Boolean(imageInput?.files?.[0]) || imageInput?.dataset.welcomeExistingImage === 'true';
  };

  const showWelcomeStep = (step) => {
    welcomeStep = step;
    const stages = welcomeStages();
    const currentIndex = stages.indexOf(step);
    welcomeAutomationDialog.classList.toggle('is-composer-step', step !== 'delivery');
    welcomeSteps.forEach((section) => {
      const sectionStep = section.dataset.welcomeStep || '';
      section.hidden = sectionStep !== step;
      const stageCopy = section.querySelector('[data-welcome-stage-copy]');
      if (stageCopy) stageCopy.textContent = GrupizoI18n.t('campaigns.detail.interaction.step', { step: Math.max(1, stages.indexOf(sectionStep) + 1), total: stages.length });
      const nextButton = section.querySelector('[data-welcome-next]');
      if (nextButton) nextButton.textContent = stages.indexOf(sectionStep) === stages.length - 1 ? GrupizoI18n.t('campaigns.detail.interface.salvar_automacao') : GrupizoI18n.t('common.continue');
    });
    welcomeProgress.forEach((item) => {
      const itemStep = item.dataset.welcomeProgress || '';
      const itemIndex = stages.indexOf(itemStep);
      item.hidden = itemIndex < 0;
      item.classList.toggle('is-active', itemIndex === currentIndex);
      item.classList.toggle('is-complete', itemIndex >= 0 && itemIndex < currentIndex);
      const number = item.querySelector('b');
      if (number) number.textContent = String(itemIndex + 1);
    });
    updateWelcomeDelivery();
    ['private', 'full'].forEach((kind) => {
      updateWelcomeMessage(kind);
      updateWelcomeImage(kind);
    });
  };

  const wrapWelcomeSelection = (open, close = open) => {
    const message = welcomeMessages.get(welcomeStep);
    if (!(message instanceof HTMLTextAreaElement)) return;
    const start = message.selectionStart;
    const end = message.selectionEnd;
    const selected = message.value.slice(start, end);
    message.setRangeText(`${open}${selected}${close}`, start, end, 'end');
    message.focus();
    message.setSelectionRange(start + open.length, start + open.length + selected.length);
    updateWelcomeMessage(welcomeStep);
  };

  const advanceWelcomeStep = () => {
    const stages = welcomeStages();
    const index = stages.indexOf(welcomeStep);
    const next = stages[index + 1];
    if (!next) {
      welcomeAutomationForm.requestSubmit();
      return;
    }
    const currentMessage = welcomeMessages.get(welcomeStep);
    if (welcomeStep !== 'delivery' && !welcomeHasContent(welcomeStep)) {
      currentMessage?.focus();
      return;
    }
    showWelcomeStep(next);
  };

  const returnWelcomeStep = () => {
    const stages = welcomeStages();
    const index = stages.indexOf(welcomeStep);
    showWelcomeStep(stages[Math.max(0, index - 1)] || 'delivery');
  };

  welcomeDeliveries.forEach((input) => input.addEventListener('change', () => showWelcomeStep(welcomeStep)));
  welcomeMessages.forEach((input, kind) => input.addEventListener('input', () => updateWelcomeMessage(kind)));
  welcomeImages.forEach((input, kind) => input.addEventListener('change', () => {
    updateWelcomeImage(kind);
    updateWelcomeMessage(kind);
  }));
  welcomeAutomationForm.querySelectorAll('[data-welcome-next]').forEach((button) => button.addEventListener('click', advanceWelcomeStep));
  welcomeAutomationForm.querySelectorAll('[data-welcome-back]').forEach((button) => button.addEventListener('click', returnWelcomeStep));
  welcomeAutomationForm.querySelectorAll('[data-welcome-format]').forEach((button) => {
    button.addEventListener('mousedown', (event) => event.preventDefault());
    button.addEventListener('click', () => {
      const format = button.dataset.welcomeFormat;
      if (format === 'bold') wrapWelcomeSelection('*');
      if (format === 'italic') wrapWelcomeSelection('_');
      if (format === 'strike') wrapWelcomeSelection('~');
      if (format === 'mono') wrapWelcomeSelection('```');
      const message = welcomeMessages.get(welcomeStep);
      if (format === 'bullet' && message instanceof HTMLTextAreaElement) {
        const start = message.selectionStart;
        message.setRangeText('• ', start, start, 'end');
        message.focus();
        updateWelcomeMessage(welcomeStep);
      }
    });
  });
  document.querySelectorAll('[data-dialog-open="welcome-dialog"]').forEach((button) => button.addEventListener('click', () => showWelcomeStep('delivery')));
  welcomeAutomationDialog.addEventListener('close', () => welcomeSubmitButtons.forEach((button) => { if (button instanceof HTMLButtonElement) button.disabled = false; }));
  welcomeAutomationForm.addEventListener('submit', (event) => {
    const stages = welcomeStages();
    const pendingMessageStage = stages.slice(1).find((kind) => !welcomeHasContent(kind));
    if (pendingMessageStage) {
      event.preventDefault();
      showWelcomeStep(pendingMessageStage);
      welcomeMessages.get(pendingMessageStage)?.focus();
      return;
    }
    if (welcomeStep !== stages[stages.length - 1]) {
      event.preventDefault();
      advanceWelcomeStep();
    }
  });
  welcomeAutomationForm.querySelectorAll('[data-welcome-preview-time]').forEach((element) => {
    element.textContent = new Intl.DateTimeFormat(document.documentElement.lang || 'pt-BR', { hour: '2-digit', minute: '2-digit' }).format(new Date());
  });
  welcomeAutomationDialog.addEventListener('close', () => {
    welcomeImageUrls.forEach((url) => URL.revokeObjectURL(url));
    welcomeImageUrls.clear();
  });
  showWelcomeStep('delivery');
}

const groupImageInput = document.querySelector('[data-group-image-input]');
const groupImageDropzone = document.querySelector('[data-group-image-dropzone]');
const groupImageTitle = document.querySelector('[data-group-image-title]');
const groupImageName = document.querySelector('[data-group-image-name]');
groupImageInput?.addEventListener('change', () => {
  const file = groupImageInput.files?.[0];
  if (groupImageTitle) groupImageTitle.textContent = file ? GrupizoI18n.t('campaigns.image.selected') : GrupizoI18n.t('campaigns.image.add_group');
  if (groupImageName) groupImageName.textContent = file ? GrupizoI18n.t('campaigns.image.file_size', { name: file.name, size: (file.size / 1024 / 1024).toFixed(1) }) : GrupizoI18n.t('campaigns.image.types');
  groupImageDropzone?.classList.toggle('is-selected', Boolean(file));
});

const groupCropDialog = document.querySelector('#group-image-crop-dialog');
const groupDialog = document.querySelector('#group-dialog');
const groupCropCanvas = document.querySelector('[data-group-crop-canvas]');
const groupCropZoom = document.querySelector('[data-group-crop-zoom]');
let groupCropState = null;

const updateGroupImageLabel = (file = null) => {
  if (groupImageTitle) groupImageTitle.textContent = file ? GrupizoI18n.t('campaigns.detail.interaction.foto_ajustada_e_pronta') : GrupizoI18n.t('campaigns.image.add_group');
  if (groupImageName) groupImageName.textContent = file ? GrupizoI18n.t('campaigns.detail.interaction.file_crop', { name: file.name, size: (file.size / 1024 / 1024).toFixed(1) }) : GrupizoI18n.t('campaigns.image.types');
  groupImageDropzone?.classList.toggle('is-selected', Boolean(file));
};

const releaseGroupCropImage = () => {
  groupCropState = null;
};

const clampGroupCropOffset = () => {
  if (!groupCropState) return;
  const { image, scale } = groupCropState;
  const imageWidth = image.naturalWidth * scale;
  const imageHeight = image.naturalHeight * scale;
  const maxX = Math.max(0, (imageWidth - 640) / 2);
  const maxY = Math.max(0, (imageHeight - 640) / 2);
  groupCropState.offsetX = Math.max(-maxX, Math.min(maxX, groupCropState.offsetX));
  groupCropState.offsetY = Math.max(-maxY, Math.min(maxY, groupCropState.offsetY));
};

const renderGroupCrop = () => {
  if (!groupCropCanvas || !groupCropState) return;
  const context = groupCropCanvas.getContext('2d');
  if (!context) return;
  const { image, scale, offsetX, offsetY } = groupCropState;
  const imageWidth = image.naturalWidth * scale;
  const imageHeight = image.naturalHeight * scale;
  context.fillStyle = '#0b1220';
  context.fillRect(0, 0, 640, 640);
  context.drawImage(image, 320 - imageWidth / 2 + offsetX, 320 - imageHeight / 2 + offsetY, imageWidth, imageHeight);
};

const cancelGroupCrop = () => {
  const returnToGroup = Boolean(groupCropState?.returnToGroup);
  releaseGroupCropImage();
  if (groupImageInput) groupImageInput.value = '';
  updateGroupImageLabel();
  groupCropDialog?.close();
  if (returnToGroup && groupDialog?.showModal) groupDialog.showModal();
};

groupImageInput?.addEventListener('change', () => {
  const file = groupImageInput.files?.[0];
  if (!file || !groupCropDialog?.showModal || !groupCropCanvas || !file.type.startsWith('image/')) return;
  releaseGroupCropImage();
  const returnToGroup = Boolean(groupDialog?.open);
  const reader = new FileReader();
  reader.onload = () => {
    const image = new Image();
    image.onload = () => {
      const minimumScale = Math.max(640 / image.naturalWidth, 640 / image.naturalHeight);
      groupCropState = { image, minimumScale, scale: minimumScale, offsetX: 0, offsetY: 0, dragging: null, returnToGroup };
      if (groupCropZoom) groupCropZoom.value = '100';
      renderGroupCrop();
      if (groupDialog?.open) groupDialog.close();
      groupCropDialog.showModal();
    };
    image.onerror = cancelGroupCrop;
    image.src = typeof reader.result === 'string' ? reader.result : '';
  };
  reader.onerror = cancelGroupCrop;
  reader.readAsDataURL(file);
});

groupCropZoom?.addEventListener('input', () => {
  if (!groupCropState) return;
  groupCropState.scale = groupCropState.minimumScale * (Number(groupCropZoom.value) / 100);
  clampGroupCropOffset();
  renderGroupCrop();
});

groupCropCanvas?.addEventListener('pointerdown', (event) => {
  if (!groupCropState) return;
  groupCropState.dragging = { x: event.clientX, y: event.clientY, offsetX: groupCropState.offsetX, offsetY: groupCropState.offsetY };
  groupCropCanvas.setPointerCapture?.(event.pointerId);
});
groupCropCanvas?.addEventListener('pointermove', (event) => {
  if (!groupCropState?.dragging) return;
  groupCropState.offsetX = groupCropState.dragging.offsetX + ((event.clientX - groupCropState.dragging.x) * (640 / groupCropCanvas.clientWidth));
  groupCropState.offsetY = groupCropState.dragging.offsetY + ((event.clientY - groupCropState.dragging.y) * (640 / groupCropCanvas.clientHeight));
  clampGroupCropOffset();
  renderGroupCrop();
});
const endGroupCropDrag = () => { if (groupCropState) groupCropState.dragging = null; };
groupCropCanvas?.addEventListener('pointerup', endGroupCropDrag);
groupCropCanvas?.addEventListener('pointercancel', endGroupCropDrag);

document.querySelectorAll('[data-group-crop-cancel]').forEach((button) => button.addEventListener('click', cancelGroupCrop));
groupCropDialog?.addEventListener('cancel', (event) => {
  event.preventDefault();
  cancelGroupCrop();
});
document.querySelector('[data-group-crop-apply]')?.addEventListener('click', () => {
  if (!groupCropCanvas || !groupImageInput || !groupCropState) return;
  groupCropCanvas.toBlob((blob) => {
    if (!blob) return;
    const croppedFile = new File([blob], 'foto-do-grupo.jpg', { type: 'image/jpeg', lastModified: Date.now() });
    const transfer = new DataTransfer();
    transfer.items.add(croppedFile);
    groupImageInput.files = transfer.files;
    updateGroupImageLabel(croppedFile);
    const returnToGroup = Boolean(groupCropState?.returnToGroup);
    releaseGroupCropImage();
    groupCropDialog?.close();
    if (returnToGroup && groupDialog?.showModal) groupDialog.showModal();
  }, 'image/jpeg', 0.92);
});

let communityImageInput = document.querySelector('#campaign-community-image-input');
let communityImageDropzone = document.querySelector('#community-template-dialog [data-community-image-dropzone]');
let communityImageTitle = document.querySelector('#community-template-dialog [data-community-image-title]');
let communityImageName = document.querySelector('#community-template-dialog [data-community-image-name]');
communityImageInput?.addEventListener('change', () => {
  const file = communityImageInput.files?.[0];
  if (communityImageTitle) communityImageTitle.textContent = file ? GrupizoI18n.t('campaigns.detail.interaction.capa_selecionada') : GrupizoI18n.t('campaigns.detail.interaction.adicionar_capa_da_comunidade');
  if (communityImageName) communityImageName.textContent = file ? GrupizoI18n.t('campaigns.image.file_size', { name: file.name, size: (file.size / 1024 / 1024).toFixed(1) }) : GrupizoI18n.t('campaigns.image.types');
  communityImageDropzone?.classList.toggle('is-selected', Boolean(file));
});

const communityCropDialog = document.querySelector('#community-image-crop-dialog');
let communityTemplateDialog = document.querySelector('#community-template-dialog');
const communityCropCanvas = document.querySelector('[data-community-crop-canvas]');
const communityCropZoom = document.querySelector('[data-community-crop-zoom]');
let communityCropState = null;

const openCommunityCropDialog = () => {
  if (!communityCropDialog || communityCropDialog.open) return Boolean(communityCropDialog);
  try {
    communityCropDialog.showModal();
    return true;
  } catch {
    try {
      communityCropDialog.show();
      return true;
    } catch {
      communityCropDialog.setAttribute('open', '');
      return true;
    }
  }
};

const updateCommunityImageLabel = (file = null) => {
  const field = communityImageInput?.closest('.profile-photo-field');
  communityImageDropzone = field?.querySelector('[data-community-image-dropzone]') || null;
  communityImageTitle = field?.querySelector('[data-community-image-title]') || null;
  communityImageName = field?.querySelector('[data-community-image-name]') || null;
  const emptyLabel = communityTemplateDialog?.id === 'community-instance-dialog' ? GrupizoI18n.t('campaigns.detail.interface.substituir_capa_desta_comunidade') : GrupizoI18n.t('campaigns.detail.interaction.adicionar_capa_da_comunidade');
  if (communityImageTitle) communityImageTitle.textContent = file ? GrupizoI18n.t('campaigns.detail.interaction.capa_ajustada_e_pronta') : emptyLabel;
  if (communityImageName) communityImageName.textContent = file ? GrupizoI18n.t('campaigns.detail.interaction.file_crop', { name: file.name, size: (file.size / 1024 / 1024).toFixed(1) }) : GrupizoI18n.t('campaigns.image.types');
  communityImageDropzone?.classList.toggle('is-selected', Boolean(file));
};

const releaseCommunityCropImage = () => {
  communityCropState = null;
};

const clampCommunityCropOffset = () => {
  if (!communityCropState) return;
  const { image, scale } = communityCropState;
  const imageWidth = image.naturalWidth * scale;
  const imageHeight = image.naturalHeight * scale;
  const maxX = Math.max(0, (imageWidth - 640) / 2);
  const maxY = Math.max(0, (imageHeight - 640) / 2);
  communityCropState.offsetX = Math.max(-maxX, Math.min(maxX, communityCropState.offsetX));
  communityCropState.offsetY = Math.max(-maxY, Math.min(maxY, communityCropState.offsetY));
};

const renderCommunityCrop = () => {
  if (!communityCropCanvas || !communityCropState) return;
  const context = communityCropCanvas.getContext('2d');
  if (!context) return;
  const { image, scale, offsetX, offsetY } = communityCropState;
  const imageWidth = image.naturalWidth * scale;
  const imageHeight = image.naturalHeight * scale;
  context.fillStyle = '#0b1220';
  context.fillRect(0, 0, 640, 640);
  context.drawImage(image, 320 - imageWidth / 2 + offsetX, 320 - imageHeight / 2 + offsetY, imageWidth, imageHeight);
};

const cancelCommunityCrop = () => {
  const returnToTemplate = Boolean(communityCropState?.returnToTemplate);
  releaseCommunityCropImage();
  if (communityImageInput) communityImageInput.value = '';
  updateCommunityImageLabel();
  communityCropDialog?.close();
  if (returnToTemplate && communityTemplateDialog?.showModal) communityTemplateDialog.showModal();
};

document.querySelectorAll('[data-community-image-input]').forEach((input) => input.addEventListener('change', () => {
  communityImageInput = input;
  communityTemplateDialog = input.closest('dialog');
  const file = input.files?.[0];
  if (!file || !communityCropDialog?.showModal || !communityCropCanvas || !file.type.startsWith('image/')) return;
  releaseCommunityCropImage();
  const returnToTemplate = Boolean(communityTemplateDialog?.open);
  const reader = new FileReader();
  reader.onload = () => {
    const image = new Image();
    image.onload = () => {
      const minimumScale = Math.max(640 / image.naturalWidth, 640 / image.naturalHeight);
      communityCropState = { image, minimumScale, scale: minimumScale, offsetX: 0, offsetY: 0, dragging: null, returnToTemplate };
      if (communityCropZoom) communityCropZoom.value = '100';
      renderCommunityCrop();
      if (communityTemplateDialog?.open) communityTemplateDialog.close();
      window.setTimeout(openCommunityCropDialog, 40);
    };
    image.onerror = cancelCommunityCrop;
    image.src = typeof reader.result === 'string' ? reader.result : '';
  };
  reader.onerror = cancelCommunityCrop;
  reader.readAsDataURL(file);
}));

communityCropZoom?.addEventListener('input', () => {
  if (!communityCropState) return;
  communityCropState.scale = communityCropState.minimumScale * (Number(communityCropZoom.value) / 100);
  clampCommunityCropOffset();
  renderCommunityCrop();
});

communityCropCanvas?.addEventListener('pointerdown', (event) => {
  if (!communityCropState) return;
  communityCropState.dragging = { x: event.clientX, y: event.clientY, offsetX: communityCropState.offsetX, offsetY: communityCropState.offsetY };
  communityCropCanvas.setPointerCapture?.(event.pointerId);
});
communityCropCanvas?.addEventListener('pointermove', (event) => {
  if (!communityCropState?.dragging) return;
  communityCropState.offsetX = communityCropState.dragging.offsetX + ((event.clientX - communityCropState.dragging.x) * (640 / communityCropCanvas.clientWidth));
  communityCropState.offsetY = communityCropState.dragging.offsetY + ((event.clientY - communityCropState.dragging.y) * (640 / communityCropCanvas.clientHeight));
  clampCommunityCropOffset();
  renderCommunityCrop();
});
const endCommunityCropDrag = () => { if (communityCropState) communityCropState.dragging = null; };
communityCropCanvas?.addEventListener('pointerup', endCommunityCropDrag);
communityCropCanvas?.addEventListener('pointercancel', endCommunityCropDrag);

document.querySelectorAll('[data-community-crop-cancel]').forEach((button) => button.addEventListener('click', cancelCommunityCrop));
communityCropDialog?.addEventListener('cancel', (event) => {
  event.preventDefault();
  cancelCommunityCrop();
});
document.querySelector('[data-community-crop-apply]')?.addEventListener('click', () => {
  if (!communityCropCanvas || !communityImageInput || !communityCropState) return;
  communityCropCanvas.toBlob((blob) => {
    if (!blob) return;
    const croppedFile = new File([blob], 'capa-da-comunidade.jpg', { type: 'image/jpeg', lastModified: Date.now() });
    const transfer = new DataTransfer();
    transfer.items.add(croppedFile);
    communityImageInput.files = transfer.files;
    updateCommunityImageLabel(croppedFile);
    const returnToTemplate = Boolean(communityCropState?.returnToTemplate);
    releaseCommunityCropImage();
    communityCropDialog?.close();
    if (returnToTemplate && communityTemplateDialog?.showModal) communityTemplateDialog.showModal();
  }, 'image/jpeg', 0.92);
});

const communityModelForm = document.querySelector('[data-community-model-form]');
const communityModelDialog = document.querySelector('#community-template-dialog');
const communityModelConfirmDialog = document.querySelector('#community-model-confirm-dialog');
const communityModelConfirmation = document.querySelector('[data-community-model-confirmation]');
const communityModelDraftId = document.querySelector('[data-community-model-draft-id]');
const communityModelScheduleId = document.querySelector('[data-community-model-schedule-id]');
const communityModelDeliveryInputs = [...document.querySelectorAll('[data-model-update-delivery]')];
const communityModelSchedule = document.querySelector('[data-model-update-schedule]');
const communityModelScheduledAt = document.querySelector('[data-model-update-scheduled-at]');
const communityModelSteps = [...document.querySelectorAll('[data-community-model-step]')];
const communityModelInitialSteps = [...document.querySelectorAll('[data-community-model-initial-step]')];
const communityModelHeading = communityModelDialog?.querySelector('.community-model-dialog-header h2');
const communityModelOriginalHeading = communityModelHeading?.textContent || '';
const communityModelOriginalImageTitle = communityImageTitle?.textContent || '';
const communityModelOriginalImageName = communityImageName?.textContent || '';

const formatModelScheduleDateTime = (date) => {
  const pad = (value) => String(value).padStart(2, '0');
  return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}T${pad(date.getHours())}:${pad(date.getMinutes())}:${pad(date.getSeconds())}`;
};

const updateCommunityModelDelivery = () => {
  const deliveryMode = communityModelDeliveryInputs.find((input) => input.checked)?.value || 'now';
  const scheduled = deliveryMode === 'scheduled';
  const draft = deliveryMode === 'draft';
  const submit = communityModelForm?.querySelector('[data-community-model-submit]');
  const impactTitle = communityModelForm?.querySelector('[data-community-model-impact-title]');
  const impactCopy = communityModelForm?.querySelector('[data-community-model-impact-copy]');
  communityModelDeliveryInputs.forEach((input) => input.closest('.community-model-delivery-option')?.classList.toggle('is-selected', input.checked));
  if (communityModelSchedule instanceof HTMLElement) {
    communityModelSchedule.hidden = !scheduled;
    communityModelSchedule.classList.toggle('is-hidden', !scheduled);
    communityModelSchedule.setAttribute('aria-hidden', scheduled ? 'false' : 'true');
  }
  if (communityModelScheduledAt instanceof HTMLInputElement) {
    communityModelScheduledAt.disabled = !scheduled;
    communityModelScheduledAt.required = scheduled;
    communityModelScheduledAt.min = formatModelScheduleDateTime(new Date(Date.now() + 6_000));
  }
  if (submit) submit.textContent = draft ? GrupizoI18n.t('campaigns.detail.interface.salvar_rascunho') : GrupizoI18n.t('campaigns.detail.interface.revisar_e_aplicar');
  if (impactTitle) impactTitle.textContent = draft
    ? GrupizoI18n.t('campaigns.detail.interaction.este_rascunho_ainda_nao_sera_aplicado_no_whatsapp')
    : GrupizoI18n.t('campaigns.detail.interface.esta_alteracao_sera_aplicada_no_whatsapp');
  if (impactCopy) impactCopy.textContent = draft
    ? GrupizoI18n.t('campaigns.detail.interaction.voce_podera_revisar_e_executar_esta_atualizacao_na_central_d')
    : GrupizoI18n.t('campaigns.detail.interface.ao_confirmar_as_alteracoes_seguem_para_todas_as_comunidades');
};

communityModelDeliveryInputs.forEach((input) => {
  input.addEventListener('change', updateCommunityModelDelivery);
  input.addEventListener('input', updateCommunityModelDelivery);
});
updateCommunityModelDelivery();

const showCommunityModelStep = (step) => {
  communityModelSteps.forEach((section) => { section.hidden = Number(section.dataset.communityModelStep) !== step; });
  communityModelDialog?.classList.toggle('is-schedule-step', step === 2);
  updateCommunityModelDelivery();
};

const showCommunityModelInitialStep = (step) => {
  communityModelInitialSteps.forEach((section) => { section.hidden = Number(section.dataset.communityModelInitialStep) !== step; });
  communityModelDialog?.classList.toggle('is-initial-rules-step', step === 2);
};

document.querySelector('[data-community-model-next]')?.addEventListener('click', () => {
  const nameInput = communityModelForm?.querySelector('[name="community_name"]');
  if (nameInput instanceof HTMLInputElement && !nameInput.reportValidity()) return;
  showCommunityModelStep(2);
});

document.querySelector('[data-community-model-back]')?.addEventListener('click', () => showCommunityModelStep(1));
document.querySelector('[data-community-model-initial-next]')?.addEventListener('click', () => {
  const nameInput = communityModelForm?.querySelector('[name="community_name"]');
  if (nameInput instanceof HTMLInputElement && !nameInput.reportValidity()) return;
  showCommunityModelInitialStep(2);
});
document.querySelector('[data-community-model-initial-back]')?.addEventListener('click', () => showCommunityModelInitialStep(1));
document.querySelectorAll('[data-dialog-open="community-template-dialog"]').forEach((button) => button.addEventListener('click', () => {
  communityModelForm?.reset();
  if (communityModelForm) communityModelForm.dataset.scheduleEditId = '';
  if (communityModelDraftId instanceof HTMLInputElement) communityModelDraftId.value = '';
  if (communityModelScheduleId instanceof HTMLInputElement) communityModelScheduleId.value = '';
  if (communityModelConfirmation instanceof HTMLInputElement) communityModelConfirmation.value = '';
  if (communityImageInput instanceof HTMLInputElement) communityImageInput.value = '';
  if (communityModelHeading) communityModelHeading.textContent = communityModelOriginalHeading;
  if (communityImageTitle) communityImageTitle.textContent = communityModelOriginalImageTitle;
  if (communityImageName) communityImageName.textContent = communityModelOriginalImageName;
  communityImageDropzone?.classList.remove('is-selected');
  showCommunityModelStep(1);
  showCommunityModelInitialStep(1);
}));

document.querySelectorAll('[data-model-edit-draft]').forEach((button) => button.addEventListener('click', () => {
  if (!(communityModelDialog instanceof HTMLDialogElement) || !communityModelForm) return;
  communityModelForm.reset();
  communityModelForm.dataset.scheduleEditId = '';
  const nameInput = communityModelForm.querySelector('[name="community_name"]');
  const descriptionInput = communityModelForm.querySelector('[name="community_description"]');
  const generalChatInput = communityModelForm.querySelector('[name="community_general_chat"]');
  if (nameInput instanceof HTMLInputElement) nameInput.value = button.dataset.draftName || '';
  if (descriptionInput instanceof HTMLTextAreaElement) descriptionInput.value = button.dataset.draftDescription || '';
  if (generalChatInput instanceof HTMLInputElement) generalChatInput.checked = button.dataset.draftGeneralChat === 'true';
  if (communityModelDraftId instanceof HTMLInputElement) communityModelDraftId.value = button.dataset.draftId || '';
  if (communityModelScheduleId instanceof HTMLInputElement) communityModelScheduleId.value = '';
  if (communityModelConfirmation instanceof HTMLInputElement) communityModelConfirmation.value = '';
  if (communityImageInput instanceof HTMLInputElement) communityImageInput.value = '';
  communityModelDeliveryInputs.forEach((input) => { input.checked = input.value === 'draft'; });
  const hasImage = button.dataset.draftHasImage === 'true';
  if (communityImageTitle) communityImageTitle.textContent = hasImage ? GrupizoI18n.t('campaigns.detail.interaction.imagem_do_rascunho_preservada') : communityModelOriginalImageTitle;
  if (communityImageName) communityImageName.textContent = hasImage ? GrupizoI18n.t('campaigns.detail.interaction.envie_outra_capa_somente_se_quiser_substitui_la') : communityModelOriginalImageName;
  communityImageDropzone?.classList.toggle('is-selected', hasImage);
  if (communityModelHeading) communityModelHeading.textContent = GrupizoI18n.t('campaigns.detail.interaction.editar_rascunho_do_modelo');
  showCommunityModelStep(1);
  showCommunityModelInitialStep(1);
  button.closest('dialog')?.close();
  window.setTimeout(() => communityModelDialog.showModal(), 40);
}));

document.querySelectorAll('[data-schedule-edit][data-schedule-type="model_update"]').forEach((button) => button.addEventListener('click', () => {
  if (!(communityModelDialog instanceof HTMLDialogElement) || !communityModelForm) return;
  if (!validScheduleId(button.dataset.scheduleId)) { invalidScheduleSelection(); return; }
  communityModelForm.reset();
  communityModelForm.dataset.scheduleEditId = button.dataset.scheduleId;
  const nameInput = communityModelForm.querySelector('[name="community_name"]');
  const descriptionInput = communityModelForm.querySelector('[name="community_description"]');
  const generalChatInput = communityModelForm.querySelector('[name="community_general_chat"]');
  if (nameInput instanceof HTMLInputElement) nameInput.value = button.dataset.scheduleModelName || '';
  if (descriptionInput instanceof HTMLTextAreaElement) descriptionInput.value = button.dataset.scheduleModelDescription || '';
  if (generalChatInput instanceof HTMLInputElement) generalChatInput.checked = button.dataset.scheduleGeneralChat === 'true';
  if (communityModelDraftId instanceof HTMLInputElement) communityModelDraftId.value = '';
  if (communityModelScheduleId instanceof HTMLInputElement) communityModelScheduleId.value = button.dataset.scheduleId || '';
  const modelEditIntent = communityModelForm.querySelector('[data-community-model-schedule-edit-intent]');
  if (modelEditIntent instanceof HTMLInputElement) modelEditIntent.value = '1';
  if (communityModelConfirmation instanceof HTMLInputElement) communityModelConfirmation.value = '';
  if (communityImageInput instanceof HTMLInputElement) communityImageInput.value = '';
  communityModelDeliveryInputs.forEach((input) => { input.checked = input.value === 'scheduled'; });
  if (communityModelScheduledAt instanceof HTMLInputElement) communityModelScheduledAt.value = button.dataset.scheduleAt || '';
  const hasImage = button.dataset.scheduleHasImage === 'true';
  if (communityImageTitle) communityImageTitle.textContent = hasImage ? GrupizoI18n.t('campaigns.detail.interaction.imagem_do_agendamento_preservada') : communityModelOriginalImageTitle;
  if (communityImageName) communityImageName.textContent = hasImage ? GrupizoI18n.t('campaigns.detail.interaction.envie_outra_capa_somente_se_quiser_substitui_la') : communityModelOriginalImageName;
  communityImageDropzone?.classList.toggle('is-selected', hasImage);
  if (communityModelHeading) communityModelHeading.textContent = GrupizoI18n.t('campaigns.detail.interaction.editar_agendamento_do_modelo');
  showCommunityModelStep(1);
  showCommunityModelInitialStep(1);
  button.closest('dialog')?.close();
  window.setTimeout(() => communityModelDialog.showModal(), 40);
}));

communityModelForm?.addEventListener('submit', (event) => {
  if (!scheduleEditReady(communityModelForm, communityModelScheduleId, communityModelForm.querySelector('[data-community-model-schedule-edit-intent]'))) { event.preventDefault(); return; }
  if (!communityModelForm.checkValidity()) return;
  const deliveryMode = communityModelDeliveryInputs.find((input) => input.checked)?.value || 'now';
  if (deliveryMode === 'draft' || communityModelConfirmation?.value === 'accepted') return;
  if (!communityModelConfirmDialog?.showModal) return;
  event.preventDefault();
  const scheduled = deliveryMode === 'scheduled';
  const title = communityModelConfirmDialog.querySelector('h2');
  const description = communityModelConfirmDialog.querySelector('section > p:not(.dashboard-kicker)');
  const applyButton = communityModelConfirmDialog.querySelector('[data-community-model-confirm-apply]');
  if (title) title.textContent = scheduled ? GrupizoI18n.t('campaigns.detail.interaction.agendar_este_modelo_para_todas') : GrupizoI18n.t('campaigns.detail.interface.aplicar_este_modelo_em_todas');
  if (description) description.textContent = scheduled
    ? GrupizoI18n.t('campaigns.detail.interaction.nome_descricao_e_a_nova_capa_se_enviada_serao_aplicados_a_to')
    : GrupizoI18n.t('campaigns.detail.interaction.nome_descricao_e_a_nova_capa_se_enviada_serao_aplicados_a_to_2');
  if (applyButton) applyButton.textContent = scheduled ? GrupizoI18n.t('campaigns.detail.interaction.confirmar_agendamento') : GrupizoI18n.t('campaigns.detail.interface.aplicar_em_todas');
  if (communityModelDialog?.open) communityModelDialog.close();
  communityModelConfirmDialog.showModal();
});

document.querySelector('[data-community-model-confirm-cancel]')?.addEventListener('click', () => {
  communityModelConfirmDialog?.close();
  showCommunityModelStep(2);
  if (communityModelDialog?.showModal) communityModelDialog.showModal();
});

document.querySelector('[data-community-model-confirm-apply]')?.addEventListener('click', () => {
  if (!communityModelForm || !communityModelConfirmation) return;
  communityModelConfirmation.value = 'accepted';
  communityModelConfirmDialog?.close();
  communityModelForm.requestSubmit();
});

const communitySettingsForm = document.querySelector('[data-community-settings-form]');
const communitySettingsSteps = [...document.querySelectorAll('[data-community-settings-step]')];
const communitySettingsKicker = document.querySelector('[data-community-settings-kicker]');
const communitySettingsTitle = document.querySelector('[data-community-settings-title]');
const communitySettingsCopy = document.querySelector('[data-community-settings-copy]');

const showCommunitySettingsStep = (step) => {
  communitySettingsSteps.forEach((section) => { section.hidden = Number(section.dataset.communitySettingsStep) !== step; });
  if (communitySettingsKicker) communitySettingsKicker.textContent = step === 1 ? GrupizoI18n.t('campaigns.detail.interface.etapa_1_de_2_seguranca') : GrupizoI18n.t('campaigns.detail.interaction.etapa_2_de_2_entrada_e_estrutura');
  if (communitySettingsTitle) communitySettingsTitle.textContent = step === 1 ? GrupizoI18n.t('campaigns.detail.interface.proteja_a_operacao') : GrupizoI18n.t('campaigns.detail.interaction.defina_as_permissoes');
  if (communitySettingsCopy) communitySettingsCopy.textContent = step === 1
    ? GrupizoI18n.t('campaigns.detail.interface.defina_a_capacidade_e_quem_pode_mudar_os_dados_da_comunidade')
    : GrupizoI18n.t('campaigns.detail.interaction.controle_entrada_inclusao_de_membros_e_criacao_de_grupos');
};

document.querySelector('[data-community-settings-next]')?.addEventListener('click', () => {
  const capacityInput = communitySettingsForm?.querySelector('[name="community_capacity"]');
  if (capacityInput instanceof HTMLInputElement && !capacityInput.reportValidity()) return;
  showCommunitySettingsStep(2);
});
document.querySelector('[data-community-settings-back]')?.addEventListener('click', () => showCommunitySettingsStep(1));
document.querySelectorAll('[data-dialog-open="community-settings-dialog"]').forEach((button) => button.addEventListener('click', () => showCommunitySettingsStep(1)));

document.querySelectorAll('[data-copy-campaign-link]').forEach((button) => button.addEventListener('click', async () => {
  const link = button.dataset.campaignLink || '';
  if (!link) return;
  try {
    await navigator.clipboard.writeText(link);
  } catch {
    const input = document.createElement('input');
    input.value = link;
    input.setAttribute('readonly', '');
    input.style.position = 'fixed';
    input.style.opacity = '0';
    document.body.append(input);
    input.select();
    document.execCommand('copy');
    input.remove();
  }
  const label = button.textContent;
  button.textContent = GrupizoI18n.t('campaigns.link.copied');
  window.setTimeout(() => { button.textContent = label; }, 1800);
}));

const campaignLinkForm = document.querySelector('[data-campaign-link-form]');
const campaignSlugInput = campaignLinkForm?.querySelector('[data-campaign-slug]');
const campaignLinkFeedback = campaignLinkForm?.querySelector('[data-campaign-link-feedback]');
let campaignLinkCheckTimer;
let campaignLinkCheckController;
const checkCampaignLink = () => {
  if (!(campaignLinkForm instanceof HTMLFormElement) || !(campaignSlugInput instanceof HTMLInputElement)) return;
  window.clearTimeout(campaignLinkCheckTimer);
  const slug = campaignSlugInput.value.trim().toLowerCase().replace(/[^a-z0-9-]+/g, '-').replace(/^-+|-+$/g, '');
  if (slug !== campaignSlugInput.value) campaignSlugInput.value = slug;
  if (!campaignSlugInput.checkValidity()) {
    campaignLinkForm.dataset.availability = 'invalid';
    if (campaignLinkFeedback) campaignLinkFeedback.textContent = GrupizoI18n.t('campaigns.detail.interaction.use_letras_minusculas_numeros_e_hifens');
    return;
  }
  campaignLinkCheckTimer = window.setTimeout(async () => {
    campaignLinkCheckController?.abort();
    campaignLinkCheckController = new AbortController();
    if (campaignLinkFeedback) campaignLinkFeedback.textContent = GrupizoI18n.t('campaigns.detail.interaction.verificando_disponibilidade');
    try {
      let payload;
      try {
        payload = await GrupizoFeedback.json(`${campaignLinkForm.dataset.availabilityUrl}&slug=${encodeURIComponent(slug)}`, { signal: campaignLinkCheckController.signal, timeout: 8000 });
      } catch (error) {
        // A API responde 4xx com JSON (link inválido ou em uso): esse JSON continua valendo como resposta.
        if (!(error instanceof GrupizoFeedback.RequestError) || error.kind !== 'http' || !error.payload) throw error;
        payload = error.payload;
      }
      campaignLinkForm.dataset.availability = payload.available ? 'available' : 'unavailable';
      if (campaignLinkFeedback) campaignLinkFeedback.textContent = payload.message || (payload.available ? GrupizoI18n.t('campaigns.detail.interaction.link_disponivel') : GrupizoI18n.t('campaigns.detail.interaction.link_indisponivel'));
    } catch (error) {
      if (error instanceof GrupizoFeedback.RequestError && error.kind === 'aborted') return;
      campaignLinkForm.dataset.availability = 'unknown';
      if (campaignLinkFeedback) campaignLinkFeedback.textContent = GrupizoI18n.t('campaigns.detail.interaction.a_disponibilidade_sera_confirmada_ao_salvar');
    }
  }, 350);
};
campaignSlugInput?.addEventListener('input', checkCampaignLink);
campaignLinkForm?.addEventListener('submit', (event) => {
  if (campaignLinkForm.dataset.availability === 'unavailable') {
    event.preventDefault();
    campaignSlugInput?.focus();
  }
});

const communityInstanceDialog = document.querySelector('#community-instance-dialog');
const communityInstanceId = document.querySelector('[data-community-instance-id]');
const communityInstanceName = document.querySelector('[data-community-instance-name]');
const communityInstanceDescription = document.querySelector('[data-community-instance-description]');
const communityInstanceTitleName = document.querySelector('[data-community-instance-title-name]');
const communityInstanceSequence = document.querySelector('[data-community-instance-sequence]');

document.querySelectorAll('[data-community-instance-edit]').forEach((button) => button.addEventListener('click', () => {
  if (!communityInstanceDialog?.showModal) return;
  if (communityInstanceId) communityInstanceId.value = button.dataset.instanceId || '';
  if (communityInstanceName) communityInstanceName.value = button.dataset.instanceName || '';
  if (communityInstanceDescription) communityInstanceDescription.value = button.dataset.instanceDescription || '';
  if (communityInstanceTitleName) communityInstanceTitleName.textContent = button.dataset.instanceName || GrupizoI18n.t('campaigns.metrics.communities.one');
  if (communityInstanceSequence) communityInstanceSequence.textContent = '#' + (button.dataset.instanceSequence || '');
  const imageInput = communityInstanceDialog.querySelector('[data-community-image-input]');
  if (imageInput instanceof HTMLInputElement) {
    imageInput.value = '';
    const field = imageInput.closest('.profile-photo-field');
    const title = field?.querySelector('[data-community-image-title]');
    const name = field?.querySelector('[data-community-image-name]');
    const dropzone = field?.querySelector('[data-community-image-dropzone]');
    if (title) title.textContent = GrupizoI18n.t('campaigns.detail.interface.substituir_capa_desta_comunidade');
    if (name) name.textContent = GrupizoI18n.t('campaigns.image.types');
    dropzone?.classList.remove('is-selected');
  }
  communityInstanceDialog.showModal();
}));

document.querySelectorAll('#community-instance-dialog [data-community-image-input]').forEach((input) => input.addEventListener('change', () => {
  const file = input.files?.[0];
  const field = input.closest('.profile-photo-field');
  const title = field?.querySelector('[data-community-image-title]');
  const name = field?.querySelector('[data-community-image-name]');
  const dropzone = field?.querySelector('[data-community-image-dropzone]');
  if (title) title.textContent = file ? GrupizoI18n.t('campaigns.detail.interaction.nova_capa_selecionada') : GrupizoI18n.t('campaigns.detail.interface.substituir_capa_desta_comunidade');
  if (name) name.textContent = file ? file.name + ' · ' + (file.size / 1024 / 1024).toFixed(1) + ' MB' : GrupizoI18n.t('campaigns.image.types');
  dropzone?.classList.toggle('is-selected', Boolean(file));
}));

const communityInstanceRemoveDialog = document.querySelector('#community-instance-remove-dialog');
const communityInstanceRemoveId = document.querySelector('[data-community-instance-remove-id]');
const communityInstanceRemoveName = document.querySelector('[data-community-instance-remove-name]');
const primaryReplacementField = communityInstanceRemoveDialog?.querySelector('[data-primary-replacement]');
const primaryReplacementSelect = communityInstanceRemoveDialog?.querySelector('[data-primary-replacement-select]');
const primaryReplacementEmpty = communityInstanceRemoveDialog?.querySelector('[data-primary-replacement-empty]');
const primaryReplacementSubmit = communityInstanceRemoveDialog?.querySelector('[data-primary-replacement-submit]');

document.querySelectorAll('[data-community-instance-remove]').forEach((button) => button.addEventListener('click', () => {
  if (!communityInstanceRemoveDialog?.showModal) return;
  const instanceId = button.dataset.instanceId || '';
  const isPrimary = button.dataset.instancePrimary === '1';
  if (communityInstanceRemoveId) communityInstanceRemoveId.value = instanceId;
  if (communityInstanceRemoveName) communityInstanceRemoveName.textContent = button.dataset.instanceName || GrupizoI18n.t('campaigns.detail.feedback.comunidade_selecionada_2');
  if (primaryReplacementField) primaryReplacementField.hidden = !isPrimary;
  if (primaryReplacementSelect) {
    primaryReplacementSelect.value = '';
    primaryReplacementSelect.disabled = !isPrimary;
    primaryReplacementSelect.required = isPrimary;
    [...primaryReplacementSelect.options].forEach((option) => {
      if (option.value) option.disabled = option.value === instanceId;
    });
    const hasCandidate = [...primaryReplacementSelect.options].some((option) => option.value && !option.disabled);
    if (primaryReplacementEmpty) primaryReplacementEmpty.hidden = !isPrimary || hasCandidate;
    if (primaryReplacementSubmit) primaryReplacementSubmit.disabled = isPrimary && !hasCandidate;
  }
  communityInstanceRemoveDialog.showModal();
}));

const copyText = async (value) => {
  try {
    await navigator.clipboard.writeText(value);
  } catch {
    const input = document.createElement('input');
    input.value = value;
    input.setAttribute('readonly', '');
    input.style.position = 'fixed';
    input.style.opacity = '0';
    document.body.append(input);
    input.select();
    document.execCommand('copy');
    input.remove();
  }
};

const parseCommunityInviteUrl = (value) => {
  try {
    const invite = new URL(typeof value === 'string' ? value : '');
    return invite.protocol === 'https:' && invite.hostname === 'chat.whatsapp.com'
      && /^\/[A-Za-z0-9_-]{8,64}$/.test(invite.pathname) ? invite.href : null;
  } catch { return null; }
};

const communityInviteFeedback = (container, message, state = '') => {
  const feedback = container?.querySelector('[data-community-invite-feedback]');
  if (!feedback) return;
  feedback.textContent = message;
  feedback.dataset.state = state;
  window.clearTimeout(Number(feedback.dataset.timer || 0));
  feedback.dataset.timer = String(window.setTimeout(() => {
    feedback.textContent = '';
    feedback.dataset.state = '';
  }, 2200));
};

document.querySelectorAll('[data-copy-community-link]').forEach((button) => button.addEventListener('click', async () => {
  if (!(button instanceof HTMLButtonElement) || button.disabled || button.classList.contains('is-loading')) return;
  const container = button.closest('[data-community-invite]');
  const invite = parseCommunityInviteUrl(button.dataset.communityLink || '');
  if (!invite) {
    communityInviteFeedback(container, GrupizoI18n.t('campaigns.detail.interaction.atualize_o_link_primeiro'), 'error');
    return;
  }
  button.classList.add('is-loading');
  try {
    await copyText(invite);
    button.classList.add('is-copied');
    communityInviteFeedback(container, GrupizoI18n.t('campaigns.detail.interaction.link_copiado'), 'success');
  } catch {
    communityInviteFeedback(container, GrupizoI18n.t('campaigns.detail.interaction.nao_foi_possivel_copiar'), 'error');
  } finally {
    button.classList.remove('is-loading');
    window.setTimeout(() => button.classList.remove('is-copied'), 2200);
  }
}));

document.querySelectorAll('[data-refresh-community-link]').forEach((button) => button.addEventListener('click', async () => {
  if (!(button instanceof HTMLButtonElement) || button.disabled || button.classList.contains('is-loading')) return;
  const container = button.closest('[data-community-invite]');
  let value = container?.querySelector('[data-community-invite-value]');
  const copyButton = container?.querySelector('[data-copy-community-link]');
  button.classList.add('is-loading');
  button.setAttribute('aria-busy', 'true');
  if (copyButton instanceof HTMLButtonElement) copyButton.disabled = true;
  communityInviteFeedback(container, GrupizoI18n.t('campaigns.detail.interaction.consultando_o_whatsapp'));
  try {
    const payload = await GrupizoFeedback.json(button.dataset.inviteEndpoint || '', { timeout: 30000 });
    const invite = parseCommunityInviteUrl(payload?.inviteUrl);
    if (!invite) throw new Error(GrupizoI18n.t('campaigns.detail.interaction.convite_indisponivel'));
    if (!(value instanceof HTMLAnchorElement)) {
      const anchor = document.createElement('a');
      anchor.dataset.communityInviteValue = '';
      value?.replaceWith(anchor);
      value = anchor;
    }
    value.href = invite;
    value.target = '_blank';
    value.rel = 'noopener noreferrer';
    value.classList.remove('is-empty');
    value.textContent = invite;
    if (copyButton instanceof HTMLButtonElement) {
      copyButton.dataset.communityLink = invite;
      copyButton.disabled = false;
    }
    communityInviteFeedback(container, GrupizoI18n.t('campaigns.detail.interaction.link_atualizado'), 'success');
  } catch (error) {
    communityInviteFeedback(container, campaignInviteErrorMessage(error), 'error');
  } finally {
    button.classList.remove('is-loading');
    button.removeAttribute('aria-busy');
    if (copyButton instanceof HTMLButtonElement && parseCommunityInviteUrl(copyButton.dataset.communityLink || '')) {
      copyButton.disabled = false;
    }
  }
}));

const campaignMemberTotal = document.querySelector('[data-campaign-member-total]');
const campaignEvasionRate = document.querySelector('[data-campaign-evasion-rate]');
const campaignMemberElements = [...document.querySelectorAll('[data-community-members-url]')];
const campaignMemberElementsByInstance = new Map(campaignMemberElements
  .map((element) => [element.closest('[data-community-instance-id]')?.dataset.communityInstanceId || '', element])
  .filter(([instanceId]) => instanceId !== ''));
let campaignMemberCount = 0;
let campaignMemberChecksFinished = campaignMemberElements.length === 0;
let campaignMemberChecksSuccessful = 0;
let campaignMemberExitCount = null;

const uiLocale = () => document.documentElement.lang || 'pt-BR';
const formatEvasionRate = (rate) => `${rate.toLocaleString(uiLocale(), { maximumFractionDigits: 1 })}%`;

const updateCampaignEvasionRate = () => {
  if (!campaignEvasionRate || campaignMemberExitCount === null || !campaignMemberChecksFinished) return;
  if (campaignMemberElements.length > 0 && campaignMemberChecksSuccessful === 0) {
    campaignEvasionRate.textContent = '—';
    return;
  }
  // The current active base plus departures provides a stable first indicator
  // while the detailed historical report is being built from event records.
  const base = campaignMemberCount + campaignMemberExitCount;
  const rate = base > 0 ? (campaignMemberExitCount / base) * 100 : 0;
  campaignEvasionRate.textContent = formatEvasionRate(rate);
};

const campaignEvasionEndpoint = campaignEvasionRate?.dataset.campaignEvasionUrl || '';
const campaignLiveMetricsEndpoint = campaignEvasionRate?.dataset.campaignLiveMetricsUrl || '';
let campaignMemberRefreshInFlight = false;
let campaignMemberLastRefreshAt = Date.now();

const applyLiveCampaignMetrics = (metrics) => {
  if (!metrics || typeof metrics !== 'object' || !metrics.communities || typeof metrics.communities !== 'object') return;

  Object.entries(metrics.communities).forEach(([instanceId, community]) => {
    const element = campaignMemberElementsByInstance.get(String(instanceId));
    const members = Number(community?.members);
    const departures = Number(community?.departures);
    const rate = Number(community?.evasion_rate);
    if (!element || !Number.isInteger(members) || members < 0) return;

    const memberCount = element.querySelector('[data-community-member-count]');
    const evasionRate = element.parentElement?.querySelector('[data-community-evasion-rate]');
    if (memberCount) memberCount.textContent = String(members);
    if (evasionRate && Number.isInteger(departures) && departures >= 0 && Number.isFinite(rate) && rate >= 0) {
      evasionRate.textContent = formatEvasionRate(rate);
    }
  });

  if (Array.isArray(metrics.unchecked) && metrics.unchecked.length > 0) void countUncheckedCommunities(metrics.unchecked);

  const members = Number(metrics.members);
  const departures = Number(metrics.departures);
  if (Number.isInteger(members) && members >= 0) {
    campaignMemberCount = members;
    campaignMemberChecksSuccessful = campaignMemberElements.length;
    campaignMemberChecksFinished = true;
    if (campaignMemberTotal) campaignMemberTotal.textContent = members.toLocaleString(uiLocale());
  }
  if (Number.isInteger(departures) && departures >= 0) {
    campaignMemberExitCount = departures;
    if (campaignEvasionRate && Number.isInteger(members) && members >= 0) {
      const base = members + departures;
      campaignEvasionRate.textContent = formatEvasionRate(base > 0 ? (departures / base) * 100 : 0);
    }
  }
};

const refreshCampaignEvasionRate = async () => {
  if (!campaignEvasionEndpoint) return;
  try {
    const result = await GrupizoFeedback.json(campaignEvasionEndpoint, { cache: 'no-store' });
    const departures = Number(result?.departures);
    if (Number.isInteger(departures) && departures >= 0) {
      campaignMemberExitCount = departures;
      updateCampaignEvasionRate();
    }
  } catch {
    // Keep the indicator unavailable when the report endpoint is unreachable.
  }
};

const fetchCommunityMemberStat = async (element) => {
  const endpoint = element.dataset.communityMembersUrl || '';
  const memberCount = element.querySelector('[data-community-member-count]');
  const evasionRate = element.parentElement?.querySelector('[data-community-evasion-rate]');
  // Enquanto o WhatsApp conta, o número dá lugar a um skeleton do mesmo tamanho.
  if (memberCount) memberCount.replaceChildren(Object.assign(document.createElement('span'), { className: 'gz-skeleton gz-skeleton--inline' }));
  try {
    const result = await GrupizoFeedback.json(endpoint, { cache: 'no-store', timeout: 30000 });
    const members = Number(result?.members);
    if (!Number.isInteger(members) || members < 0) throw new Error('members_unavailable');

    if (memberCount) memberCount.textContent = String(members);
    const departures = Number(result?.departures);
    if (evasionRate && Number.isInteger(departures) && departures >= 0) {
      const base = members + departures;
      const rate = base > 0 ? (departures / base) * 100 : 0;
      evasionRate.textContent = formatEvasionRate(rate);
    }
    return members;
  } catch {
    if (memberCount) memberCount.textContent = '—';
    if (evasionRate) evasionRate.textContent = '—';
    return null;
  }
};

// Communities never counted yet (just created or imported) are read from WhatsApp once,
// sequentially; afterwards the cached count arrives through the live feed.
const requestedUncheckedMembers = new Set();
const countUncheckedCommunities = async (instanceIds) => {
  for (const instanceId of instanceIds) {
    const key = String(instanceId);
    const element = campaignMemberElementsByInstance.get(key);
    if (!element || requestedUncheckedMembers.has(key)) continue;
    requestedUncheckedMembers.add(key);
    await fetchCommunityMemberStat(element);
  }
};

const refreshCommunityMemberStats = async () => {
  if (campaignMemberRefreshInFlight) return;
  campaignMemberRefreshInFlight = true;
  campaignMemberLastRefreshAt = Date.now();
  campaignMemberCount = 0;
  campaignMemberChecksSuccessful = 0;
  campaignMemberChecksFinished = campaignMemberElements.length === 0;

  try {
    // One at a time: a burst of metadata reads is what makes WhatsApp rate-limit the number.
    const results = [];
    for (const element of campaignMemberElements) results.push(await fetchCommunityMemberStat(element));
    const validCounts = results.filter((members) => Number.isInteger(members) && members >= 0);
    campaignMemberChecksSuccessful = validCounts.length;
    campaignMemberCount = validCounts.reduce((total, members) => total + members, 0);
    if (campaignMemberTotal) {
      campaignMemberTotal.textContent = campaignMemberChecksSuccessful > 0
        ? campaignMemberCount.toLocaleString(uiLocale())
        : '—';
    }
  } finally {
    campaignMemberChecksFinished = true;
    campaignMemberRefreshInFlight = false;
    updateCampaignEvasionRate();
  }
};

const refreshCampaignLiveMetrics = async () => {
  await Promise.all([refreshCampaignEvasionRate(), refreshCommunityMemberStats()]);
};

const connectCampaignLiveMetrics = () => {
  if (!campaignLiveMetricsEndpoint || !('EventSource' in window)) return false;
  const stream = new EventSource(campaignLiveMetricsEndpoint);
  let receivedMetrics = false;
  stream.addEventListener('metrics', (event) => {
    try {
      applyLiveCampaignMetrics(JSON.parse(event.data));
      receivedMetrics = true;
    } catch {
      // The browser reconnects automatically; ignore one malformed event.
    }
  });
  stream.addEventListener('error', () => {
    // Only the first failed connection needs the heavier WhatsApp fallback.
    // Successful live events and the reconciliation timer keep data current.
    if (!receivedMetrics) {
      receivedMetrics = true;
      void refreshCampaignLiveMetrics();
    }
  });
  window.addEventListener('beforeunload', () => stream.close(), { once: true });
  return true;
};

// The SSE endpoint returns the locally cached snapshot immediately. Avoiding
// one WhatsApp metadata request per card makes campaigns with many
// Communities open consistently fast while Baileys events keep the cache live.
if (!connectCampaignLiveMetrics()) void refreshCampaignLiveMetrics();
if (campaignMemberElements.length > 0 || campaignEvasionEndpoint || campaignLiveMetricsEndpoint) {
  // A low-frequency WhatsApp read is the recovery path for a connector outage
  // or a missed event. The live feed itself reads only our local metric cache.
  window.setInterval(() => { void refreshCampaignLiveMetrics(); }, 15 * 60_000);
  document.addEventListener('visibilitychange', () => {
    if (!document.hidden && Date.now() - campaignMemberLastRefreshAt >= 5 * 60_000) void refreshCampaignLiveMetrics();
  });
}

const communityGridSearch = document.querySelector('[data-community-grid-search]');
const communityGridEmpty = document.querySelector('[data-community-grid-empty]');
const communityCards = [...document.querySelectorAll('.community-instance-card')];
const communityPagination = document.querySelector('[data-community-pagination]');
const communityPageNumbers = document.querySelector('[data-community-page-numbers]');
const communityPagePrevious = document.querySelector('[data-community-page-previous]');
const communityPageNext = document.querySelector('[data-community-page-next]');
const COMMUNITY_CARDS_PER_PAGE = 12;
let communityCurrentPage = 1;

const normalizeCommunitySearch = (value) => String(value ?? '')
  .normalize('NFD')
  .replace(/[\u0300-\u036f]/g, '')
  .toLocaleLowerCase('pt-BR')
  .trim();

const communitySearchItems = communityCards.map((card, index) => ({
  card,
  index,
  name: normalizeCommunitySearch(card.querySelector('.community-instance-heading h3')?.textContent),
  searchText: normalizeCommunitySearch(card.textContent),
}));

const communityFuzzyScore = (query, text) => {
  if (query === '' || text === '') return query === '' ? 0 : -1;
  if (text === query) return 2_000;
  const directIndex = text.indexOf(query);
  if (directIndex !== -1) return 1_500 - Math.min(directIndex, 400);

  const terms = query.split(/\s+/).filter(Boolean);
  let score = 0;
  for (const term of terms) {
    const termIndex = text.indexOf(term);
    if (termIndex !== -1) {
      score += 500 - Math.min(termIndex, 300);
      continue;
    }
    let cursor = 0;
    let firstMatch = -1;
    for (const character of term) {
      const match = text.indexOf(character, cursor);
      if (match === -1) return -1;
      if (firstMatch === -1) firstMatch = match;
      cursor = match + 1;
    }
    score += 100 - Math.min(firstMatch, 80);
  }
  return score;
};

const communityPageRange = (totalPages, currentPage) => {
  const pages = new Set([1, totalPages, currentPage - 1, currentPage, currentPage + 1]);
  return [...pages]
    .filter((page) => page >= 1 && page <= totalPages)
    .sort((first, second) => first - second);
};

const renderCommunityPagination = (totalMatches, totalPages) => {
  if (!communityPagination || !communityPageNumbers) return;

  const hasMultiplePages = totalMatches > COMMUNITY_CARDS_PER_PAGE;
  communityPagination.hidden = !hasMultiplePages;
  communityPagePrevious?.toggleAttribute('disabled', communityCurrentPage <= 1);
  communityPageNext?.toggleAttribute('disabled', communityCurrentPage >= totalPages);

  communityPageNumbers.replaceChildren();
  if (!hasMultiplePages) return;

  let previousPage = 0;
  communityPageRange(totalPages, communityCurrentPage).forEach((page) => {
    if (previousPage !== 0 && page - previousPage > 1) {
      const ellipsis = document.createElement('span');
      ellipsis.className = 'community-instance-page-ellipsis';
      ellipsis.textContent = '…';
      ellipsis.setAttribute('aria-hidden', 'true');
      communityPageNumbers.append(ellipsis);
    }

    const button = document.createElement('button');
    button.type = 'button';
    button.className = 'community-instance-page-button';
    button.textContent = String(page);
    button.setAttribute('aria-label', GrupizoI18n.t('campaigns.detail.interaction.go_to_page', { page }));
    if (page === communityCurrentPage) {
      button.classList.add('is-current');
      button.setAttribute('aria-current', 'page');
    }
    button.addEventListener('click', () => {
      communityCurrentPage = page;
      filterCommunityGrid();
    });
    communityPageNumbers.append(button);
    previousPage = page;
  });
};

const filterCommunityGrid = (resetPage = false) => {
  const query = normalizeCommunitySearch(communityGridSearch?.value);
  const ranked = communitySearchItems.map((item) => {
    const nameScore = communityFuzzyScore(query, item.name);
    const detailScore = nameScore < 0 ? communityFuzzyScore(query, item.searchText) : nameScore + 700;
    return { ...item, score: Math.max(nameScore, detailScore) };
  });
  const matches = (query === '' ? ranked : ranked.filter((item) => item.score >= 0)).sort((first, second) => {
    if (query === '') return first.index - second.index;
    return second.score - first.score || first.index - second.index;
  });
  const totalPages = Math.max(1, Math.ceil(matches.length / COMMUNITY_CARDS_PER_PAGE));
  if (resetPage) communityCurrentPage = 1;
  communityCurrentPage = Math.min(communityCurrentPage, totalPages);

  const firstCard = (communityCurrentPage - 1) * COMMUNITY_CARDS_PER_PAGE;
  const visibleCards = new Set(matches.slice(firstCard, firstCard + COMMUNITY_CARDS_PER_PAGE).map((item) => item.card));
  const communityGrid = communityCards[0]?.parentElement;

  matches.forEach((item) => communityGrid?.append(item.card));
  communityCards.forEach((card) => {
    card.hidden = !visibleCards.has(card);
  });

  if (communityGridEmpty) {
    communityGridEmpty.hidden = matches.length !== 0;
    communityGridEmpty.textContent = query === ''
      ? GrupizoI18n.t('campaigns.detail.interaction.nenhuma_comunidade_disponivel_nesta_pagina')
      : GrupizoI18n.t('campaigns.detail.interaction.no_community_search', { search: communityGridSearch?.value.trim() || '' });
  }
  renderCommunityPagination(matches.length, totalPages);
};

communityGridSearch?.addEventListener('input', () => filterCommunityGrid(true));
communityGridSearch?.addEventListener('search', () => filterCommunityGrid(true));
communityPagePrevious?.addEventListener('click', () => {
  if (communityCurrentPage <= 1) return;
  communityCurrentPage -= 1;
  filterCommunityGrid();
});
communityPageNext?.addEventListener('click', () => {
  communityCurrentPage += 1;
  filterCommunityGrid();
});
filterCommunityGrid();

const broadcastDialog = document.querySelector('#campaign-broadcast-dialog');
const broadcastForm = document.querySelector('[data-broadcast-form]');

if (broadcastDialog && broadcastForm) {
  const broadcastSteps = [...broadcastForm.querySelectorAll('[data-broadcast-step]')];
  const broadcastProgress = [...broadcastForm.querySelectorAll('[data-broadcast-progress]')];
  const broadcastOptions = [...broadcastForm.querySelectorAll('[data-broadcast-community-option]')];
  const broadcastCheckboxes = [...broadcastForm.querySelectorAll('[data-broadcast-community-checkbox]')];
  const broadcastSearch = broadcastForm.querySelector('[data-broadcast-search]');
  const broadcastFilter = broadcastForm.querySelector('[data-broadcast-filter]');
  const broadcastEmpty = broadcastForm.querySelector('[data-broadcast-empty]');
  const broadcastSelectionCounts = [...broadcastForm.querySelectorAll('[data-broadcast-selection-count]')];
  const broadcastMessage = broadcastForm.querySelector('[data-broadcast-message]');
  const broadcastImageInput = broadcastForm.querySelector('[data-broadcast-image-input]');
  const broadcastImageDropzone = broadcastForm.querySelector('[data-broadcast-image-dropzone]');
  const broadcastImageTitle = broadcastForm.querySelector('[data-broadcast-image-title]');
  const broadcastImageName = broadcastForm.querySelector('[data-broadcast-image-name]');
  const broadcastPreviewImage = broadcastForm.querySelector('[data-broadcast-preview-image]');
  const broadcastAudioInput = broadcastForm.querySelector('[data-broadcast-audio-input]');
  const broadcastAudioDropzone = broadcastForm.querySelector('[data-broadcast-audio-dropzone]');
  const broadcastAudioTitle = broadcastForm.querySelector('[data-broadcast-audio-title]');
  const broadcastAudioName = broadcastForm.querySelector('[data-broadcast-audio-name]');
  const broadcastAudioSelection = broadcastForm.querySelector('[data-broadcast-audio-selection]');
  const broadcastAudioSelectedName = broadcastForm.querySelector('[data-broadcast-audio-selected-name]');
  const broadcastAudioPlayer = broadcastForm.querySelector('[data-broadcast-audio-player]');
  const broadcastAudioRemove = broadcastForm.querySelector('[data-broadcast-audio-remove]');
  const broadcastAudioFeedback = broadcastForm.querySelector('[data-broadcast-audio-feedback]');
  const broadcastRemoveAudio = broadcastForm.querySelector('[data-broadcast-remove-audio]');
  const broadcastPreviewVoice = broadcastForm.querySelector('[data-broadcast-preview-voice]');
  const broadcastToolbarButtons = [...broadcastForm.querySelectorAll('[data-broadcast-format]')];
  const broadcastDraftId = broadcastForm.querySelector('[data-broadcast-draft-id]');
  const broadcastScheduleId = broadcastForm.querySelector('[data-broadcast-schedule-id]');
  const broadcastEditIntent = broadcastForm.querySelector('[data-broadcast-schedule-edit-intent]');
  const broadcastPreview = broadcastForm.querySelector('[data-broadcast-preview-text]');
  const broadcastPreviewChat = broadcastForm.querySelector('.campaign-broadcast-phone-chat');
  const broadcastPreviewTime = broadcastForm.querySelector('[data-broadcast-preview-time]');
  const broadcastCharacterCount = broadcastForm.querySelector('[data-broadcast-character-count]');
  const broadcastSummary = broadcastForm.querySelector('[data-broadcast-selected-summary]');
  const broadcastFinalCount = broadcastForm.querySelector('[data-broadcast-final-count]');
  const broadcastDeliveryInputs = [...broadcastForm.querySelectorAll('[data-broadcast-delivery]')];
  const broadcastSchedulePanel = broadcastForm.querySelector('[data-broadcast-schedule-panel]');
  const broadcastScheduledAt = broadcastForm.querySelector('[data-broadcast-scheduled-at]');
  const broadcastCompliance = broadcastForm.querySelector('[data-broadcast-compliance]');
  const broadcastComplianceInput = broadcastForm.querySelector('[data-broadcast-compliance-input]');
  const broadcastDisableReplies = broadcastForm.querySelector('[data-broadcast-disable-replies]');
  const broadcastSubmit = broadcastForm.querySelector('[data-broadcast-submit]');
  let broadcastStep = 1;
  let broadcastImageUrl = null;
  let broadcastAudioUrl = null;
  let broadcastExistingAudioUrl = '';
  let broadcastDraftHasImage = false;
  let broadcastDraftHasAudio = false;

  const broadcastSelected = () => broadcastCheckboxes.filter((checkbox) => checkbox.checked);
  const broadcastCountCopy = (count) => GrupizoI18n.t(count === 1 ? 'campaigns.detail.interaction.communities_count.one' : 'campaigns.detail.interaction.communities_count.other', { count });

  const updateBroadcastSelection = () => {
    const count = broadcastSelected().length;
    broadcastSelectionCounts.forEach((element) => { element.textContent = GrupizoI18n.t(count === 1 ? 'campaigns.detail.interaction.selected_feminine.one' : 'campaigns.detail.interaction.selected_feminine.other', { count }); });
    if (broadcastSummary) broadcastSummary.textContent = GrupizoI18n.t(count === 1 ? 'campaigns.detail.interaction.broadcast_recipients.one' : 'campaigns.detail.interaction.broadcast_recipients.other', { count });
    if (broadcastFinalCount) broadcastFinalCount.textContent = GrupizoI18n.t(count === 1 ? 'campaigns.detail.interaction.targets.one' : 'campaigns.detail.interaction.targets.other', { count });
  };

  const updateBroadcastFilters = () => {
    const query = (broadcastSearch?.value || '').trim().toLocaleLowerCase();
    const status = broadcastFilter?.value || 'all';
    let visible = 0;
    broadcastOptions.forEach((option) => {
      const matchesQuery = !query || (option.dataset.communitySearch || '').toLocaleLowerCase().includes(query);
      const matchesStatus = status === 'all' || option.dataset.communityStatus === status;
      const show = matchesQuery && matchesStatus;
      option.hidden = !show;
      if (show) visible += 1;
    });
    if (broadcastEmpty) broadcastEmpty.hidden = visible !== 0;
  };

  const appendBroadcastInlineText = (container, line) => {
    const pattern = /(\*[^*\n]+\*|_[^_\n]+_|~[^~\n]+~|```[^`\n]+```)/g;
    let offset = 0;
    let match;
    while ((match = pattern.exec(line)) !== null) {
      if (match.index > offset) container.append(document.createTextNode(line.slice(offset, match.index)));
      const token = match[0];
      const content = token.startsWith('```') ? token.slice(3, -3) : token.slice(1, -1);
      const element = document.createElement(token.startsWith('*') ? 'strong' : token.startsWith('_') ? 'em' : token.startsWith('~') ? 's' : 'code');
      element.textContent = content;
      container.append(element);
      offset = match.index + token.length;
    }
    if (offset < line.length) container.append(document.createTextNode(line.slice(offset)));
  };

  const broadcastHasAudio = () => (broadcastAudioInput instanceof HTMLInputElement && Boolean(broadcastAudioInput.files?.[0]))
    || broadcastDraftHasAudio;

  const broadcastHasContent = () => (broadcastMessage?.value || '').trim() !== ''
    || (broadcastImageInput instanceof HTMLInputElement && Boolean(broadcastImageInput.files?.[0]))
    || broadcastDraftHasImage
    || broadcastHasAudio();

  const showBroadcastAudioFeedback = (message = '') => {
    if (!(broadcastAudioFeedback instanceof HTMLElement)) return;
    broadcastAudioFeedback.textContent = message;
    broadcastAudioFeedback.hidden = message === '';
  };

  const updateBroadcastContentLock = () => {
    const locked = broadcastHasAudio();
    if (broadcastMessage instanceof HTMLTextAreaElement) broadcastMessage.disabled = locked;
    broadcastToolbarButtons.forEach((button) => { button.disabled = locked; });
    if (broadcastImageInput instanceof HTMLInputElement) broadcastImageInput.disabled = locked;
    broadcastImageDropzone?.classList.toggle('is-disabled', locked);
    broadcastImageDropzone?.setAttribute('aria-disabled', locked ? 'true' : 'false');
    broadcastForm.querySelector('.campaign-broadcast-message-field')?.classList.toggle('is-disabled', locked);
    if (locked) {
      if (broadcastAudioFeedback?.dataset.keepError !== 'true') showBroadcastAudioFeedback();
    } else if (broadcastAudioFeedback?.dataset.keepError !== 'true') {
      showBroadcastAudioFeedback();
    }
  };

  const updateBroadcastImage = () => {
    const file = broadcastImageInput instanceof HTMLInputElement ? broadcastImageInput.files?.[0] : null;
    if (broadcastImageUrl) URL.revokeObjectURL(broadcastImageUrl);
    broadcastImageUrl = null;
    if (file && !broadcastHasAudio()) {
      broadcastImageUrl = URL.createObjectURL(file);
      if (broadcastImageTitle) broadcastImageTitle.textContent = GrupizoI18n.t('campaigns.image.selected');
      if (broadcastImageName) broadcastImageName.textContent = GrupizoI18n.t('campaigns.image.file_size', { name: file.name, size: (file.size / 1024 / 1024).toFixed(1) });
      if (broadcastPreviewImage instanceof HTMLImageElement) {
        broadcastPreviewImage.src = broadcastImageUrl;
        broadcastPreviewImage.hidden = false;
      }
    } else {
      if (broadcastImageTitle) broadcastImageTitle.textContent = broadcastDraftHasImage ? GrupizoI18n.t('campaigns.detail.interaction.imagem_ja_salva') : GrupizoI18n.t('campaigns.image.add');
      if (broadcastImageName) broadcastImageName.textContent = broadcastDraftHasImage ? GrupizoI18n.t('campaigns.detail.interaction.a_imagem_original_sera_mantida') : GrupizoI18n.t('campaigns.image.types');
      if (broadcastPreviewImage instanceof HTMLImageElement) {
        broadcastPreviewImage.removeAttribute('src');
        broadcastPreviewImage.hidden = true;
      }
    }
    broadcastImageDropzone?.classList.toggle('is-selected', Boolean(file));
    broadcastDialog.classList.toggle('has-broadcast-image', Boolean(file));
    if (broadcastPreviewChat instanceof HTMLElement) broadcastPreviewChat.scrollTop = broadcastPreviewChat.scrollHeight;
  };

  const updateBroadcastAudio = () => {
    const file = broadcastAudioInput instanceof HTMLInputElement ? broadcastAudioInput.files?.[0] : null;
    if (broadcastAudioUrl) URL.revokeObjectURL(broadcastAudioUrl);
    broadcastAudioUrl = null;
    const source = file ? (broadcastAudioUrl = URL.createObjectURL(file)) : broadcastExistingAudioUrl;
    const selected = Boolean(file) || broadcastDraftHasAudio;

    if (broadcastAudioTitle) broadcastAudioTitle.textContent = selected ? GrupizoI18n.t('campaigns.detail.interaction.substituir_mensagem_de_voz') : GrupizoI18n.t('campaigns.detail.interface.adicionar_mensagem_de_voz');
    if (broadcastAudioName) {
      broadcastAudioName.textContent = file
        ? GrupizoI18n.t('campaigns.image.file_size', { name: file.name, size: (file.size / 1024 / 1024).toFixed(1) })
        : selected ? GrupizoI18n.t('campaigns.detail.interaction.mensagem_de_voz_ja_processada_e_salva') : GrupizoI18n.t('campaigns.detail.interface.mp3_wav_m4a_aac_ou_ogg_ate_16_mb');
    }
    if (broadcastAudioSelectedName) broadcastAudioSelectedName.textContent = file?.name || (selected ? GrupizoI18n.t('campaigns.detail.interaction.mensagem_de_voz_salva') : GrupizoI18n.t('campaigns.detail.feedback.mensagem_de_voz'));
    if (broadcastAudioSelection instanceof HTMLElement) broadcastAudioSelection.hidden = !selected;
    if (broadcastAudioPlayer instanceof HTMLAudioElement) {
      if (source) {
        broadcastAudioPlayer.src = source;
      } else {
        broadcastAudioPlayer.pause();
        broadcastAudioPlayer.removeAttribute('src');
        broadcastAudioPlayer.load();
      }
    }
    if (broadcastPreviewVoice instanceof HTMLElement) broadcastPreviewVoice.hidden = !selected;
    broadcastAudioDropzone?.classList.toggle('is-selected', selected);
    broadcastDialog.classList.toggle('has-broadcast-audio', selected);
    updateBroadcastContentLock();
    updateBroadcastImage();
    updateBroadcastMessage();
  };

  const updateBroadcastMessage = () => {
    const message = broadcastMessage?.value || '';
    if (broadcastCharacterCount) broadcastCharacterCount.textContent = `${message.length} / 4000`;
    if (!broadcastPreview) return;
    broadcastPreview.replaceChildren();
    if (broadcastHasAudio()) {
      broadcastPreview.hidden = true;
      return;
    }
    if (message.trim() === '') {
      const hasSelectedImage = broadcastImageInput instanceof HTMLInputElement && Boolean(broadcastImageInput.files?.[0]);
      broadcastPreview.hidden = hasSelectedImage;
      if (hasSelectedImage) return;
      broadcastPreview.textContent = GrupizoI18n.t('campaigns.detail.interaction.o_texto_da_sua_mensagem_aparecera_aqui');
      return;
    }
    broadcastPreview.hidden = false;
    message.split('\n').forEach((line, index) => {
      if (index > 0) broadcastPreview.append(document.createElement('br'));
      appendBroadcastInlineText(broadcastPreview, line);
    });
    if (broadcastPreviewChat instanceof HTMLElement) broadcastPreviewChat.scrollTop = broadcastPreviewChat.scrollHeight;
  };

  const formatLocalDateTime = (date) => {
    const pad = (value) => String(value).padStart(2, '0');
    return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}T${pad(date.getHours())}:${pad(date.getMinutes())}:${pad(date.getSeconds())}`;
  };

  const updateBroadcastDelivery = () => {
    const mode = broadcastDeliveryInputs.find((input) => input.checked)?.value || 'now';
    broadcastDeliveryInputs.forEach((input) => input.closest('.campaign-broadcast-delivery-option')?.classList.toggle('is-selected', input.checked));
    const scheduled = mode === 'scheduled';
    const draft = mode === 'draft';
    if (broadcastSchedulePanel instanceof HTMLElement) {
      broadcastSchedulePanel.hidden = !scheduled;
      broadcastSchedulePanel.classList.toggle('is-hidden', !scheduled);
      broadcastSchedulePanel.setAttribute('aria-hidden', scheduled ? 'false' : 'true');
    }
    if (broadcastScheduledAt instanceof HTMLInputElement) {
      broadcastScheduledAt.disabled = !scheduled;
      broadcastScheduledAt.required = scheduled;
      broadcastScheduledAt.min = formatLocalDateTime(new Date(Date.now() + 6_000));
    }
    if (broadcastCompliance instanceof HTMLElement) broadcastCompliance.hidden = draft;
    if (broadcastComplianceInput instanceof HTMLInputElement) {
      broadcastComplianceInput.disabled = draft;
      broadcastComplianceInput.required = !draft;
      if (draft) broadcastComplianceInput.checked = false;
    }
    if (broadcastSubmit) broadcastSubmit.textContent = mode === 'scheduled' ? GrupizoI18n.t('campaigns.detail.interface.agendar_disparo') : mode === 'draft' ? GrupizoI18n.t('campaigns.detail.interface.salvar_rascunho') : GrupizoI18n.t('campaigns.detail.interface.enviar_agora');
  };

  const showBroadcastStep = (step) => {
    broadcastStep = step;
    broadcastDialog.classList.toggle('is-composer-step', step === 2);
    broadcastSteps.forEach((section) => { section.hidden = Number(section.dataset.broadcastStep) !== step; });
    broadcastProgress.forEach((item) => {
      const itemStep = Number(item.dataset.broadcastProgress);
      item.classList.toggle('is-active', itemStep === step);
      item.classList.toggle('is-complete', itemStep < step);
    });
    updateBroadcastSelection();
    updateBroadcastMessage();
    updateBroadcastImage();
    updateBroadcastAudio();
    updateBroadcastDelivery();
  };

  const wrapBroadcastSelection = (open, close = open) => {
    if (!(broadcastMessage instanceof HTMLTextAreaElement)) return;
    const start = broadcastMessage.selectionStart;
    const end = broadcastMessage.selectionEnd;
    const selectedText = broadcastMessage.value.slice(start, end);
    broadcastMessage.setRangeText(`${open}${selectedText}${close}`, start, end, 'end');
    const position = start + open.length;
    broadcastMessage.focus();
    broadcastMessage.setSelectionRange(position, position + selectedText.length);
    updateBroadcastMessage();
  };

  broadcastCheckboxes.forEach((checkbox) => checkbox.addEventListener('change', () => {
    checkbox.closest('.campaign-broadcast-community-option')?.classList.toggle('is-selected', checkbox.checked);
    updateBroadcastSelection();
  }));
  broadcastSearch?.addEventListener('input', updateBroadcastFilters);
  broadcastFilter?.addEventListener('change', updateBroadcastFilters);
  broadcastForm.querySelector('[data-broadcast-select-all]')?.addEventListener('click', () => {
    broadcastOptions.filter((option) => !option.hidden).forEach((option) => {
      const checkbox = option.querySelector('[data-broadcast-community-checkbox]');
      if (checkbox instanceof HTMLInputElement) checkbox.checked = true;
      option.classList.add('is-selected');
    });
    updateBroadcastSelection();
  });
  broadcastForm.querySelector('[data-broadcast-clear-all]')?.addEventListener('click', () => {
    broadcastCheckboxes.forEach((checkbox) => { checkbox.checked = false; checkbox.closest('.campaign-broadcast-community-option')?.classList.remove('is-selected'); });
    updateBroadcastSelection();
  });
  document.querySelectorAll('[data-broadcast-load-draft]').forEach((button) => button.addEventListener('click', () => {
    broadcastForm.dataset.scheduleEditId = '';
    if (broadcastEditIntent instanceof HTMLInputElement) broadcastEditIntent.value = '0';
    const instanceIds = new Set((button.dataset.draftTargets || '').split(',').filter((value) => value !== ''));
    broadcastCheckboxes.forEach((checkbox) => {
      checkbox.checked = instanceIds.has(checkbox.value);
      checkbox.closest('.campaign-broadcast-community-option')?.classList.toggle('is-selected', checkbox.checked);
    });
    if (broadcastMessage instanceof HTMLTextAreaElement) broadcastMessage.value = button.dataset.draftMessage || '';
    broadcastDraftHasImage = button.dataset.draftHasImage === 'true';
    broadcastDraftHasAudio = button.dataset.draftHasAudio === 'true';
    broadcastExistingAudioUrl = broadcastDraftHasAudio ? (button.dataset.draftAudioUrl || '') : '';
    if (broadcastRemoveAudio instanceof HTMLInputElement) broadcastRemoveAudio.value = '0';
    if (broadcastDisableReplies instanceof HTMLInputElement) broadcastDisableReplies.checked = button.dataset.draftDisableReplies === 'true';
    if (broadcastDraftId instanceof HTMLInputElement) broadcastDraftId.value = button.dataset.draftId || '';
    if (broadcastScheduleId instanceof HTMLInputElement) broadcastScheduleId.value = '';
    if (broadcastImageInput instanceof HTMLInputElement) broadcastImageInput.value = '';
    if (broadcastAudioInput instanceof HTMLInputElement) broadcastAudioInput.value = '';
    broadcastDeliveryInputs.forEach((input) => { input.checked = input.value === 'draft'; });
    updateBroadcastSelection();
    showBroadcastStep(2);
    if (button.hasAttribute('data-open-from-draft-center')) {
      button.closest('dialog')?.close();
      window.setTimeout(() => broadcastDialog.showModal(), 40);
    }
  }));

  document.querySelectorAll('[data-schedule-edit][data-schedule-type="broadcast"]').forEach((button) => button.addEventListener('click', () => {
    if (!validScheduleId(button.dataset.scheduleId)) { invalidScheduleSelection(); return; }
    broadcastForm.dataset.scheduleEditId = button.dataset.scheduleId;
    if (broadcastEditIntent instanceof HTMLInputElement) broadcastEditIntent.value = '1';
    const instanceIds = new Set((button.dataset.scheduleTargetIds || '').split(',').filter((value) => value !== ''));
    broadcastCheckboxes.forEach((checkbox) => {
      checkbox.checked = instanceIds.has(checkbox.value);
      checkbox.closest('.campaign-broadcast-community-option')?.classList.toggle('is-selected', checkbox.checked);
    });
    if (broadcastMessage instanceof HTMLTextAreaElement) broadcastMessage.value = button.dataset.scheduleMessage || '';
    broadcastDraftHasImage = button.dataset.scheduleHasImage === 'true';
    broadcastDraftHasAudio = button.dataset.scheduleHasAudio === 'true';
    broadcastExistingAudioUrl = broadcastDraftHasAudio ? (button.dataset.scheduleAudioUrl || '') : '';
    if (broadcastRemoveAudio instanceof HTMLInputElement) broadcastRemoveAudio.value = '0';
    if (broadcastDisableReplies instanceof HTMLInputElement) broadcastDisableReplies.checked = button.dataset.scheduleDisableReplies === 'true';
    if (broadcastDraftId instanceof HTMLInputElement) broadcastDraftId.value = '';
    if (broadcastScheduleId instanceof HTMLInputElement) broadcastScheduleId.value = button.dataset.scheduleId || '';
    if (broadcastImageInput instanceof HTMLInputElement) broadcastImageInput.value = '';
    if (broadcastAudioInput instanceof HTMLInputElement) broadcastAudioInput.value = '';
    broadcastDeliveryInputs.forEach((input) => { input.checked = input.value === 'scheduled'; });
    if (broadcastScheduledAt instanceof HTMLInputElement) broadcastScheduledAt.value = button.dataset.scheduleAt || '';
    updateBroadcastSelection();
    showBroadcastStep(2);
    button.closest('dialog')?.close();
    window.setTimeout(() => broadcastDialog.showModal(), 40);
  }));

  document.querySelectorAll('[data-dialog-open="campaign-broadcast-dialog"]').forEach((button) => button.addEventListener('click', () => {
    broadcastForm.reset();
    broadcastForm.dataset.scheduleEditId = '';
    broadcastAudioFeedback?.removeAttribute('data-keep-error');
    showBroadcastAudioFeedback();
    broadcastDraftHasImage = false;
    broadcastDraftHasAudio = false;
    broadcastExistingAudioUrl = '';
    if (broadcastDraftId instanceof HTMLInputElement) broadcastDraftId.value = '';
    if (broadcastScheduleId instanceof HTMLInputElement) broadcastScheduleId.value = '';
    if (broadcastImageInput instanceof HTMLInputElement) broadcastImageInput.value = '';
    if (broadcastAudioInput instanceof HTMLInputElement) broadcastAudioInput.value = '';
    if (broadcastRemoveAudio instanceof HTMLInputElement) broadcastRemoveAudio.value = '0';
    showBroadcastStep(1);
  }));
  broadcastForm.querySelectorAll('[data-broadcast-next]').forEach((button) => button.addEventListener('click', () => {
    const nextStep = Number(button.dataset.broadcastNext);
    if (nextStep === 2 && broadcastSelected().length === 0) {
      broadcastForm.querySelector('[data-broadcast-community-list]')?.classList.add('has-error');
      return;
    }
    if (nextStep === 3 && !broadcastHasContent()) {
      broadcastMessage?.focus();
      return;
    }
    broadcastForm.querySelector('[data-broadcast-community-list]')?.classList.remove('has-error');
    showBroadcastStep(nextStep);
  }));
  broadcastForm.querySelectorAll('[data-broadcast-back]').forEach((button) => button.addEventListener('click', () => showBroadcastStep(Number(button.dataset.broadcastBack))));
  broadcastForm.querySelectorAll('[data-broadcast-format]').forEach((button) => {
    button.addEventListener('mousedown', (event) => event.preventDefault());
    button.addEventListener('click', () => {
      const format = button.dataset.broadcastFormat;
      if (format === 'bold') wrapBroadcastSelection('*');
      if (format === 'italic') wrapBroadcastSelection('_');
      if (format === 'strike') wrapBroadcastSelection('~');
      if (format === 'mono') wrapBroadcastSelection('```');
      if (format === 'bullet' && broadcastMessage instanceof HTMLTextAreaElement) {
        const start = broadcastMessage.selectionStart;
        broadcastMessage.setRangeText('• ', start, start, 'end');
        broadcastMessage.focus();
        updateBroadcastMessage();
      }
    });
  });
  broadcastMessage?.addEventListener('input', updateBroadcastMessage);
  broadcastImageInput?.addEventListener('change', () => {
    updateBroadcastImage();
    updateBroadcastMessage();
  });
  broadcastAudioInput?.addEventListener('change', () => {
    const file = broadcastAudioInput instanceof HTMLInputElement ? broadcastAudioInput.files?.[0] : null;
    const hasText = (broadcastMessage?.value || '').trim() !== '';
    const hasImage = (broadcastImageInput instanceof HTMLInputElement && Boolean(broadcastImageInput.files?.[0])) || broadcastDraftHasImage;
    if (file && (hasText || hasImage)) {
      broadcastAudioInput.value = '';
      broadcastAudioFeedback?.setAttribute('data-keep-error', 'true');
      updateBroadcastAudio();
      showBroadcastAudioFeedback(GrupizoI18n.t('campaigns.detail.interaction.remova_o_texto_e_a_imagem_antes_de_adicionar_uma_mensagem_de'));
      return;
    }
    if (file && file.size > 16 * 1024 * 1024) {
      broadcastAudioInput.value = '';
      broadcastAudioFeedback?.setAttribute('data-keep-error', 'true');
      updateBroadcastAudio();
      showBroadcastAudioFeedback(GrupizoI18n.t('campaigns.detail.interaction.o_audio_deve_ter_no_maximo_16_mb'));
      return;
    }
    broadcastAudioFeedback?.removeAttribute('data-keep-error');
    if (file) {
      broadcastDraftHasAudio = false;
      broadcastExistingAudioUrl = '';
      if (broadcastRemoveAudio instanceof HTMLInputElement) broadcastRemoveAudio.value = '0';
    }
    updateBroadcastAudio();
  });
  broadcastAudioRemove?.addEventListener('click', () => {
    const removedStoredAudio = broadcastDraftHasAudio;
    if (broadcastAudioInput instanceof HTMLInputElement) broadcastAudioInput.value = '';
    broadcastDraftHasAudio = false;
    broadcastExistingAudioUrl = '';
    if (broadcastRemoveAudio instanceof HTMLInputElement) broadcastRemoveAudio.value = removedStoredAudio ? '1' : '0';
    broadcastAudioFeedback?.removeAttribute('data-keep-error');
    updateBroadcastAudio();
  });
  broadcastAudioPlayer?.addEventListener('loadedmetadata', () => {
    const duration = Number.isFinite(broadcastAudioPlayer.duration) ? Math.max(0, Math.round(broadcastAudioPlayer.duration)) : 0;
    const durationLabel = `${Math.floor(duration / 60)}:${String(duration % 60).padStart(2, '0')}`;
    const previewDuration = broadcastPreviewVoice?.querySelector('em');
    if (previewDuration) previewDuration.textContent = durationLabel;
  });
  broadcastDeliveryInputs.forEach((input) => {
    input.addEventListener('change', updateBroadcastDelivery);
    input.addEventListener('input', updateBroadcastDelivery);
  });
  document.querySelectorAll('[data-dialog-open="campaign-broadcast-dialog"]').forEach((button) => button.addEventListener('click', () => {
    showBroadcastStep(1);
    updateBroadcastFilters();
  }));
  broadcastDialog.addEventListener('close', () => {
    if (broadcastSubmit instanceof HTMLButtonElement) broadcastSubmit.disabled = false;
    if (broadcastImageUrl) URL.revokeObjectURL(broadcastImageUrl);
    broadcastImageUrl = null;
    if (broadcastAudioUrl) URL.revokeObjectURL(broadcastAudioUrl);
    broadcastAudioUrl = null;
    broadcastDialog.classList.remove('has-broadcast-image');
  });
  broadcastForm.addEventListener('submit', (event) => {
    if (!scheduleEditReady(broadcastForm, broadcastScheduleId, broadcastEditIntent)) { event.preventDefault(); return; }
    const invalidAudioCombination = broadcastHasAudio() && ((broadcastMessage?.value || '').trim() !== ''
      || (broadcastImageInput instanceof HTMLInputElement && Boolean(broadcastImageInput.files?.[0]))
      || broadcastDraftHasImage);
    if (broadcastStep !== 3 || broadcastSelected().length === 0 || !broadcastHasContent() || invalidAudioCombination) {
      event.preventDefault();
      showBroadcastStep(broadcastSelected().length === 0 ? 1 : 2);
      if (invalidAudioCombination) showBroadcastAudioFeedback(GrupizoI18n.t('campaigns.detail.interaction.a_mensagem_de_voz_deve_ser_enviada_sozinha_sem_texto_ou_imag'));
    }
  });
  if (broadcastPreviewTime) broadcastPreviewTime.textContent = new Intl.DateTimeFormat(uiLocale(), { hour: '2-digit', minute: '2-digit' }).format(new Date());
  showBroadcastStep(1);
  updateBroadcastFilters();
}

const pollsDialog = document.querySelector('#campaign-polls-dialog');
const pollsListView = pollsDialog?.querySelector('[data-polls-list-view]');
const pollDetailView = pollsDialog?.querySelector('[data-poll-detail-view]');
const pollsList = pollsDialog?.querySelector('[data-polls-list]');
const pollsState = pollsDialog?.querySelector('[data-polls-state]');
const pollsSummary = pollsDialog?.querySelector('[data-polls-summary]');
const pollsPagination = pollsDialog?.querySelector('[data-polls-pagination]');
const pollDetailBody = pollsDialog?.querySelector('[data-poll-detail-body]');
const pollDetailState = pollsDialog?.querySelector('[data-poll-detail-state]');
let pollsRequestSequence = 0;

const campaignPollStatus = {
  scheduled: GrupizoI18n.t('campaigns.status.scheduled'),
  retrying: GrupizoI18n.t('campaigns.detail.interaction.tentando_novamente'),
  sending: GrupizoI18n.t('campaigns.detail.interaction.sending'),
  completed: GrupizoI18n.t('campaigns.status.completed'),
  partially_sent: GrupizoI18n.t('campaigns.detail.interaction.envio_parcial'),
  unconfirmed: GrupizoI18n.t('campaigns.detail.interaction.aguardando_confirmacao'),
  failed: GrupizoI18n.t('campaigns.detail.interaction.com_falha'),
};

const campaignPollDate = (value) => {
  if (!value) return GrupizoI18n.t('campaigns.detail.interaction.data_indisponivel');
  const parsed = new Date(value);
  if (Number.isNaN(parsed.getTime())) return GrupizoI18n.t('campaigns.detail.interaction.data_indisponivel');
  return new Intl.DateTimeFormat(uiLocale(), {
    day: '2-digit', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit',
  }).format(parsed).replace('.', '');
};

// Falhas de rede e prazo esgotado ganham a mensagem do feedback global; erros HTTP mantêm o texto da tela.
const campaignLoadErrorMessage = (error, fallbackKey) => (
  error instanceof GrupizoFeedback.RequestError && error.kind !== 'http' ? GrupizoFeedback.messageFor(error) : GrupizoI18n.t(fallbackKey)
);

const campaignPollRequest = (url) => GrupizoFeedback.json(url, { cache: 'no-store' });

// Erro de convite: a mensagem do servidor (payload.error) tem prioridade; rede e prazo usam o texto global.
function campaignInviteErrorMessage(error) {
  if (error instanceof GrupizoFeedback.RequestError) {
    if (error.kind === 'http') return typeof error.payload?.error === 'string' ? error.payload.error : GrupizoI18n.t('campaigns.detail.interaction.convite_indisponivel');
    return GrupizoFeedback.messageFor(error);
  }
  return error instanceof Error ? error.message : GrupizoI18n.t('campaigns.detail.interaction.nao_foi_possivel_atualizar');
}

const campaignPollPaginationTokens = (page, pages) => {
  if (pages <= 7) return Array.from({ length: pages }, (_, index) => index + 1);
  const visible = new Set([1, pages, page - 1, page, page + 1].filter((value) => value >= 1 && value <= pages));
  const ordered = [...visible].sort((left, right) => left - right);
  const tokens = [];
  ordered.forEach((value, index) => {
    if (index > 0 && value - ordered[index - 1] > 1) tokens.push('ellipsis');
    tokens.push(value);
  });
  return tokens;
};

// "⋯" on each poll: results, resend to the failed Communities, delete for everyone (shared with broadcasts).
const closeCampaignPollMenus = () => pollsDialog?.querySelectorAll('.campaign-broadcast-menu').forEach((menu) => {
  menu.hidden = true;
  menu.classList.remove('is-up');
  menu.closest('.campaign-polls-item')?.classList.remove('has-open-menu');
  menu.previousElementSibling?.setAttribute('aria-expanded', 'false');
});
const campaignPollNotice = (message) => {
  if (!pollsState || !message) return;
  pollsState.hidden = false;
  pollsState.textContent = message;
};
const campaignPollMenu = (poll, item) => {
  const actions = window.GrupizoBroadcastActions;
  if (!actions) return [];
  const menuButton = document.createElement('button');
  menuButton.type = 'button';
  menuButton.className = 'campaign-broadcast-menu-button';
  menuButton.textContent = '⋯';
  menuButton.setAttribute('aria-label', actions.text('pollActions'));
  menuButton.setAttribute('aria-haspopup', 'menu');
  menuButton.setAttribute('aria-expanded', 'false');
  const menu = document.createElement('div');
  menu.className = 'campaign-broadcast-menu';
  menu.setAttribute('role', 'menu');
  menu.hidden = true;
  const entry = (label, handler, className = '') => {
    const button = document.createElement('button');
    button.type = 'button';
    button.className = className;
    button.textContent = label;
    button.setAttribute('role', 'menuitem');
    button.addEventListener('click', () => { closeCampaignPollMenus(); handler(); });
    return button;
  };
  menu.append(entry(actions.text('pollViewResults'), () => showCampaignPollDetail(poll.id)));
  if (poll.can_retry) menu.append(entry(actions.text('broadcastRetry'), () => actions.retry(poll.id, (outcome) => campaignPollNotice(outcome.message))));
  const remove = entry(actions.text('broadcastRevoke'), () => actions.revoke(poll.id, async (outcome) => {
    if (outcome.refresh) await loadCampaignPolls(1);
    campaignPollNotice(outcome.message);
  }), 'is-danger');
  remove.disabled = Boolean(poll.revoked);
  menu.append(remove);
  menuButton.addEventListener('click', (event) => {
    event.stopPropagation();
    const willOpen = menu.hidden;
    closeCampaignPollMenus();
    menu.hidden = !willOpen;
    menuButton.setAttribute('aria-expanded', String(willOpen));
    if (!willOpen) return;
    item.classList.add('has-open-menu');
    const shell = pollsDialog.querySelector('.campaign-polls-shell');
    const limit = shell ? shell.getBoundingClientRect().bottom : window.innerHeight;
    if (menu.getBoundingClientRect().bottom > limit - 8) menu.classList.add('is-up');
  });
  return [menuButton, menu];
};

const showCampaignPollList = () => {
  if (pollsListView instanceof HTMLElement) pollsListView.hidden = false;
  if (pollDetailView instanceof HTMLElement) pollDetailView.hidden = true;
};

const renderCampaignPollPagination = (data, loadPage) => {
  if (!pollsPagination) return;
  pollsPagination.replaceChildren();
  pollsPagination.hidden = Number(data.pages || 1) <= 1;
  if (pollsPagination.hidden) return;
  const previous = document.createElement('button');
  previous.type = 'button';
  previous.textContent = GrupizoI18n.t('campaigns.detail.interface.anterior');
  previous.disabled = data.page <= 1;
  previous.addEventListener('click', () => loadPage(data.page - 1));
  pollsPagination.append(previous);
  campaignPollPaginationTokens(Number(data.page), Number(data.pages)).forEach((token) => {
    if (token === 'ellipsis') {
      const ellipsis = document.createElement('span');
      ellipsis.className = 'campaign-polls-page-ellipsis';
      ellipsis.textContent = '…';
      pollsPagination.append(ellipsis);
      return;
    }
    const button = document.createElement('button');
    button.type = 'button';
    button.className = 'campaign-polls-page';
    button.textContent = String(token);
    button.setAttribute('aria-label', GrupizoI18n.t('campaigns.detail.interaction.go_to_page', { page: token }));
    if (token === data.page) {
      button.classList.add('is-current');
      button.setAttribute('aria-current', 'page');
    }
    button.addEventListener('click', () => loadPage(token));
    pollsPagination.append(button);
  });
  const next = document.createElement('button');
  next.type = 'button';
  next.textContent = GrupizoI18n.t('campaigns.detail.interface.proxima');
  next.disabled = data.page >= data.pages;
  next.addEventListener('click', () => loadPage(data.page + 1));
  pollsPagination.append(next);
};

let campaignPollDetailId = null;
const campaignPollDetailNote = (message) => {
  if (!pollDetailBody || !message) return;
  let notice = pollDetailBody.querySelector('.campaign-broadcast-detail-note');
  if (!notice) { notice = document.createElement('p'); notice.className = 'campaign-broadcast-detail-note'; pollDetailBody.prepend(notice); }
  notice.textContent = message;
};
const campaignPollDetailActions = async (pollId) => {
  campaignPollDetailId = pollId;
  const retry = pollsDialog?.querySelector('[data-poll-retry]');
  const revoke = pollsDialog?.querySelector('[data-poll-revoke]');
  if (retry) retry.hidden = true;
  if (revoke) revoke.hidden = true;
  const actions = window.GrupizoBroadcastActions;
  if (!actions) return;
  try {
    const detail = await actions.detail(pollId);
    if (campaignPollDetailId !== pollId) return;
    if (retry) retry.hidden = !detail.can_retry;
    if (revoke) revoke.hidden = !detail.can_revoke;
  } catch (_) { /* actions stay hidden */ }
};

const showCampaignPollDetail = async (pollId) => {
  if (!(pollsDialog instanceof HTMLDialogElement) || !pollsDialog.dataset.pollDetailsUrl) return;
  if (pollsListView instanceof HTMLElement) pollsListView.hidden = true;
  if (pollDetailView instanceof HTMLElement) pollDetailView.hidden = false;
  if (pollDetailBody) pollDetailBody.replaceChildren();
  pollsDialog.querySelectorAll('[data-poll-export]').forEach((link) => {
    link.removeAttribute('href');
    link.setAttribute('aria-disabled', 'true');
  });
  if (pollDetailState) pollDetailState.hidden = true;
  const finishDetailLoading = pollDetailBody ? GrupizoFeedback.skeleton(pollDetailBody, { rows: 3, label: GrupizoI18n.t('campaigns.detail.interface.carregando_resultados') }) : () => {};
  try {
    const separator = pollsDialog.dataset.pollDetailsUrl.includes('?') ? '&' : '?';
    const poll = await campaignPollRequest(`${pollsDialog.dataset.pollDetailsUrl}${separator}poll=${encodeURIComponent(pollId)}`);
    finishDetailLoading();
    const exportBase = pollsDialog.dataset.pollExportUrl || '';
    pollsDialog.querySelectorAll('[data-poll-export]').forEach((link) => {
      const format = link.dataset.pollExport || 'csv';
      link.href = `${exportBase}&poll=${encodeURIComponent(poll.id)}&format=${encodeURIComponent(format)}`;
      link.removeAttribute('aria-disabled');
    });

    const heading = document.createElement('header');
    heading.className = 'campaign-poll-result-heading';
    const headingCopy = document.createElement('div');
    const kicker = document.createElement('span');
    kicker.textContent = campaignPollStatus[poll.status] || GrupizoI18n.t('campaigns.detail.interface.enquete');
    const title = document.createElement('h2');
    title.textContent = poll.message_text || GrupizoI18n.t('campaigns.detail.interaction.enquete_sem_titulo');
    const meta = document.createElement('p');
    const referenceDate = poll.completed_at || poll.scheduled_for || poll.created_at;
    meta.textContent = GrupizoI18n.t(Number(poll.target_count) === 1 ? 'campaigns.detail.interaction.poll_target_meta.one' : 'campaigns.detail.interaction.poll_target_meta.other', { date: campaignPollDate(referenceDate), count: poll.target_count });
    headingCopy.append(kicker, title, meta);
    const total = document.createElement('div');
    total.className = 'campaign-poll-response-total';
    const totalNumber = document.createElement('strong');
    totalNumber.textContent = String(poll.response_count || 0);
    const totalLabel = document.createElement('small');
    totalLabel.textContent = Number(poll.response_count) === 1 ? GrupizoI18n.t('campaigns.detail.interaction.resposta_recebida') : GrupizoI18n.t('campaigns.detail.interaction.respostas_recebidas');
    total.append(totalNumber, totalLabel);
    heading.append(headingCopy, total);

    const results = document.createElement('section');
    results.className = 'campaign-poll-results';
    (poll.options || []).forEach((option, index) => {
      const result = document.createElement('article');
      const resultHeader = document.createElement('header');
      const optionCopy = document.createElement('strong');
      optionCopy.textContent = option.name;
      const optionStats = document.createElement('span');
      optionStats.textContent = GrupizoI18n.t(Number(option.votes) === 1 ? 'campaigns.detail.interaction.poll_option_votes.one' : 'campaigns.detail.interaction.poll_option_votes.other', { percent: String(Number(option.percentage || 0).toFixed(1)).replace('.', ','), count: option.votes });
      resultHeader.append(optionCopy, optionStats);
      const track = document.createElement('div');
      track.className = 'campaign-poll-result-track';
      const bar = document.createElement('i');
      bar.style.setProperty('--poll-result', `${Math.max(0, Math.min(100, Number(option.percentage || 0)))}%`);
      track.append(bar);
      const rank = document.createElement('b');
      rank.textContent = String(index + 1).padStart(2, '0');
      result.append(rank, resultHeader, track);
      results.append(result);
    });
    const note = document.createElement('p');
    note.className = 'campaign-poll-result-note';
    note.textContent = Number(poll.poll_selectable_count) > 1
      ? GrupizoI18n.t('campaigns.detail.interaction.esta_enquete_permite_varias_respostas_por_isso_a_soma_dos_pe')
      : GrupizoI18n.t('campaigns.detail.interaction.os_percentuais_consideram_o_total_de_participantes_que_respo');
    pollDetailBody?.append(heading, results, note);
    campaignPollDetailActions(poll.id);
  } catch (error) {
    finishDetailLoading();
    if (pollDetailState) {
      pollDetailState.hidden = false;
      pollDetailState.textContent = campaignLoadErrorMessage(error, 'campaigns.detail.interaction.nao_foi_possivel_carregar_os_resultados');
    }
  }
};

const loadCampaignPolls = async (page = 1) => {
  if (!(pollsDialog instanceof HTMLDialogElement) || !pollsDialog.dataset.pollsUrl) return;
  const requestSequence = ++pollsRequestSequence;
  showCampaignPollList();
  if (pollsState) pollsState.hidden = true;
  if (pollsPagination) pollsPagination.hidden = true;
  const finishPollsLoading = pollsList ? GrupizoFeedback.skeleton(pollsList, { rows: 4, label: GrupizoI18n.t('campaigns.detail.interface.carregando_enquetes') }) : () => {};
  try {
    const separator = pollsDialog.dataset.pollsUrl.includes('?') ? '&' : '?';
    const data = await campaignPollRequest(`${pollsDialog.dataset.pollsUrl}${separator}page=${encodeURIComponent(page)}`);
    if (requestSequence !== pollsRequestSequence) return;
    finishPollsLoading();
    if (pollsSummary) {
      pollsSummary.textContent = GrupizoI18n.t(Number(data.total) === 1 ? 'campaigns.detail.interaction.polls_summary.one' : 'campaigns.detail.interaction.polls_summary.other', { count: data.total });
    }
    if (!Array.isArray(data.items) || data.items.length === 0) {
      if (pollsState) {
        pollsState.hidden = false;
        pollsState.textContent = GrupizoI18n.t('campaigns.detail.interaction.nenhuma_enquete_foi_criada_nesta_campanha_ainda');
      }
      return;
    }
    if (pollsState) pollsState.hidden = true;
    data.items.forEach((poll) => {
      const item = document.createElement('div');
      item.className = `campaign-polls-item campaign-poll-item-actions${poll.revoked ? ' is-revoked' : ''}`;
      item.tabIndex = 0;
      item.setAttribute('role', 'button');
      item.addEventListener('click', (event) => { if (!event.target.closest('.campaign-broadcast-menu-button, .campaign-broadcast-menu')) showCampaignPollDetail(poll.id); });
      item.addEventListener('keydown', (event) => { if ((event.key === 'Enter' || event.key === ' ') && event.target === item) { event.preventDefault(); showCampaignPollDetail(poll.id); } });
      const status = document.createElement('span');
      status.className = `campaign-polls-status is-${poll.status}`;
      status.textContent = campaignPollStatus[poll.status] || GrupizoI18n.t('campaigns.detail.interaction.em_processamento');
      const copy = document.createElement('span');
      copy.className = 'campaign-polls-item-copy';
      const title = document.createElement('strong');
      title.textContent = poll.message_text || GrupizoI18n.t('campaigns.detail.interaction.enquete_sem_titulo');
      const date = document.createElement('small');
      date.textContent = GrupizoI18n.t(Number(poll.option_count) === 1 ? 'campaigns.detail.interaction.poll_options_meta.one' : 'campaigns.detail.interaction.poll_options_meta.other', { date: campaignPollDate(poll.completed_at || poll.scheduled_for || poll.created_at), count: poll.option_count });
      copy.append(title, date);
      const destinations = document.createElement('span');
      destinations.className = 'campaign-polls-item-metric';
      const destinationsValue = document.createElement('strong');
      destinationsValue.textContent = `${poll.sent_target_count}/${poll.target_count}`;
      const destinationsLabel = document.createElement('small');
      destinationsLabel.textContent = GrupizoI18n.t('campaigns.detail.interaction.envios');
      destinations.append(destinationsValue, destinationsLabel);
      const responses = document.createElement('span');
      responses.className = 'campaign-polls-item-metric is-response';
      const responsesValue = document.createElement('strong');
      responsesValue.textContent = String(poll.response_count || 0);
      const responsesLabel = document.createElement('small');
      responsesLabel.textContent = Number(poll.response_count) === 1 ? GrupizoI18n.t('campaigns.detail.interaction.resposta') : GrupizoI18n.t('campaigns.detail.interaction.respostas');
      responses.append(responsesValue, responsesLabel);
      if (poll.revoked) {
        status.className = 'campaign-polls-status is-revoked';
        status.textContent = window.GrupizoBroadcastActions?.text('broadcastRevoked') || status.textContent;
      }
      item.append(status, copy, destinations, responses, ...campaignPollMenu(poll, item));
      pollsList?.append(item);
    });
    renderCampaignPollPagination(data, loadCampaignPolls);
  } catch (error) {
    if (requestSequence !== pollsRequestSequence) return;
    finishPollsLoading();
    if (pollsState) {
      pollsState.hidden = false;
      pollsState.textContent = campaignLoadErrorMessage(error, 'campaigns.detail.interaction.nao_foi_possivel_carregar_as_enquetes');
    }
  }
};

if (pollsDialog instanceof HTMLDialogElement) {
  document.querySelectorAll('[data-dialog-open="campaign-polls-dialog"]').forEach((button) => button.addEventListener('click', () => loadCampaignPolls(1)));
  pollsDialog.querySelector('[data-poll-detail-back]')?.addEventListener('click', showCampaignPollList);
  pollsDialog.querySelector('[data-poll-retry]')?.addEventListener('click', () => {
    if (campaignPollDetailId) window.GrupizoBroadcastActions?.retry(campaignPollDetailId, (outcome) => campaignPollDetailNote(outcome.message));
  });
  pollsDialog.querySelector('[data-poll-revoke]')?.addEventListener('click', () => {
    const pollId = campaignPollDetailId;
    if (pollId) window.GrupizoBroadcastActions?.revoke(pollId, async (outcome) => {
      if (outcome.refresh) await showCampaignPollDetail(pollId);
      campaignPollDetailNote(outcome.message);
    });
  });
  pollsDialog.addEventListener('click', (event) => { if (!event.target.closest('.campaign-broadcast-menu-button, .campaign-broadcast-menu')) closeCampaignPollMenus(); });
  pollsDialog.querySelector('[data-poll-create]')?.addEventListener('click', () => {
    pollsDialog.close();
    window.setTimeout(() => document.querySelector('#campaign-poll-dialog')?.showModal(), 40);
  });
}

const pollDialog = document.querySelector('#campaign-poll-dialog');
const pollForm = document.querySelector('[data-poll-form]');

if (pollDialog instanceof HTMLDialogElement && pollForm instanceof HTMLFormElement) {
  const pollSteps = [...pollForm.querySelectorAll('[data-poll-step]')];
  const pollProgress = [...pollForm.querySelectorAll('[data-poll-progress]')];
  const pollOptions = [...pollForm.querySelectorAll('[data-poll-community-option]')];
  const pollCheckboxes = [...pollForm.querySelectorAll('[data-poll-community-checkbox]')];
  const pollSearch = pollForm.querySelector('[data-poll-search]');
  const pollFilter = pollForm.querySelector('[data-poll-filter]');
  const pollEmpty = pollForm.querySelector('[data-poll-empty]');
  const pollCommunityList = pollForm.querySelector('[data-poll-community-list]');
  const pollSelectionCounts = [...pollForm.querySelectorAll('[data-poll-selection-count]')];
  const pollQuestion = pollForm.querySelector('[data-poll-question]');
  const pollQuestionCount = pollForm.querySelector('[data-poll-question-count]');
  const pollOptionList = pollForm.querySelector('[data-poll-options]');
  const pollOptionCount = pollForm.querySelector('[data-poll-option-count]');
  const pollAddOption = pollForm.querySelector('[data-poll-add-option]');
  const pollAllowMultiple = pollForm.querySelector('[data-poll-allow-multiple]');
  const pollValidation = pollForm.querySelector('[data-poll-validation]');
  const pollPreview = pollForm.querySelector('[data-poll-preview]');
  const pollPreviewTime = pollForm.querySelector('[data-poll-preview-time]');
  const pollSummary = pollForm.querySelector('[data-poll-selected-summary]');
  const pollFinalCount = pollForm.querySelector('[data-poll-final-count]');
  const pollDeliveryInputs = [...pollForm.querySelectorAll('[data-poll-delivery]')];
  const pollSchedulePanel = pollForm.querySelector('[data-poll-schedule-panel]');
  const pollScheduledAt = pollForm.querySelector('[data-poll-scheduled-at]');
  const pollScheduleId = pollForm.querySelector('[data-poll-schedule-id]');
  const pollEditIntent = pollForm.querySelector('[data-poll-schedule-edit-intent]');
  const pollSubmit = pollForm.querySelector('[data-poll-submit]');
  let pollStep = 1;

  const pollSelected = () => pollCheckboxes.filter((checkbox) => checkbox.checked);
  const pollAnswerInputs = () => [...pollForm.querySelectorAll('[data-poll-option-input]')];
  const pollAnswerValues = () => pollAnswerInputs().map((input) => input.value.trim());
  const formatPollLocalDateTime = (date) => {
    const pad = (value) => String(value).padStart(2, '0');
    return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}T${pad(date.getHours())}:${pad(date.getMinutes())}:${pad(date.getSeconds())}`;
  };

  const updatePollSelection = () => {
    const count = pollSelected().length;
    pollSelectionCounts.forEach((element) => { element.textContent = GrupizoI18n.t(count === 1 ? 'campaigns.detail.interaction.selected_feminine.one' : 'campaigns.detail.interaction.selected_feminine.other', { count }); });
    if (pollSummary) pollSummary.textContent = GrupizoI18n.t(count === 1 ? 'campaigns.detail.interaction.poll_recipients.one' : 'campaigns.detail.interaction.poll_recipients.other', { count });
    if (pollFinalCount) pollFinalCount.textContent = GrupizoI18n.t(count === 1 ? 'campaigns.detail.interaction.targets.one' : 'campaigns.detail.interaction.targets.other', { count });
  };

  const updatePollFilters = () => {
    const query = (pollSearch?.value || '').trim().toLocaleLowerCase();
    const status = pollFilter?.value || 'all';
    let visible = 0;
    pollOptions.forEach((option) => {
      const matchesQuery = !query || (option.dataset.communitySearch || '').toLocaleLowerCase().includes(query);
      const matchesStatus = status === 'all' || option.dataset.communityStatus === status;
      option.hidden = !(matchesQuery && matchesStatus);
      if (!option.hidden) visible += 1;
    });
    if (pollEmpty) pollEmpty.hidden = visible !== 0;
  };

  const pollComposerError = () => {
    const question = pollQuestion instanceof HTMLTextAreaElement ? pollQuestion.value.trim() : '';
    const values = pollAnswerValues();
    const filled = values.filter((value) => value !== '');
    const unique = new Set(filled.map((value) => value.toLocaleLowerCase()));
    if (question === '') return GrupizoI18n.t('campaigns.detail.interaction.escreva_a_pergunta_da_enquete');
    if ([...question].length > 255) return GrupizoI18n.t('campaigns.detail.interaction.a_pergunta_deve_ter_no_maximo_255_caracteres');
    if (values.length < 2 || values.length > 12 || filled.length !== values.length) return GrupizoI18n.t('campaigns.detail.interaction.preencha_de_2_a_12_opcoes_de_resposta');
    if (values.some((value) => [...value].length > 100)) return GrupizoI18n.t('campaigns.detail.interaction.cada_opcao_deve_ter_no_maximo_100_caracteres');
    if (unique.size !== values.length) return GrupizoI18n.t('campaigns.detail.interaction.as_opcoes_da_enquete_precisam_ser_diferentes');
    return '';
  };

  const updatePollPreview = () => {
    const question = pollQuestion instanceof HTMLTextAreaElement ? pollQuestion.value.trim() : '';
    const values = pollAnswerValues().filter((value) => value !== '');
    if (pollQuestionCount) pollQuestionCount.textContent = `${pollQuestion instanceof HTMLTextAreaElement ? pollQuestion.value.length : 0} / 255`;
    if (pollOptionCount) pollOptionCount.textContent = GrupizoI18n.t('campaigns.detail.interaction.poll_option_count', { count: pollAnswerInputs().length });
    if (pollAddOption instanceof HTMLButtonElement) pollAddOption.disabled = pollAnswerInputs().length >= 12;
    if (pollValidation) pollValidation.textContent = '';
    if (!pollPreview) return;
    pollPreview.replaceChildren();
    const title = document.createElement('strong');
    title.className = 'campaign-poll-preview-question';
    title.textContent = question || GrupizoI18n.t('campaigns.detail.interaction.sua_pergunta_aparecera_aqui');
    pollPreview.append(title);
    values.forEach((value) => {
      const option = document.createElement('span');
      option.className = 'campaign-poll-preview-option';
      const marker = document.createElement('i');
      marker.setAttribute('aria-hidden', 'true');
      const copy = document.createElement('b');
      copy.textContent = value;
      option.append(marker, copy);
      pollPreview.append(option);
    });
    const hint = document.createElement('em');
    hint.className = 'campaign-poll-preview-hint';
    hint.textContent = pollAllowMultiple instanceof HTMLInputElement && pollAllowMultiple.checked
      ? GrupizoI18n.t('campaigns.detail.interaction.selecione_uma_ou_mais_opcoes')
      : GrupizoI18n.t('campaigns.detail.interaction.selecione_uma_opcao');
    pollPreview.append(hint);
  };

  const renderPollAnswers = (values = ['', '']) => {
    if (!pollOptionList) return;
    const normalized = values.slice(0, 12);
    while (normalized.length < 2) normalized.push('');
    pollOptionList.replaceChildren();
    normalized.forEach((value, index) => {
      const row = document.createElement('label');
      row.className = 'campaign-poll-option-row';
      const number = document.createElement('span');
      number.textContent = String(index + 1);
      const input = document.createElement('input');
      input.type = 'text';
      input.name = 'poll_options[]';
      input.maxLength = 100;
      input.required = true;
      input.autocomplete = 'off';
      input.placeholder = GrupizoI18n.t('campaigns.detail.interaction.poll_option', { number: index + 1 });
      input.value = value;
      input.dataset.pollOptionInput = '';
      input.addEventListener('input', updatePollPreview);
      const remove = document.createElement('button');
      remove.type = 'button';
      remove.className = 'campaign-poll-remove-option';
      remove.setAttribute('aria-label', GrupizoI18n.t('campaigns.detail.interaction.poll_option_remove', { number: index + 1 }));
      remove.textContent = '×';
      remove.hidden = normalized.length <= 2;
      remove.addEventListener('click', () => {
        const current = pollAnswerValues();
        current.splice(index, 1);
        renderPollAnswers(current);
      });
      row.append(number, input, remove);
      pollOptionList.append(row);
    });
    updatePollPreview();
  };

  const updatePollDelivery = () => {
    const mode = pollDeliveryInputs.find((input) => input.checked)?.value || 'now';
    pollDeliveryInputs.forEach((input) => input.closest('.campaign-broadcast-delivery-option')?.classList.toggle('is-selected', input.checked));
    const scheduled = mode === 'scheduled';
    if (pollSchedulePanel instanceof HTMLElement) {
      pollSchedulePanel.hidden = !scheduled;
      pollSchedulePanel.classList.toggle('is-hidden', !scheduled);
    }
    if (pollScheduledAt instanceof HTMLInputElement) {
      pollScheduledAt.disabled = !scheduled;
      pollScheduledAt.required = scheduled;
      pollScheduledAt.min = formatPollLocalDateTime(new Date(Date.now() + 6_000));
    }
    if (pollSubmit) pollSubmit.textContent = scheduled ? GrupizoI18n.t('campaigns.detail.interface.agendar_enquete') : GrupizoI18n.t('campaigns.detail.interface.enviar_agora');
  };

  const showPollStep = (step) => {
    pollStep = step;
    pollDialog.classList.toggle('is-composer-step', step === 2);
    pollSteps.forEach((section) => { section.hidden = Number(section.dataset.pollStep) !== step; });
    pollProgress.forEach((item) => {
      const itemStep = Number(item.dataset.pollProgress);
      item.classList.toggle('is-active', itemStep === step);
      item.classList.toggle('is-complete', itemStep < step);
    });
    updatePollSelection();
    updatePollPreview();
    updatePollDelivery();
  };

  const resetPollForm = () => {
    pollForm.reset();
    pollForm.dataset.scheduleEditId = '';
    if (pollScheduleId instanceof HTMLInputElement) pollScheduleId.value = '';
    renderPollAnswers(['', '']);
    pollCheckboxes.forEach((checkbox) => checkbox.closest('.campaign-broadcast-community-option')?.classList.remove('is-selected'));
    showPollStep(1);
    updatePollFilters();
  };

  pollCheckboxes.forEach((checkbox) => checkbox.addEventListener('change', () => {
    checkbox.closest('.campaign-broadcast-community-option')?.classList.toggle('is-selected', checkbox.checked);
    updatePollSelection();
  }));
  pollSearch?.addEventListener('input', updatePollFilters);
  pollFilter?.addEventListener('change', updatePollFilters);
  pollForm.querySelector('[data-poll-select-all]')?.addEventListener('click', () => {
    pollOptions.filter((option) => !option.hidden).forEach((option) => {
      const checkbox = option.querySelector('[data-poll-community-checkbox]');
      if (checkbox instanceof HTMLInputElement) checkbox.checked = true;
      option.classList.add('is-selected');
    });
    updatePollSelection();
  });
  pollForm.querySelector('[data-poll-clear-all]')?.addEventListener('click', () => {
    pollCheckboxes.forEach((checkbox) => {
      checkbox.checked = false;
      checkbox.closest('.campaign-broadcast-community-option')?.classList.remove('is-selected');
    });
    updatePollSelection();
  });
  pollAddOption?.addEventListener('click', () => {
    const values = pollAnswerValues();
    if (values.length >= 12) return;
    values.push('');
    renderPollAnswers(values);
    pollAnswerInputs().at(-1)?.focus();
  });
  pollQuestion?.addEventListener('input', updatePollPreview);
  pollAllowMultiple?.addEventListener('change', updatePollPreview);
  pollDeliveryInputs.forEach((input) => input.addEventListener('change', updatePollDelivery));
  pollForm.querySelectorAll('[data-poll-next]').forEach((button) => button.addEventListener('click', () => {
    const nextStep = Number(button.dataset.pollNext);
    if (nextStep === 2 && pollSelected().length === 0) {
      pollCommunityList?.classList.add('has-error');
      return;
    }
    if (nextStep === 3) {
      const error = pollComposerError();
      if (error !== '') {
        if (pollValidation) pollValidation.textContent = error;
        if (pollQuestion instanceof HTMLTextAreaElement && pollQuestion.value.trim() === '') pollQuestion.focus();
        else pollAnswerInputs().find((input) => input.value.trim() === '')?.focus();
        return;
      }
    }
    pollCommunityList?.classList.remove('has-error');
    showPollStep(nextStep);
  }));
  pollForm.querySelectorAll('[data-poll-back]').forEach((button) => button.addEventListener('click', () => showPollStep(Number(button.dataset.pollBack))));
  document.querySelectorAll('[data-dialog-open="campaign-poll-dialog"], [data-poll-create]').forEach((button) => button.addEventListener('click', resetPollForm));

  document.querySelectorAll('[data-poll-schedule-edit]').forEach((button) => button.addEventListener('click', () => {
    if (!validScheduleId(button.dataset.scheduleId)) { invalidScheduleSelection(); return; }
    let savedOptions = [];
    try {
      const decoded = JSON.parse(button.dataset.scheduleOptions || '[]');
      if (Array.isArray(decoded)) savedOptions = decoded.filter((option) => typeof option === 'string');
    } catch {}
    resetPollForm();
    pollForm.dataset.scheduleEditId = button.dataset.scheduleId;
    if (pollEditIntent instanceof HTMLInputElement) pollEditIntent.value = '1';
    const targetIds = new Set((button.dataset.scheduleTargetIds || '').split(',').filter(Boolean));
    pollCheckboxes.forEach((checkbox) => {
      checkbox.checked = targetIds.has(checkbox.value);
      checkbox.closest('.campaign-broadcast-community-option')?.classList.toggle('is-selected', checkbox.checked);
    });
    if (pollQuestion instanceof HTMLTextAreaElement) pollQuestion.value = button.dataset.scheduleQuestion || '';
    renderPollAnswers(savedOptions);
    if (pollAllowMultiple instanceof HTMLInputElement) pollAllowMultiple.checked = Number(button.dataset.scheduleSelectableCount || '1') > 1;
    if (pollScheduleId instanceof HTMLInputElement) pollScheduleId.value = button.dataset.scheduleId || '';
    pollDeliveryInputs.forEach((input) => { input.checked = input.value === 'scheduled'; });
    if (pollScheduledAt instanceof HTMLInputElement) pollScheduledAt.value = button.dataset.scheduleAt || '';
    updatePollSelection();
    updatePollPreview();
    showPollStep(2);
    button.closest('dialog')?.close();
    window.setTimeout(() => pollDialog.showModal(), 40);
  }));

  pollForm.addEventListener('submit', (event) => {
    if (!scheduleEditReady(pollForm, pollScheduleId, pollEditIntent)) { event.preventDefault(); return; }
    const error = pollComposerError();
    if (pollStep !== 3 || pollSelected().length === 0 || error !== '') {
      event.preventDefault();
      if (pollValidation) pollValidation.textContent = error;
      showPollStep(pollSelected().length === 0 ? 1 : 2);
    }
  });
  pollDialog.addEventListener('close', () => {
    pollDialog.classList.remove('is-composer-step');
    if (pollSubmit instanceof HTMLButtonElement) pollSubmit.disabled = false;
  });
  if (pollPreviewTime) pollPreviewTime.textContent = new Intl.DateTimeFormat(uiLocale(), { hour: '2-digit', minute: '2-digit' }).format(new Date());
  renderPollAnswers(['', '']);
  showPollStep(1);
  updatePollFilters();
}

const scheduleDeleteDialog = document.querySelector('#campaign-schedule-delete-dialog');
document.querySelectorAll('[data-schedule-delete]').forEach((button) => button.addEventListener('click', () => {
  if (!(scheduleDeleteDialog instanceof HTMLDialogElement)) return;
  if (!validScheduleId(button.dataset.scheduleId) || !['broadcast', 'poll', 'model_update'].includes(button.dataset.scheduleType)) { invalidScheduleSelection(); return; }
  const id = scheduleDeleteDialog.querySelector('[data-schedule-delete-id]');
  const type = scheduleDeleteDialog.querySelector('[data-schedule-delete-type]');
  const name = scheduleDeleteDialog.querySelector('[data-schedule-delete-name]');
  if (id instanceof HTMLInputElement) id.value = button.dataset.scheduleId || '';
  if (type instanceof HTMLInputElement) type.value = button.dataset.scheduleType || '';
  scheduleDeleteDialog.dataset.scheduleEditId = button.dataset.scheduleId;
  scheduleDeleteDialog.dataset.scheduleType = button.dataset.scheduleType;
  if (name) name.textContent = button.dataset.scheduleTitle || GrupizoI18n.t('campaigns.metrics.schedules.one');
  scheduleDeleteDialog.showModal();
}));
scheduleDeleteDialog?.querySelector('form')?.addEventListener('submit', (event) => {
  const id = scheduleDeleteDialog.querySelector('[data-schedule-delete-id]');
  const type = scheduleDeleteDialog.querySelector('[data-schedule-delete-type]');
  if (validScheduleId(scheduleDeleteDialog.dataset.scheduleEditId) && id?.value === scheduleDeleteDialog.dataset.scheduleEditId && type?.value === scheduleDeleteDialog.dataset.scheduleType) return;
  event.preventDefault();
  invalidScheduleSelection();
});

const existingGroupDialog = document.querySelector('[data-existing-group-dialog]');
const existingGroupConfirmDialog = document.querySelector('[data-existing-group-confirm-dialog]');
const existingGroupList = existingGroupDialog?.querySelector('[data-existing-group-list]');
const existingGroupSearch = existingGroupDialog?.querySelector('[data-existing-group-search]');
const existingGroupFilter = existingGroupDialog?.querySelector('[data-existing-group-filter]');
const existingGroupSelectionCopy = existingGroupDialog?.querySelector('[data-existing-group-selection-copy]');
const existingGroupNext = existingGroupDialog?.querySelector('[data-existing-group-next]');
let availableExistingGroups = [];
let selectedExistingGroupId = '';

const existingGroupMemberCopy = (count) => GrupizoI18n.t(count === 1 ? 'campaigns.detail.interaction.members.one' : 'campaigns.detail.interaction.members.other', { count });

const setExistingGroupSelectionCopy = (copy) => {
  if (existingGroupSelectionCopy) existingGroupSelectionCopy.textContent = copy;
};

const selectedExistingGroup = () => availableExistingGroups.find((group) => group.groupId === selectedExistingGroupId) || null;

const syncExistingGroupSelection = () => {
  const selected = selectedExistingGroup();
  if (existingGroupNext instanceof HTMLButtonElement) existingGroupNext.disabled = selected === null;
  setExistingGroupSelectionCopy(selected
    ? GrupizoI18n.t('campaigns.detail.interaction.group_selected', { name: selected.name, members: existingGroupMemberCopy(selected.memberCount) })
    : availableExistingGroups.length === 0 ? GrupizoI18n.t('campaigns.detail.interaction.nenhum_grupo_disponivel_para_adicionar') : GrupizoI18n.t('campaigns.detail.interaction.selecione_um_grupo_para_continuar'));
};

const existingGroupPassesFilter = (group) => {
  const query = (existingGroupSearch?.value || '').trim().toLocaleLowerCase();
  const filter = existingGroupFilter?.value || 'all';
  const matchesSearch = !query || `${group.name} ${group.groupId}`.toLocaleLowerCase().includes(query);
  const members = Number(group.memberCount) || 0;
  const matchesFilter = filter === 'all'
    || (filter === 'small' && members <= 100)
    || (filter === 'medium' && members >= 101 && members <= 500)
    || (filter === 'large' && members >= 501);
  return matchesSearch && matchesFilter;
};

const renderExistingGroups = () => {
  if (!(existingGroupList instanceof HTMLElement)) return;
  existingGroupList.replaceChildren();
  const filteredGroups = availableExistingGroups.filter(existingGroupPassesFilter);
  if (filteredGroups.length === 0) {
    const empty = document.createElement('p');
    empty.className = 'existing-group-empty';
    empty.textContent = availableExistingGroups.length === 0
      ? GrupizoI18n.t('campaigns.detail.interaction.nenhum_outro_grupo_deste_whatsapp_esta_disponivel')
      : GrupizoI18n.t('campaigns.detail.interaction.nenhum_grupo_corresponde_a_busca_ou_ao_filtro_escolhido');
    existingGroupList.append(empty);
    syncExistingGroupSelection();
    return;
  }

  filteredGroups.forEach((group) => {
    const option = document.createElement('label');
    option.className = 'existing-group-option';
    option.classList.toggle('is-selected', group.groupId === selectedExistingGroupId);
    const input = document.createElement('input');
    input.type = 'radio';
    input.name = 'existing-group-choice';
    input.value = group.groupId;
    input.checked = group.groupId === selectedExistingGroupId;
    input.addEventListener('change', () => {
      selectedExistingGroupId = group.groupId;
      renderExistingGroups();
    });
    const check = document.createElement('span');
    check.className = 'existing-group-check';
    check.textContent = '✓';
    const avatar = document.createElement('span');
    avatar.className = 'existing-group-avatar';
    avatar.textContent = group.name.trim().slice(0, 2).toUpperCase() || 'G';
    const copy = document.createElement('span');
    copy.className = 'existing-group-option-copy';
    const name = document.createElement('strong');
    name.textContent = group.name;
    const identifier = document.createElement('small');
    identifier.textContent = group.groupId.replace('@g.us', '');
    copy.append(name, identifier);
    const members = document.createElement('span');
    members.className = 'existing-group-members';
    members.textContent = existingGroupMemberCopy(group.memberCount);
    option.append(input, check, avatar, copy, members);
    existingGroupList.append(option);
  });
  syncExistingGroupSelection();
};

const loadExistingGroups = async () => {
  if (!(existingGroupDialog instanceof HTMLDialogElement)) return;
  const endpoint = existingGroupDialog.dataset.groupsUrl || '';
  if (!endpoint) return;
  availableExistingGroups = [];
  selectedExistingGroupId = '';
  const finishGroupsLoading = existingGroupList instanceof HTMLElement
    ? GrupizoFeedback.skeleton(existingGroupList, { rows: 4, label: GrupizoI18n.t('campaigns.detail.interaction.consultando_os_grupos_disponiveis_no_whatsapp') })
    : () => {};
  setExistingGroupSelectionCopy(GrupizoI18n.t('campaigns.detail.interface.carregando_os_grupos_do_whatsapp'));
  if (existingGroupNext instanceof HTMLButtonElement) existingGroupNext.disabled = true;
  try {
    const result = await GrupizoFeedback.json(endpoint, { timeout: 30000 });
    if (!Array.isArray(result?.groups)) throw new Error('groups_unavailable');
    finishGroupsLoading();
    availableExistingGroups = result.groups
      .filter((group) => typeof group?.groupId === 'string' && typeof group?.name === 'string')
      .map((group) => ({
        groupId: group.groupId,
        name: group.name,
        memberCount: Number.isInteger(Number(group.memberCount)) && Number(group.memberCount) >= 0 ? Number(group.memberCount) : 0,
      }));
    renderExistingGroups();
  } catch (error) {
    finishGroupsLoading();
    if (existingGroupList instanceof HTMLElement) {
      GrupizoFeedback.state(existingGroupList, {
        type: 'error',
        message: campaignLoadErrorMessage(error, 'campaigns.detail.interaction.nao_foi_possivel_listar_os_grupos_agora_confirme_a_conexao_d'),
        retry: () => loadExistingGroups(),
      });
    }
    setExistingGroupSelectionCopy(GrupizoI18n.t('campaigns.detail.interaction.a_lista_de_grupos_esta_indisponivel_no_momento'));
  }
};

document.querySelectorAll('[data-dialog-open="existing-group-dialog"]').forEach((button) => button.addEventListener('click', () => {
  void loadExistingGroups();
}));
existingGroupSearch?.addEventListener('input', renderExistingGroups);
existingGroupSearch?.addEventListener('search', renderExistingGroups);
existingGroupFilter?.addEventListener('change', renderExistingGroups);
existingGroupNext?.addEventListener('click', () => {
  const selected = selectedExistingGroup();
  if (!selected || !(existingGroupConfirmDialog instanceof HTMLDialogElement)) return;
  const id = existingGroupConfirmDialog.querySelector('[data-existing-group-id]');
  const name = existingGroupConfirmDialog.querySelector('[data-existing-group-confirm-name]');
  const members = existingGroupConfirmDialog.querySelector('[data-existing-group-confirm-members]');
  if (id instanceof HTMLInputElement) id.value = selected.groupId;
  if (name) name.textContent = selected.name;
  if (members) members.textContent = existingGroupMemberCopy(selected.memberCount);
  existingGroupDialog?.close();
  existingGroupConfirmDialog.showModal();
});
document.querySelector('[data-existing-group-confirm-back]')?.addEventListener('click', () => {
  existingGroupConfirmDialog?.close();
  if (existingGroupDialog?.showModal) existingGroupDialog.showModal();
});

const existingCommunityDialog = document.querySelector('[data-existing-community-dialog]');
const existingCommunityConfirmDialog = document.querySelector('[data-existing-community-confirm-dialog]');
const existingCommunityList = existingCommunityDialog?.querySelector('[data-existing-community-list]');
const existingCommunitySearch = existingCommunityDialog?.querySelector('[data-existing-community-search]');
const existingCommunityFilter = existingCommunityDialog?.querySelector('[data-existing-community-filter]');
const existingCommunitySelectionCopy = existingCommunityDialog?.querySelector('[data-existing-community-selection-copy]');
const existingCommunityNext = existingCommunityDialog?.querySelector('[data-existing-community-next]');
const existingCommunitySelectAll = existingCommunityDialog?.querySelector('[data-existing-community-select-all]');
const existingCommunityClearAll = existingCommunityDialog?.querySelector('[data-existing-community-clear-all]');
let availableExistingCommunities = [];
let selectedExistingCommunityIds = new Set();

const existingCommunityMemberCopy = (count) => GrupizoI18n.t(count === 1 ? 'campaigns.detail.interaction.members.one' : 'campaigns.detail.interaction.members.other', { count });

const setExistingCommunitySelectionCopy = (copy) => {
  if (existingCommunitySelectionCopy) existingCommunitySelectionCopy.textContent = copy;
};

const selectedExistingCommunities = () => availableExistingCommunities
  .filter((community) => selectedExistingCommunityIds.has(community.communityId));

const syncExistingCommunitySelection = () => {
  const selected = selectedExistingCommunities();
  const selectedMemberCount = selected.reduce((total, community) => total + community.memberCount, 0);
  if (existingCommunityNext instanceof HTMLButtonElement) existingCommunityNext.disabled = selected.length === 0;
  if (existingCommunityClearAll instanceof HTMLButtonElement) existingCommunityClearAll.disabled = selected.length === 0;
  if (existingCommunitySelectAll instanceof HTMLButtonElement) {
    existingCommunitySelectAll.disabled = availableExistingCommunities.length === 0
      || availableExistingCommunities.every((community) => selectedExistingCommunityIds.has(community.communityId));
  }
  setExistingCommunitySelectionCopy(selected.length > 0
    ? GrupizoI18n.t(selected.length === 1 ? 'campaigns.detail.interaction.communities_selected_with_members.one' : 'campaigns.detail.interaction.communities_selected_with_members.other', { count: selected.length, members: existingCommunityMemberCopy(selectedMemberCount) })
    : availableExistingCommunities.length === 0
      ? GrupizoI18n.t('campaigns.detail.interaction.nenhuma_outra_comunidade_disponivel_para_adicionar')
      : GrupizoI18n.t('campaigns.detail.interaction.selecione_uma_ou_mais_comunidades_para_continuar'));
};

const existingCommunityPassesFilter = (community) => {
  const query = (existingCommunitySearch?.value || '').trim().toLocaleLowerCase();
  const filter = existingCommunityFilter?.value || 'all';
  const matchesSearch = !query || `${community.name} ${community.communityId}`.toLocaleLowerCase().includes(query);
  const members = Number(community.memberCount) || 0;
  const matchesFilter = filter === 'all'
    || (filter === 'small' && members <= 100)
    || (filter === 'medium' && members >= 101 && members <= 500)
    || (filter === 'large' && members >= 501);
  return matchesSearch && matchesFilter;
};

const renderExistingCommunities = () => {
  if (!(existingCommunityList instanceof HTMLElement)) return;
  existingCommunityList.replaceChildren();
  const filteredCommunities = availableExistingCommunities.filter(existingCommunityPassesFilter);
  if (filteredCommunities.length === 0) {
    const empty = document.createElement('p');
    empty.className = 'existing-group-empty';
    empty.textContent = availableExistingCommunities.length === 0
      ? GrupizoI18n.t('campaigns.detail.interaction.nenhuma_outra_comunidade_deste_whatsapp_esta_disponivel')
      : GrupizoI18n.t('campaigns.detail.interaction.nenhuma_comunidade_corresponde_a_busca_ou_ao_filtro_escolhid');
    existingCommunityList.append(empty);
    syncExistingCommunitySelection();
    return;
  }

  filteredCommunities.forEach((community) => {
    const option = document.createElement('label');
    option.className = 'existing-group-option is-multiple';
    option.classList.toggle('is-selected', selectedExistingCommunityIds.has(community.communityId));
    const input = document.createElement('input');
    input.type = 'checkbox';
    input.name = 'existing-community-choice';
    input.value = community.communityId;
    input.checked = selectedExistingCommunityIds.has(community.communityId);
    input.addEventListener('change', () => {
      if (input.checked) selectedExistingCommunityIds.add(community.communityId);
      else selectedExistingCommunityIds.delete(community.communityId);
      renderExistingCommunities();
    });
    const check = document.createElement('span');
    check.className = 'existing-group-check';
    check.textContent = '✓';
    const avatar = document.createElement('span');
    avatar.className = 'existing-group-avatar';
    avatar.textContent = community.name.trim().slice(0, 2).toUpperCase() || 'C';
    const copy = document.createElement('span');
    copy.className = 'existing-group-option-copy';
    const name = document.createElement('strong');
    name.textContent = community.name;
    const identifier = document.createElement('small');
    identifier.textContent = community.communityId.replace('@g.us', '');
    copy.append(name, identifier);
    const members = document.createElement('span');
    members.className = 'existing-group-members';
    members.textContent = existingCommunityMemberCopy(community.memberCount);
    option.append(input, check, avatar, copy, members);
    existingCommunityList.append(option);
  });
  syncExistingCommunitySelection();
};

const loadExistingCommunities = async () => {
  if (!(existingCommunityDialog instanceof HTMLDialogElement)) return;
  const endpoint = existingCommunityDialog.dataset.communitiesUrl || '';
  if (!endpoint) return;
  availableExistingCommunities = [];
  selectedExistingCommunityIds = new Set();
  const finishCommunitiesLoading = existingCommunityList instanceof HTMLElement
    ? GrupizoFeedback.skeleton(existingCommunityList, { rows: 4, label: GrupizoI18n.t('campaigns.detail.interaction.consultando_as_comunidades_disponiveis_no_whatsapp') })
    : () => {};
  setExistingCommunitySelectionCopy(GrupizoI18n.t('campaigns.detail.interface.carregando_as_comunidades_do_whatsapp'));
  if (existingCommunityNext instanceof HTMLButtonElement) existingCommunityNext.disabled = true;
  if (existingCommunitySelectAll instanceof HTMLButtonElement) existingCommunitySelectAll.disabled = true;
  if (existingCommunityClearAll instanceof HTMLButtonElement) existingCommunityClearAll.disabled = true;
  try {
    const result = await GrupizoFeedback.json(endpoint, { timeout: 30000 });
    if (!Array.isArray(result?.communities)) throw new Error('communities_unavailable');
    finishCommunitiesLoading();
    availableExistingCommunities = result.communities
      .filter((community) => typeof community?.communityId === 'string' && typeof community?.name === 'string')
      .map((community) => ({
        communityId: community.communityId,
        name: community.name,
        memberCount: Number.isInteger(Number(community.memberCount)) && Number(community.memberCount) >= 0
          ? Number(community.memberCount)
          : 0,
      }));
    renderExistingCommunities();
  } catch (error) {
    finishCommunitiesLoading();
    if (existingCommunityList instanceof HTMLElement) {
      GrupizoFeedback.state(existingCommunityList, {
        type: 'error',
        message: campaignLoadErrorMessage(error, 'campaigns.detail.interaction.nao_foi_possivel_listar_as_comunidades_agora_confirme_a_cone'),
        retry: () => loadExistingCommunities(),
      });
    }
    setExistingCommunitySelectionCopy(GrupizoI18n.t('campaigns.detail.interaction.a_lista_de_comunidades_esta_indisponivel_no_momento'));
    if (existingCommunitySelectAll instanceof HTMLButtonElement) existingCommunitySelectAll.disabled = true;
    if (existingCommunityClearAll instanceof HTMLButtonElement) existingCommunityClearAll.disabled = true;
  }
};

document.querySelectorAll('[data-dialog-open="existing-community-dialog"]').forEach((button) => button.addEventListener('click', () => {
  void loadExistingCommunities();
}));
existingCommunitySearch?.addEventListener('input', renderExistingCommunities);
existingCommunitySearch?.addEventListener('search', renderExistingCommunities);
existingCommunityFilter?.addEventListener('change', renderExistingCommunities);
existingCommunitySelectAll?.addEventListener('click', () => {
  availableExistingCommunities
    .forEach((community) => selectedExistingCommunityIds.add(community.communityId));
  renderExistingCommunities();
});
existingCommunityClearAll?.addEventListener('click', () => {
  selectedExistingCommunityIds.clear();
  renderExistingCommunities();
});
existingCommunityNext?.addEventListener('click', () => {
  const selected = selectedExistingCommunities();
  if (selected.length === 0 || !(existingCommunityConfirmDialog instanceof HTMLDialogElement)) return;
  const title = existingCommunityConfirmDialog.querySelector('[data-existing-community-confirm-title]');
  const count = existingCommunityConfirmDialog.querySelector('[data-existing-community-confirm-count]');
  const range = existingCommunityConfirmDialog.querySelector('[data-existing-community-confirm-range]');
  const members = existingCommunityConfirmDialog.querySelector('[data-existing-community-confirm-members]');
  const list = existingCommunityConfirmDialog.querySelector('[data-existing-community-confirm-list]');
  const inputs = existingCommunityConfirmDialog.querySelector('[data-existing-community-inputs]');
  const firstSequence = Number(existingCommunityDialog?.dataset.nextSequence) || 1;
  const lastSequence = firstSequence + selected.length - 1;
  const templateName = (existingCommunityDialog?.dataset.communityTemplateName || GrupizoI18n.t('campaigns.metrics.communities.one')).trim();
  const selectedMemberCount = selected.reduce((total, community) => total + community.memberCount, 0);

  if (title) title.textContent = selected.length === 1
    ? GrupizoI18n.t('campaigns.detail.interaction.aplicar_o_modelo_nesta_comunidade')
    : GrupizoI18n.t(selected.length === 1 ? 'campaigns.detail.interaction.apply_model_to.one' : 'campaigns.detail.interaction.apply_model_to.other', { count: selected.length });
  if (count) count.textContent = GrupizoI18n.t(selected.length === 1 ? 'campaigns.detail.interaction.communities_count.one' : 'campaigns.detail.interaction.communities_count.other', { count: selected.length });
  if (range) range.textContent = firstSequence === lastSequence ? `#${firstSequence}` : GrupizoI18n.t('campaigns.detail.interaction.sequence_range', { from: firstSequence, to: lastSequence });
  if (members) members.textContent = existingCommunityMemberCopy(selectedMemberCount);
  if (list instanceof HTMLOListElement) {
    list.replaceChildren(...selected.map((community, index) => {
      const sequence = firstSequence + index;
      const item = document.createElement('li');
      const number = document.createElement('span');
      number.textContent = `#${sequence}`;
      const copy = document.createElement('p');
      const name = document.createElement('strong');
      const target = document.createElement('small');
      name.textContent = community.name;
      target.textContent = GrupizoI18n.t('campaigns.detail.interaction.community_will_update', { name: templateName, sequence });
      copy.append(name, target);
      item.append(number, copy);
      return item;
    }));
  }
  if (inputs instanceof HTMLElement) {
    inputs.replaceChildren(...selected.map((community) => {
      const input = document.createElement('input');
      input.type = 'hidden';
      input.name = 'existing_community_ids[]';
      input.value = community.communityId;
      return input;
    }));
  }
  existingCommunityDialog?.close();
  existingCommunityConfirmDialog.showModal();
});
document.querySelector('[data-existing-community-confirm-back]')?.addEventListener('click', () => {
  existingCommunityConfirmDialog?.close();
  if (existingCommunityDialog?.showModal) existingCommunityDialog.showModal();
});

const campaignWhatsappAccountsDialog = document.querySelector('#campaign-whatsapp-accounts-dialog');
const getCampaignWhatsappWeightsForm = () => {
  const form = campaignWhatsappAccountsDialog?.querySelector('[data-campaign-whatsapp-weights]');
  return form instanceof HTMLFormElement ? form : null;
};
const getCampaignWhatsappDistributionMode = (form) => {
  if (!(form instanceof HTMLFormElement)) return 'custom';
  const checked = form.querySelector('input[type="radio"][data-campaign-whatsapp-distribution-mode]:checked');
  if (checked instanceof HTMLInputElement) return checked.value === 'equal' ? 'equal' : 'custom';
  const select = form.querySelector('select[data-campaign-whatsapp-distribution-mode]');
  if (select instanceof HTMLSelectElement) return select.value === 'equal' ? 'equal' : 'custom';
  return 'custom';
};
const setCampaignWhatsappDistributionMode = (form, mode) => {
  if (!(form instanceof HTMLFormElement)) return;
  const normalized = mode === 'equal' ? 'equal' : 'custom';
  const radios = [...form.querySelectorAll('input[type="radio"][data-campaign-whatsapp-distribution-mode]')];
  if (radios.length > 0) {
    radios.forEach((radio) => {
      if (radio instanceof HTMLInputElement) radio.checked = radio.value === normalized;
    });
    return;
  }
  const select = form.querySelector('select[data-campaign-whatsapp-distribution-mode]');
  if (select instanceof HTMLSelectElement) select.value = normalized;
};
const parseCampaignWhatsappPercent = (input) => {
  if (!(input instanceof HTMLInputElement)) return null;
  if (input.validity.badInput) return null;
  const raw = input.value.trim();
  if (!/^\d+$/.test(raw)) return null;
  const value = Number(raw);
  if (!Number.isInteger(value) || value < 0 || value > 100) return null;
  return value;
};
const customCampaignWhatsappWeights = new Map();
const defaultCustomWeightForIndex = (count, index) => String(Math.floor(100 / count) + (index < 100 % count ? 1 : 0));

const refreshCampaignWhatsappWeightTotal = () => {
  const form = getCampaignWhatsappWeightsForm();
  if (!form) return { valid: false, firstInvalidInput: null };
  form.noValidate = true;
  const inputs = [...form.querySelectorAll('[data-campaign-whatsapp-weight]')].filter((el) => el instanceof HTMLInputElement);
  const count = inputs.length;
  const equal = getCampaignWhatsappDistributionMode(form) === 'equal';
  form.querySelectorAll('input[type="radio"][data-campaign-whatsapp-distribution-mode]').forEach((radio) => {
    if (radio instanceof HTMLInputElement) {
      radio.closest('.campaign-whatsapp-mode-option')?.classList.toggle('is-selected', radio.checked);
    }
  });
  const exact = count > 0 && 100 % count === 0;
  const rounded = count > 0 ? Math.round(100 / count) : 0;
  const equalShareText = exact ? `${rounded}%` : `≈ ${rounded}%`;
  const list = form.querySelector('.campaign-whatsapp-account-list');
  if (list instanceof HTMLElement) list.dataset.mode = equal ? 'equal' : 'custom';

  inputs.forEach((input, index) => {
    const row = input.closest('.campaign-whatsapp-account-row');
    const field = row?.querySelector('[data-campaign-whatsapp-weight-field]');
    const sharePill = row?.querySelector('[data-campaign-whatsapp-equal-share]');
    if (equal) {
      if (!input.readOnly) {
        input.dataset.customWeight = input.value;
        customCampaignWhatsappWeights.set(input.name, input.value);
      } else if (input.dataset.customWeight !== undefined && !customCampaignWhatsappWeights.has(input.name)) {
        customCampaignWhatsappWeights.set(input.name, input.dataset.customWeight);
      }
      input.value = '1';
      input.readOnly = true;
      input.tabIndex = -1;
      input.removeAttribute('aria-invalid');
      field?.classList.remove('is-invalid');
      if (field instanceof HTMLElement) field.hidden = true;
      if (sharePill instanceof HTMLElement) {
        sharePill.textContent = equalShareText;
        sharePill.hidden = false;
      }
    } else {
      if (input.readOnly) {
        const restored = customCampaignWhatsappWeights.has(input.name)
          ? customCampaignWhatsappWeights.get(input.name)
          : (input.dataset.customWeight ?? defaultCustomWeightForIndex(count, index));
        input.value = String(restored ?? '0');
        input.readOnly = false;
        input.tabIndex = 0;
      }
      input.dataset.customWeight = input.value;
      customCampaignWhatsappWeights.set(input.name, input.value);
      if (field instanceof HTMLElement) field.hidden = false;
      if (sharePill instanceof HTMLElement) sharePill.hidden = true;
    }
  });

  let valid = false;
  let statusState = 'is-invalid';
  let statusText = '';
  let showTotal = false;
  let totalText = '';
  let firstInvalidInput = null;

  if (equal) {
    valid = count >= 2;
    statusState = 'is-valid';
    statusText = exact
      ? GrupizoI18n.t('campaigns.number_distribution.status_equal_exact', { percent: rounded })
      : GrupizoI18n.t('campaigns.number_distribution.status_equal_approx', { percent: rounded });
  } else {
    let total = 0;
    let allValidValues = count > 0;
    inputs.forEach((input) => {
      const parsed = parseCampaignWhatsappPercent(input);
      const field = input.closest('[data-campaign-whatsapp-weight-field]');
      if (parsed === null) {
        allValidValues = false;
        if (!firstInvalidInput) firstInvalidInput = input;
        input.setAttribute('aria-invalid', 'true');
        field?.classList.add('is-invalid');
      } else {
        total += parsed;
        input.removeAttribute('aria-invalid');
        field?.classList.remove('is-invalid');
      }
    });
    if (!allValidValues) {
      valid = false;
      statusState = 'is-invalid';
      statusText = GrupizoI18n.t('campaigns.number_distribution.status_invalid');
      showTotal = false;
    } else if (total === 100) {
      valid = true;
      statusState = 'is-valid';
      statusText = GrupizoI18n.t('campaigns.number_distribution.status_complete');
      showTotal = true;
      totalText = '100%';
    } else if (total < 100) {
      valid = false;
      statusState = 'is-warning';
      statusText = GrupizoI18n.t('campaigns.number_distribution.status_remaining', { percent: 100 - total });
      showTotal = true;
      totalText = `${total}%`;
    } else {
      valid = false;
      statusState = 'is-invalid';
      statusText = GrupizoI18n.t('campaigns.number_distribution.status_exceeded', { percent: total - 100 });
      showTotal = true;
      totalText = `${total}%`;
    }
  }

  const statusBar = form.querySelector('[data-campaign-whatsapp-weight-status]');
  const statusMessage = form.querySelector('[data-campaign-whatsapp-status-message]');
  const totalLabel = form.querySelector('[data-campaign-whatsapp-weight-total]');
  const submit = form.querySelector('[data-campaign-whatsapp-weight-submit]')
    || campaignWhatsappAccountsDialog?.querySelector('[data-campaign-whatsapp-weight-submit]');

  if (statusBar instanceof HTMLElement) {
    statusBar.classList.toggle('is-valid', statusState === 'is-valid');
    statusBar.classList.toggle('is-warning', statusState === 'is-warning');
    statusBar.classList.toggle('is-invalid', statusState === 'is-invalid');
  }
  if (statusMessage instanceof HTMLElement) statusMessage.textContent = statusText;
  if (totalLabel instanceof HTMLElement) {
    totalLabel.hidden = !showTotal;
    if (showTotal) totalLabel.textContent = totalText;
  }
  if (submit instanceof HTMLButtonElement) submit.disabled = !valid || form.dataset.submitting === 'true';
  return { valid, firstInvalidInput };
};

campaignWhatsappAccountsDialog?.addEventListener('change', (event) => {
  if (event.target instanceof Element && event.target.matches('[data-campaign-whatsapp-distribution-mode]')) {
    refreshCampaignWhatsappWeightTotal();
  }
});
campaignWhatsappAccountsDialog?.addEventListener('input', (event) => {
  if (event.target instanceof Element && event.target.matches('[data-campaign-whatsapp-weight]')) {
    refreshCampaignWhatsappWeightTotal();
  }
});
campaignWhatsappAccountsDialog?.addEventListener('submit', (event) => {
  const form = event.target;
  if (!(form instanceof HTMLFormElement)) return;
  if (form.matches('[data-campaign-whatsapp-weights]')) {
    const { valid, firstInvalidInput } = refreshCampaignWhatsappWeightTotal();
    if (!valid) {
      event.preventDefault();
      const target = firstInvalidInput || form.querySelector('[data-campaign-whatsapp-weight]');
      if (target instanceof HTMLElement) target.focus();
      return;
    }
    if (getCampaignWhatsappDistributionMode(form) === 'custom') {
      form.querySelectorAll('[data-campaign-whatsapp-weight]').forEach((input) => {
        if (input instanceof HTMLInputElement) {
          const parsed = parseCampaignWhatsappPercent(input);
          if (parsed !== null) input.value = String(parsed);
        }
      });
    }
    return;
  }
  if (form.matches('[data-campaign-whatsapp-provisioning-form]')) {
    if (event.defaultPrevented || form.dataset.submitting === 'true') return;
    form.classList.add('is-submitting');
    const progress = form.querySelector('[data-campaign-whatsapp-provision-progress]');
    if (progress instanceof HTMLElement) progress.hidden = false;
  }
});
campaignWhatsappAccountsDialog?.addEventListener('error', (event) => {
  const image = event.target;
  if (!(image instanceof HTMLImageElement) || !image.matches('[data-campaign-whatsapp-account-avatar]')) return;
  const fallbackUrl = image.dataset.defaultAvatarUrl || '/assets/images/whatsapp-default-avatar.png';
  if (image.getAttribute('src') !== fallbackUrl) image.src = fallbackUrl;
}, true);

refreshCampaignWhatsappWeightTotal();
window.addEventListener('pageshow', () => {
  refreshCampaignWhatsappWeightTotal();
});

const campaignWhatsappRemoveDialog = document.querySelector('[data-campaign-whatsapp-remove-dialog]');
const closeCampaignWhatsappRemoveDialog = () => {
  campaignWhatsappRemoveDialog?.close();
  if (campaignWhatsappAccountsDialog?.showModal) campaignWhatsappAccountsDialog.showModal();
};
campaignWhatsappAccountsDialog?.addEventListener('click', (event) => {
    const button = event.target.closest('[data-campaign-whatsapp-remove-open]');
    if (!(button instanceof HTMLButtonElement) || button.disabled) return;
    const accountIdInput = campaignWhatsappRemoveDialog?.querySelector('[data-campaign-whatsapp-remove-id]');
    const accountName = campaignWhatsappRemoveDialog?.querySelector('[data-campaign-whatsapp-remove-name]');
    if (accountIdInput instanceof HTMLInputElement) accountIdInput.value = button.dataset.accountId || '';
    if (accountName) accountName.textContent = button.dataset.accountName || GrupizoI18n.t('campaigns.detail.interaction.este_numero');
    campaignWhatsappAccountsDialog?.close();
    campaignWhatsappRemoveDialog?.showModal();
});
document.querySelector('[data-campaign-whatsapp-remove-cancel]')?.addEventListener('click', closeCampaignWhatsappRemoveDialog);

const campaignWhatsappAddDialog = document.querySelector('#campaign-whatsapp-add-dialog');
const campaignWhatsappAddForm = campaignWhatsappAddDialog?.querySelector('[data-whatsapp-add-form]');
const whatsappDistributionDraft = () => {
  const form = getCampaignWhatsappWeightsForm();
  if (!form) return {};
  const mode = getCampaignWhatsappDistributionMode(form);
  const draft = { distribution_mode: mode };
  form.querySelectorAll('[data-campaign-whatsapp-weight]').forEach((input) => {
    if (!(input instanceof HTMLInputElement) || !/^execution_weights\[\d+\]$/.test(input.name)) return;
    draft[input.name] = mode === 'custom'
      ? input.value
      : String(customCampaignWhatsappWeights.get(input.name) ?? input.dataset.customWeight ?? input.value);
  });
  return draft;
};
const applyWhatsappDistributionDraft = (draft) => {
  const form = getCampaignWhatsappWeightsForm();
  if (!form || !draft || typeof draft !== 'object') return;
  const targetMode = draft.distribution_mode === 'equal' ? 'equal' : 'custom';
  setCampaignWhatsappDistributionMode(form, targetMode);
  form.querySelectorAll('[data-campaign-whatsapp-weight]').forEach((input) => {
    if (!(input instanceof HTMLInputElement) || !/^execution_weights\[\d+\]$/.test(input.name)) return;
    if (Object.prototype.hasOwnProperty.call(draft, input.name)) {
      const value = String(draft[input.name] ?? '');
      customCampaignWhatsappWeights.set(input.name, value);
      input.dataset.customWeight = value;
      if (targetMode === 'custom') {
        input.value = value;
        input.readOnly = false;
        input.tabIndex = 0;
      }
    } else if (targetMode === 'custom') {
      customCampaignWhatsappWeights.set(input.name, '0');
      input.dataset.customWeight = '0';
      input.value = '0';
      input.readOnly = false;
      input.tabIndex = 0;
    }
  });
  refreshCampaignWhatsappWeightTotal();
};
let whatsappDistributionInitial = JSON.stringify(whatsappDistributionDraft());
let numberDistributionRefresh = 0;
const refreshNumberDistribution = async () => {
  if (!campaignWhatsappAccountsDialog) return;
  const currentForm = getCampaignWhatsappWeightsForm();
  if (currentForm?.dataset.submitting === 'true') return;
  const request = ++numberDistributionRefresh;
  const feedback = campaignWhatsappAccountsDialog.querySelector('[data-number-distribution-refresh]');
  if (feedback instanceof HTMLElement) {
    feedback.hidden = false;
    feedback.textContent = GrupizoI18n.t('campaigns.number_distribution.refreshing');
  }
  try {
    const url = new URL(location.href);
    url.searchParams.delete('number_operation');
    url.searchParams.set('number_distribution_fragment', '1');
    const response = await GrupizoFeedback.request(url.toString(), { headers: { Accept: 'text/html' } });
    const fresh = new DOMParser().parseFromString(await response.text(), 'text/html');
    const freshDialog = fresh.querySelector('#campaign-whatsapp-accounts-dialog');
    const freshBody = freshDialog?.querySelector('.campaign-whatsapp-accounts-body');
    const freshFooter = freshDialog?.querySelector('.campaign-whatsapp-accounts-footer');
    const freshChoices = fresh.querySelector('.campaign-whatsapp-choices');
    if (!(freshBody instanceof HTMLElement) || !(freshFooter instanceof HTMLElement) || !(freshChoices instanceof HTMLElement)) {
      throw Error('fragment');
    }
    if (request !== numberDistributionRefresh || getCampaignWhatsappWeightsForm()?.dataset.submitting === 'true') return;
    const draft = whatsappDistributionDraft();
    const hadForm = getCampaignWhatsappWeightsForm() !== null;
    const dirty = hadForm && JSON.stringify(draft) !== whatsappDistributionInitial;
    const currentBody = campaignWhatsappAccountsDialog.querySelector('.campaign-whatsapp-accounts-body');
    const currentFooter = campaignWhatsappAccountsDialog.querySelector('.campaign-whatsapp-accounts-footer');
    if (currentBody instanceof HTMLElement) currentBody.replaceChildren(...freshBody.childNodes);
    if (currentFooter instanceof HTMLElement) currentFooter.replaceChildren(...freshFooter.childNodes);
    customCampaignWhatsappWeights.clear();
    refreshCampaignWhatsappWeightTotal();
    whatsappDistributionInitial = JSON.stringify(whatsappDistributionDraft());
    if (dirty && getCampaignWhatsappWeightsForm() !== null) {
      applyWhatsappDistributionDraft(draft);
    }
    if (campaignWhatsappAddForm && campaignWhatsappAddForm.dataset.submitting !== 'true') {
      campaignWhatsappAddForm.querySelector('.campaign-whatsapp-choices')?.replaceWith(freshChoices);
      refreshWhatsappAddSelection();
    }
    const updatedFeedback = campaignWhatsappAccountsDialog.querySelector('[data-number-distribution-refresh]');
    if (updatedFeedback instanceof HTMLElement) updatedFeedback.hidden = true;
  } catch {
    if (request === numberDistributionRefresh) {
      const currentFeedback = campaignWhatsappAccountsDialog.querySelector('[data-number-distribution-refresh]');
      if (currentFeedback instanceof HTMLElement) {
        currentFeedback.hidden = false;
        currentFeedback.textContent = GrupizoI18n.t('campaigns.number_distribution.refresh_error');
      }
    }
  }
};
document.querySelectorAll('[data-dialog-open="campaign-whatsapp-accounts-dialog"]').forEach(button=>button.addEventListener('click',refreshNumberDistribution));
const whatsappDraftKey = `campaign-number-add:${location.pathname}:${new URLSearchParams(location.search).get('campaign') || ''}`;
let whatsappAddReturnFocus;
const refreshWhatsappAddSelection = () => {
  const button = campaignWhatsappAddForm?.querySelector('[data-campaign-whatsapp-provisioning-submit]');
  if (button) button.disabled = campaignWhatsappAddForm.dataset.submitting === 'true' || !campaignWhatsappAddForm.querySelector('input[type="radio"]:checked');
};
campaignWhatsappAccountsDialog?.addEventListener('click', event => {
  const button = event.target.closest('[data-whatsapp-add-open]');
  if (!button) return;
  whatsappAddReturnFocus = button;
  campaignWhatsappAddDialog?.showModal();
});
campaignWhatsappAddDialog?.addEventListener('close', () => {
  const focusTarget = whatsappAddReturnFocus?.isConnected
    ? whatsappAddReturnFocus
    : campaignWhatsappAccountsDialog?.querySelector('[data-whatsapp-add-open]');
  if (focusTarget instanceof HTMLElement) focusTarget.focus();
});
campaignWhatsappAccountsDialog?.addEventListener('cancel', event => {
  if (campaignWhatsappAddDialog?.open) event.preventDefault();
});
campaignWhatsappAddForm?.addEventListener('change', refreshWhatsappAddSelection);
campaignWhatsappAddForm?.addEventListener('submit', async event => {
  event.preventDefault();
  if (campaignWhatsappAddForm.dataset.submitting === 'true') return;
  campaignWhatsappAddForm.dataset.submitting = 'true';
  campaignWhatsappAddForm.setAttribute('aria-busy','true');
  refreshWhatsappAddSelection();
  const error = campaignWhatsappAddForm.querySelector('[data-whatsapp-add-error]');
  error.hidden = true;
  const payload = new FormData(campaignWhatsappAddForm);
  payload.set('response_format','json');
  try {
    // fetch direto, sem o prazo de GrupizoFeedback.request: abortar este POST deixaria um pedido talvez já gravado
    // no servidor marcado como falha. A espera aparece pelo aria-busy do formulário e pelo diálogo de progresso.
    const response = await fetch(location.href,{method:'POST',body:payload,headers:{Accept:'application/json'}});
    const result = await response.json();
    if (!response.ok || !/^[a-f0-9]{48}$/.test(result.operation?.approval_id || '')) throw Error(GrupizoI18n.t('campaigns.number_distribution.add_error'));
    document.querySelectorAll('input[name="csrf_token"]').forEach(input=>{
      if (input.value===payload.get('csrf_token')) input.value=result.csrf_token;
    });
    // Keep the native dialog and backdrop mounted; only swap its content.
    const shell = numberProgressDialog.querySelector('.campaign-number-progress-shell');
    campaignWhatsappAddForm.hidden = true;
    campaignWhatsappAddDialog.append(shell);
    const idleProgressDialog = numberProgressDialog;
    const id = 'campaign-number-progress-dialog';
    numberProgressDialog.removeAttribute('id');
    campaignWhatsappAddDialog.id = id;
    numberProgressDialog = campaignWhatsappAddDialog;
    numberProgressDialog.setAttribute('aria-labelledby','number-progress-title');
    numberProgressDialog.removeAttribute('aria-describedby');
    const restoreSelection = () => {
      if (numberProgressNotice?.dataset.completed !== 'true') return;
      campaignWhatsappAddDialog.removeEventListener('close',restoreSelection);
      idleProgressDialog.append(shell);
      campaignWhatsappAddDialog.id='campaign-whatsapp-add-dialog';
      idleProgressDialog.id=id;
      numberProgressDialog=idleProgressDialog;
      campaignWhatsappAddDialog.setAttribute('aria-labelledby','campaign-whatsapp-add-title');
      campaignWhatsappAddDialog.setAttribute('aria-describedby','campaign-whatsapp-add-description');
      campaignWhatsappAddForm.hidden=false;
      delete campaignWhatsappAddForm.dataset.submitting;
      campaignWhatsappAddForm.reset();
      refreshWhatsappAddSelection();
      void refreshNumberDistribution();
    };
    campaignWhatsappAddDialog.addEventListener('close',restoreSelection);
    if (!window.matchMedia('(prefers-reduced-motion: reduce)').matches) shell.animate([{opacity:0},{opacity:1}],{duration:180,easing:'ease-out'});
    shell.querySelector('[data-dialog-close]').focus({preventScroll:true});
    if (!numberProgressNotice) {
      numberProgressNotice=document.createElement('aside');
      numberProgressNotice.className='campaign-number-progress-notice';
      const summary=document.createElement('span');summary.dataset.numberProgressSummary='';
      const button=document.createElement('button');button.type='button';button.className='campaign-whatsapp-add-trigger';button.dataset.numberProgressOpen='';button.textContent=GrupizoI18n.t('campaigns.number_distribution.view_progress');
      numberProgressNotice.append(summary,button);document.querySelector('main').prepend(numberProgressNotice);
      button.addEventListener('click',()=>{if(numberProgressNotice.dataset.completed==='true')numberProgressNotice.hidden=true;else numberProgressDialog.showModal();});
    }
    numberProgressNotice.hidden=false;
    startNumberProgress(result.operation.approval_id);
  } catch (failure) {
    error.textContent=GrupizoI18n.t('campaigns.number_distribution.add_error');error.hidden=false;
    // No automatic POST retry: a lost response may already have persisted the intent.
  } finally {
    campaignWhatsappAddForm.removeAttribute('aria-busy');
    if (!campaignWhatsappAddForm.hidden) {delete campaignWhatsappAddForm.dataset.submitting;refreshWhatsappAddSelection();}
  }
});
// Only UI drafts cross the existing POST/redirect. Never replay the inclusion request.
let whatsappOpenProgressOnce = false;
try {
  const saved = JSON.parse(sessionStorage.getItem(whatsappDraftKey) || 'null');
  sessionStorage.removeItem(whatsappDraftKey);
  if (saved && Date.now()-saved.at < 600000) {
    whatsappOpenProgressOnce = saved.openProgress === true && performance.getEntriesByType('navigation')[0]?.type !== 'reload';
    if (saved.dirty && getCampaignWhatsappWeightsForm()) {
      applyWhatsappDistributionDraft(saved.draft);
    }
    if (!new URLSearchParams(location.search).has('number_operation')) campaignWhatsappAccountsDialog?.showModal();
    if (campaignWhatsappAddDialog?.dataset.addFailed === 'true') {
      campaignWhatsappAddDialog.querySelector('[data-whatsapp-add-error]').hidden = false;
      whatsappAddReturnFocus = campaignWhatsappAccountsDialog?.querySelector('[data-whatsapp-add-open]') || undefined;
      campaignWhatsappAddDialog.showModal();
    }
  }
} catch { /* Restricted storage must not break the modal controls. */ }
refreshWhatsappAddSelection();
let numberProgressNotice = document.querySelector('[data-number-progress-notice]');
const numberOperation = numberProgressNotice?.dataset.operationId;
let numberProgressDialog = document.querySelector('#campaign-number-progress-dialog');
document.querySelector('[data-number-progress-open]')?.addEventListener('click', () => {
  if (numberProgressNotice.dataset.completed === 'true') { numberProgressNotice.hidden=true; return; }
  numberProgressDialog?.showModal();
});
const startNumberProgress = (numberOperation) => {
  if (!numberOperation || !/^[a-f0-9]{48}$/.test(numberOperation) || !numberProgressDialog) return;
  delete numberProgressNotice.dataset.completed;
  numberProgressNotice.querySelector('[data-number-progress-open]').textContent=GrupizoI18n.t('campaigns.number_distribution.view_progress');
  const backgroundButton=numberProgressDialog.querySelector('footer button');
  backgroundButton.textContent=GrupizoI18n.t('campaigns.number_distribution.background');
  backgroundButton.className='confirm-cancel';
  numberProgressDialog.querySelector('progress').value=0;
  numberProgressDialog.querySelector('[data-number-progress-count]').textContent='0 / —';
  numberProgressDialog.querySelectorAll('[data-number-step]').forEach(step=>delete step.dataset.complete);
  // Consume the launch marker once. Refresh and status polling never open a dialog.
  if (whatsappOpenProgressOnce) numberProgressDialog.showModal();
  const cleanUrl = new URL(location.href);
  cleanUrl.searchParams.delete('number_operation');
  history.replaceState(history.state,'',cleanUrl);
  let stopped = false;
  const poll = async () => {
    if (stopped) return;
    try {
      const url = new URL(cleanUrl);
      url.searchParams.set('number_operation_status',numberOperation);
      const result = await GrupizoFeedback.json(url.toString(), { timeout: 15000 });
      const total = Number(result.target_count), confirmed = Number(result.confirmed_count);
      if (!Number.isInteger(total) || !Number.isInteger(confirmed) || confirmed < 0 || confirmed > total) throw Error('progress');
      const complete = result.status === 'completed';
      const label = `${confirmed} / ${total} · ${GrupizoI18n.t('campaigns.number_distribution.provision_progress')}`;
      numberProgressDialog.querySelector('[data-number-progress-count]').textContent = label;
      numberProgressNotice.querySelector('[data-number-progress-summary]').textContent = complete ? GrupizoI18n.t('campaigns.number_distribution.progress_complete') : label;
      numberProgressDialog.querySelector('progress').value = complete ? 100 : (total ? Math.min(99,100*confirmed/total) : 0);
      numberProgressDialog.querySelector('[data-number-step="intent"]').dataset.complete = 'true';
      numberProgressDialog.querySelector('[data-number-step="destinations"]').dataset.complete = String(confirmed===total);
      numberProgressDialog.querySelector('[data-number-step="final"]').dataset.complete = String(complete);
      const message = numberProgressDialog.querySelector('[data-number-progress-message]');
      message.textContent = GrupizoI18n.t(complete ? 'campaigns.number_distribution.progress_complete' : result.status==='uncertain' ? 'campaigns.number_distribution.provision_uncertain' : 'campaigns.number_distribution.progress_wait');
      if (complete || result.status==='rejected') {
        stopped = true;
        numberProgressDialog.querySelector('[data-number-progress-done]').hidden = false;
        if (!complete) message.textContent = GrupizoI18n.t('campaigns.number_distribution.add_error');
        if (complete) {
          const action = numberProgressNotice.querySelector('[data-number-progress-open]');
          action.textContent = GrupizoI18n.t('common.close');
          numberProgressNotice.dataset.completed = 'true';
          const closeButton = numberProgressDialog.querySelector('footer button');
          closeButton.textContent = GrupizoI18n.t('common.close');
          closeButton.className = 'client-add-button';
          numberProgressDialog.querySelector('[data-number-progress-done]').hidden = true;
          await refreshNumberDistribution();
        }
        return;
      }
      setTimeout(poll,5000);
    } catch {
      numberProgressDialog.querySelector('[data-number-progress-message]').textContent = GrupizoI18n.t('campaigns.number_distribution.provision_observation_error');
      setTimeout(poll,15000);
    }
  };
  window.addEventListener('pagehide',()=>{stopped=true;});
  poll();
};
if (numberOperation) startNumberProgress(numberOperation);
const resetCampaignWhatsappProvisioningForm = (form) => {
  if (!(form instanceof HTMLFormElement)) return;
  form.classList.remove('is-submitting');
  const progress = form.querySelector('[data-campaign-whatsapp-provision-progress]');
  if (progress instanceof HTMLElement) progress.hidden = true;
};

window.addEventListener('pageshow', () => {
  document.querySelectorAll('[data-campaign-whatsapp-provisioning-form]').forEach(resetCampaignWhatsappProvisioningForm);
  refreshWhatsappAddSelection();
});

const engagementDialog = document.querySelector('#campaign-engagement-dialog');
if (engagementDialog instanceof HTMLDialogElement) {
  const rows = engagementDialog.querySelector('[data-engagement-rows]');
  const state = engagementDialog.querySelector('[data-engagement-state]');
  const summary = engagementDialog.querySelector('[data-engagement-summary]');
  const pagination = engagementDialog.querySelector('[data-engagement-pagination]');
  const communityFilter = engagementDialog.querySelector('[data-engagement-community]');
  const classificationFilter = engagementDialog.querySelector('[data-engagement-classification]');
  const selectAll = engagementDialog.querySelector('[data-engagement-select-all]');
  const selectionCount = engagementDialog.querySelector('[data-engagement-selection-count]');
  const tagSelect = engagementDialog.querySelector('[data-engagement-tag]');
  const tagButton = engagementDialog.querySelector('[data-engagement-apply-tag]');
  const selected = new Set();
  let requestSequence = 0;
  let communitiesLoaded = false;

  const element = (tag, className, text) => {
    const node = document.createElement(tag);
    if (className) node.className = className;
    if (text !== undefined) node.textContent = text;
    return node;
  };
  const number = (value, decimals = 0) => Number(value || 0).toLocaleString(uiLocale(), { minimumFractionDigits: decimals, maximumFractionDigits: decimals });
  const classificationLabels = { high: GrupizoI18n.t('campaigns.detail.interaction.high'), medium: GrupizoI18n.t('campaigns.detail.interaction.medio'), low: GrupizoI18n.t('campaigns.detail.interaction.low') };

  const updateSelection = () => {
    if (selectionCount) selectionCount.textContent = GrupizoI18n.t(selected.size === 1 ? 'campaigns.detail.interaction.selected_masculine.one' : 'campaigns.detail.interaction.selected_masculine.other', { count: selected.size });
    if (tagButton instanceof HTMLButtonElement) tagButton.disabled = selected.size === 0 || !(tagSelect instanceof HTMLSelectElement) || tagSelect.value === '';
    const enabled = [...engagementDialog.querySelectorAll('[data-engagement-member]:not(:disabled)')];
    if (selectAll instanceof HTMLInputElement) {
      selectAll.checked = enabled.length > 0 && enabled.every((input) => selected.has(Number(input.value)));
      selectAll.indeterminate = enabled.some((input) => selected.has(Number(input.value))) && !selectAll.checked;
    }
  };

  const filters = () => ({
    community: communityFilter instanceof HTMLSelectElement ? communityFilter.value : '',
    classification: classificationFilter instanceof HTMLSelectElement ? classificationFilter.value : '',
  });

  const updateExports = () => {
    const current = filters();
    engagementDialog.querySelectorAll('[data-engagement-export]').forEach((link) => {
      if (!(link instanceof HTMLAnchorElement)) return;
      const params = new URLSearchParams({ format: link.dataset.engagementExport || 'csv' });
      if (current.community) params.set('community', current.community);
      if (current.classification) params.set('classification', current.classification);
      link.href = `${engagementDialog.dataset.engagementExportUrl}&${params}`;
    });
  };

  const renderSummary = (data) => {
    if (!summary) return;
    summary.replaceChildren();
    const entries = [
      [GrupizoI18n.t('campaigns.detail.interaction.participantes_analisados'), number(data.participant_count)], [GrupizoI18n.t('campaigns.detail.interaction.engajamento_medio'), `${number(data.average_score, 1)}%`],
      [GrupizoI18n.t('campaigns.detail.interface.alto_engajamento'), number(data.high_count)], [GrupizoI18n.t('campaigns.detail.interface.medio_engajamento'), number(data.medium_count)],
      [GrupizoI18n.t('campaigns.detail.interface.baixo_engajamento'), number(data.low_count)], [GrupizoI18n.t('campaigns.detail.interaction.taxa_media_de_leitura'), `${number(data.average_read_rate, 1)}%`],
      [GrupizoI18n.t('campaigns.detail.interaction.total_de_reacoes'), number(data.reaction_count)], [GrupizoI18n.t('campaigns.detail.interaction.respostas_em_enquetes'), number(data.poll_response_count)],
    ];
    entries.forEach(([label, value], index) => {
      const card = element('article', index === 1 ? 'is-primary' : '');
      card.append(element('strong', '', value), element('small', '', label));
      summary.append(card);
    });
  };

  const renderRows = (items) => {
    if (!rows) return;
    rows.replaceChildren();
    items.forEach((item) => {
      const row = document.createElement('tr');
      const selectionCell = document.createElement('td');
      const checkbox = document.createElement('input');
      checkbox.type = 'checkbox'; checkbox.value = String(item.id); checkbox.dataset.engagementMember = '';
      checkbox.disabled = !item.participant_phone; checkbox.checked = selected.has(Number(item.id));
      checkbox.setAttribute('aria-label', GrupizoI18n.t('campaigns.detail.interaction.select_participant', { name: item.contact_name || item.participant_name || GrupizoI18n.t('campaigns.detail.interaction.participant_lower') }));
      checkbox.addEventListener('change', () => { checkbox.checked ? selected.add(Number(item.id)) : selected.delete(Number(item.id)); updateSelection(); });
      selectionCell.append(checkbox);
      const participant = document.createElement('td');
      const participantCopy = element('span', 'campaign-engagement-participant');
      participantCopy.append(element('strong', '', item.contact_name || item.participant_name || GrupizoI18n.t('campaigns.detail.interaction.participant')), element('small', '', item.participant_phone || GrupizoI18n.t('campaigns.detail.interaction.telefone_nao_identificado')));
      participant.append(participantCopy);
      const community = document.createElement('td');
      community.append(element('strong', '', item.community_name || GrupizoI18n.t('campaigns.metrics.communities.one')));
      if (item.subgroup_name) community.append(element('small', '', item.subgroup_name));
      const read = document.createElement('td');
      const rate = Number(item.read_opportunities) > 0 ? 100 * Number(item.read_count) / Number(item.read_opportunities) : 0;
      read.textContent = `${number(rate, 1)}%`;
      const reactions = document.createElement('td'); reactions.textContent = `${number(item.reaction_count)} / ${number(item.reaction_opportunities)}`;
      const polls = document.createElement('td'); polls.textContent = `${number(item.poll_response_count)} / ${number(item.poll_opportunities)}`;
      const score = document.createElement('td'); score.append(element('strong', 'campaign-engagement-score', `${number(item.engagement_score, 1)}%`));
      const level = document.createElement('td'); level.append(element('span', `campaign-engagement-level is-${item.engagement_classification}`, classificationLabels[item.engagement_classification] || GrupizoI18n.t('campaigns.detail.interaction.low')));
      row.append(selectionCell, participant, community, read, reactions, polls, score, level);
      rows.append(row);
    });
  };

  const renderPagination = (data) => {
    if (!pagination) return;
    pagination.replaceChildren();
    pagination.hidden = Number(data.pages) <= 1;
    if (pagination.hidden) return;
    const addButton = (label, page, disabled = false, current = false) => {
      const button = element('button', current ? 'is-current' : '', label);
      button.type = 'button'; button.disabled = disabled;
      if (current) button.setAttribute('aria-current', 'page');
      button.addEventListener('click', () => load(page));
      pagination.append(button);
    };
    addButton(GrupizoI18n.t('campaigns.detail.interface.anterior'), Number(data.page) - 1, Number(data.page) <= 1);
    for (let page = 1; page <= Number(data.pages); page += 1) {
      if (page === 1 || page === Number(data.pages) || Math.abs(page - Number(data.page)) <= 1) addButton(String(page), page, false, page === Number(data.page));
      else if (page === 2 || page === Number(data.pages) - 1) pagination.append(element('span', '', '…'));
    }
    addButton(GrupizoI18n.t('campaigns.detail.interface.proxima'), Number(data.page) + 1, Number(data.page) >= Number(data.pages));
  };

  const load = async (page = 1) => {
    const sequence = ++requestSequence;
    selected.clear(); updateSelection(); updateExports();
    if (state) state.hidden = true;
    const finishLoading = rows ? GrupizoFeedback.skeleton(rows, { rows: 5 }) : () => {};
    const current = filters();
    const params = new URLSearchParams({ page: String(page) });
    if (current.community) params.set('community', current.community);
    if (current.classification) params.set('classification', current.classification);
    try {
      const data = await GrupizoFeedback.json(`${engagementDialog.dataset.engagementUrl}&${params}`);
      if (sequence !== requestSequence) return;
      finishLoading();
      if (!communitiesLoaded && communityFilter instanceof HTMLSelectElement) {
        data.communities.forEach((community) => communityFilter.add(new Option(community.community_name, String(community.id))));
        communitiesLoaded = true;
      }
      renderSummary(data.summary); renderRows(data.items); renderPagination(data); updateSelection();
      if (state) { state.hidden = data.items.length > 0; state.textContent = data.total > 0 ? '' : GrupizoI18n.t('campaigns.detail.interaction.ainda_nao_ha_interacoes_registradas_para_estes_filtros'); }
    } catch (error) {
      if (sequence !== requestSequence) return;
      finishLoading();
      if (!state) return;
      state.hidden = false; state.textContent = campaignLoadErrorMessage(error, 'campaigns.detail.interaction.nao_foi_possivel_carregar_o_engajamento');
    }
  };

  document.querySelectorAll('[data-dialog-open="campaign-engagement-dialog"]').forEach((button) => button.addEventListener('click', () => load(1)));
  communityFilter?.addEventListener('change', () => load(1));
  classificationFilter?.addEventListener('change', () => load(1));
  tagSelect?.addEventListener('change', updateSelection);
  selectAll?.addEventListener('change', () => {
    engagementDialog.querySelectorAll('[data-engagement-member]:not(:disabled)').forEach((input) => {
      input.checked = selectAll.checked;
      selectAll.checked ? selected.add(Number(input.value)) : selected.delete(Number(input.value));
    });
    updateSelection();
  });
  tagButton?.addEventListener('click', async () => {
    if (!(tagButton instanceof HTMLButtonElement) || !(tagSelect instanceof HTMLSelectElement) || selected.size === 0 || tagSelect.value === '') return;
    try {
      const result = await GrupizoFeedback.busy(tagButton, () => GrupizoFeedback.json(engagementDialog.dataset.engagementUrl, {
        method: 'POST',
        json: { csrf_token: engagementDialog.dataset.engagementCsrf, tag_id: Number(tagSelect.value), member_ids: [...selected] },
      }));
      GrupizoToast.show('success', GrupizoI18n.t(Number(result?.tagged) === 1 ? 'campaigns.detail.interaction.tagged_contacts.one' : 'campaigns.detail.interaction.tagged_contacts.other', { count: result?.tagged }));
    } catch (error) {
      GrupizoToast.show('error', error instanceof GrupizoFeedback.RequestError && error.kind === 'http'
        ? (typeof error.payload?.message === 'string' ? error.payload.message : GrupizoI18n.t('campaigns.detail.interaction.nao_foi_possivel_aplicar_a_tag'))
        : GrupizoFeedback.messageFor(error));
    } finally {
      updateSelection();
    }
  });
}
