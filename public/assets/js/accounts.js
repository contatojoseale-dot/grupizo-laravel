const clientDialog = document.querySelector('[data-client-dialog]');
document.querySelectorAll('[data-client-modal-open]').forEach((button) => button.addEventListener('click', () => clientDialog?.showModal()));
document.querySelectorAll('[data-client-modal-close]').forEach((button) => button.addEventListener('click', () => clientDialog?.close()));

const numberDialog = document.querySelector('[data-number-dialog]');
const numberClientId = numberDialog?.querySelector('[data-number-client-id]');
const numberClientName = numberDialog?.querySelector('[data-number-client-name]');
document.querySelectorAll('[data-number-modal-open]').forEach((button) => button.addEventListener('click', () => {
  if (numberClientId) numberClientId.value = button.dataset.clientId || '';
  if (numberClientName) numberClientName.textContent = button.dataset.clientName || GrupizoI18n.t('accounts.client_fallback');
  numberDialog?.showModal();
}));
document.querySelectorAll('[data-number-modal-close]').forEach((button) => button.addEventListener('click', () => numberDialog?.close()));

const bindDeleteDialog = (selector, triggerSelector, idSelector, nameSelector, closeSelector, idKey, nameKey) => {
  const dialog = document.querySelector(selector);
  const id = dialog?.querySelector(idSelector);
  const name = dialog?.querySelector(nameSelector);
  document.querySelectorAll(triggerSelector).forEach((button) => button.addEventListener('click', () => {
    if (id) id.value = button.dataset[idKey] || '';
    if (name) name.textContent = button.dataset[nameKey] || '';
    dialog?.showModal();
  }));
  document.querySelectorAll(closeSelector).forEach((button) => button.addEventListener('click', () => dialog?.close()));
};

bindDeleteDialog('[data-delete-client-dialog]', '[data-delete-client-open]', '[data-delete-client-id]', '[data-delete-client-name]', '[data-delete-client-close]', 'clientId', 'clientName');
bindDeleteDialog('[data-delete-number-dialog]', '[data-delete-number-open]', '[data-delete-number-id]', '[data-delete-number-name]', '[data-delete-number-close]', 'connectionId', 'numberName');

const numberCardMenus = [...document.querySelectorAll('[data-number-card-menu]')];
const closeNumberCardMenu = (menu, restoreFocus = false) => {
  const trigger = menu?.querySelector('[data-number-card-menu-trigger]');
  const popover = menu?.querySelector('[data-number-card-menu-popover]');
  if (!trigger || !popover || popover.hidden) return;
  popover.classList.remove('is-open');
  popover.hidden = true;
  trigger.setAttribute('aria-expanded', 'false');
  if (restoreFocus) trigger.focus();
};
const closeOtherNumberCardMenus = (currentMenu = null) => {
  numberCardMenus.forEach((menu) => { if (menu !== currentMenu) closeNumberCardMenu(menu); });
};
numberCardMenus.forEach((menu) => {
  const trigger = menu.querySelector('[data-number-card-menu-trigger]');
  const popover = menu.querySelector('[data-number-card-menu-popover]');
  if (!trigger || !popover) return;
  trigger.addEventListener('click', () => {
    const opening = popover.hidden;
    closeOtherNumberCardMenus(menu);
    if (!opening) { closeNumberCardMenu(menu, true); return; }
    popover.hidden = false;
    trigger.setAttribute('aria-expanded', 'true');
    window.requestAnimationFrame(() => popover.classList.add('is-open'));
  });
  popover.addEventListener('click', (event) => {
    if (event.target.closest('[role="menuitem"]')) closeNumberCardMenu(menu);
  });
  popover.addEventListener('keydown', (event) => {
    if (event.key === 'Escape') { event.preventDefault(); closeNumberCardMenu(menu, true); return; }
    const items = [...popover.querySelectorAll('[role="menuitem"]')];
    if (!items.length || !['ArrowDown', 'ArrowUp', 'Home', 'End'].includes(event.key)) return;
    event.preventDefault();
    const current = items.indexOf(document.activeElement);
    const next = event.key === 'Home' ? 0 : event.key === 'End' ? items.length - 1 : (current + (event.key === 'ArrowUp' ? -1 : 1) + items.length) % items.length;
    items[next].focus();
  });
});
document.addEventListener('pointerdown', (event) => {
  if (!event.target.closest('[data-number-card-menu]')) closeOtherNumberCardMenus();
});

document.querySelectorAll('[data-phone-input]').forEach((input) => input.addEventListener('input', () => {
  const digits = input.value.replace(/\D/g, '').slice(0, 15);
  if (digits.startsWith('55')) {
    const local = digits.slice(2);
    const area = local.slice(0, 2);
    const prefix = local.slice(2, 7);
    const suffix = local.slice(7, 11);
    let formatted = '+55';
    if (area) formatted += ` (${area}`;
    if (area.length === 2) formatted += ')';
    if (prefix) formatted += ` ${prefix}`;
    if (suffix) formatted += `-${suffix}`;
    input.value = formatted;
    return;
  }
  input.value = digits === '' ? '' : `+${digits}`;
}));

const renameNumberDialog = document.querySelector('[data-rename-number-dialog]');
const renameNumberId = renameNumberDialog?.querySelector('[data-rename-number-id]');
const renameNumberName = renameNumberDialog?.querySelector('[data-rename-number-name]');
document.querySelectorAll('[data-rename-number-open]').forEach((button) => button.addEventListener('click', () => {
  if (renameNumberId) renameNumberId.value = button.dataset.connectionId || '';
  if (renameNumberName) renameNumberName.value = button.dataset.numberName || '';
  renameNumberDialog?.showModal();
  window.requestAnimationFrame(() => {
    renameNumberName?.focus();
    renameNumberName?.select();
  });
}));
document.querySelectorAll('[data-rename-number-close]').forEach((button) => button.addEventListener('click', () => renameNumberDialog?.close()));

const whatsappProfileDialog = document.querySelector('[data-whatsapp-profile-dialog]');
const whatsappProfileForm = whatsappProfileDialog?.querySelector('form');
const whatsappProfileId = whatsappProfileDialog?.querySelector('[data-whatsapp-profile-id]');
const whatsappProfileNumberName = whatsappProfileDialog?.querySelector('[data-whatsapp-profile-number-name]');
const whatsappProfileNumberPhone = whatsappProfileDialog?.querySelector('[data-whatsapp-profile-number-phone]');
const whatsappProfileName = whatsappProfileDialog?.querySelector('[data-whatsapp-profile-name]');
const whatsappProfileNameHint = whatsappProfileDialog?.querySelector('[data-whatsapp-profile-name-hint]');
const profilePictureInput = whatsappProfileDialog?.querySelector('[data-profile-picture-input]');
const profilePictureName = whatsappProfileDialog?.querySelector('[data-profile-picture-name]');
const profilePictureTitle = whatsappProfileDialog?.querySelector('[data-profile-picture-title]');
const profilePictureDropzone = whatsappProfileDialog?.querySelector('[data-profile-picture-dropzone]');
const profilePictureRemove = whatsappProfileDialog?.querySelector('[data-profile-picture-remove]');
const profilePictureHint = GrupizoI18n.t('accounts.profile.file_click_hint');

const updateProfilePictureState = () => {
  const removingPicture = Boolean(profilePictureRemove?.checked);
  if (removingPicture && profilePictureInput) profilePictureInput.value = '';
  const selectedFile = removingPicture ? null : profilePictureInput?.files?.[0];
  if (profilePictureInput) profilePictureInput.disabled = removingPicture;
  if (profilePictureDropzone) {
    profilePictureDropzone.classList.toggle('is-selected', Boolean(selectedFile));
    profilePictureDropzone.classList.toggle('is-disabled', removingPicture);
  }
  profilePictureRemove?.closest('.profile-remove-option')?.classList.toggle('is-active', removingPicture);
  if (profilePictureTitle) profilePictureTitle.textContent = removingPicture ? GrupizoI18n.t('accounts.profile.removing') : selectedFile ? GrupizoI18n.t('accounts.profile.selected') : GrupizoI18n.t('accounts.profile.upload');
  if (profilePictureName) profilePictureName.textContent = removingPicture ? GrupizoI18n.t('accounts.profile.removing_hint') : selectedFile?.name || profilePictureHint;
};

let whatsappProfileNameRequest = 0;
const whatsappConnectionSnapshots = new Map();
const whatsappConnectionRequests = new Map();

const fetchWhatsAppConnection = (connectionId) => {
  const normalizedConnectionId = String(connectionId || '');
  if (normalizedConnectionId === '') return Promise.reject(new Error('Missing WhatsApp connection.'));

  const pendingRequest = whatsappConnectionRequests.get(normalizedConnectionId);
  if (pendingRequest) return pendingRequest;

  const request = fetch(`${document.querySelector('[data-connection-status-endpoint]')?.dataset.connectionStatusEndpoint || '/numbers/connection-status'}?connection=${encodeURIComponent(normalizedConnectionId)}`, { credentials: 'same-origin', cache: 'no-store' })
    .then(async (response) => {
      const connection = await response.json();
      if (!response.ok) throw new Error('Unable to load WhatsApp connection.');
      whatsappConnectionSnapshots.set(normalizedConnectionId, connection);
      return connection;
    })
    .finally(() => whatsappConnectionRequests.delete(normalizedConnectionId));

  whatsappConnectionRequests.set(normalizedConnectionId, request);
  return request;
};

const showWhatsAppProfileName = (connection) => {
  const profileName = typeof connection?.profileName === 'string' ? connection.profileName.trim() : '';
  if (whatsappProfileName && whatsappProfileName.dataset.edited !== 'true') whatsappProfileName.value = profileName;
  if (whatsappProfileName) {
    whatsappProfileName.dataset.currentValue = profileName;
    whatsappProfileName.placeholder = GrupizoI18n.t('accounts.profile.name_example');
  }
  if (whatsappProfileNameHint) {
    whatsappProfileNameHint.textContent = profileName !== ''
      ? GrupizoI18n.t('accounts.profile.name_current')
      : GrupizoI18n.t('accounts.profile.name_unknown');
  }
};

const loadWhatsAppProfileName = async (connectionId, requestId) => {
  try {
    const connection = await fetchWhatsAppConnection(connectionId);
    if (requestId !== whatsappProfileNameRequest || whatsappProfileId?.value !== connectionId) return;
    showWhatsAppProfileName(connection);
  } catch {
    if (requestId !== whatsappProfileNameRequest || whatsappProfileId?.value !== connectionId) return;
    if (whatsappProfileName) whatsappProfileName.placeholder = GrupizoI18n.t('accounts.profile.name_example');
    if (whatsappProfileNameHint) whatsappProfileNameHint.textContent = GrupizoI18n.t('accounts.profile.name_failed');
  }
};

document.querySelectorAll('[data-whatsapp-profile-open]').forEach((button) => button.addEventListener('click', () => {
  const connectionId = button.dataset.connectionId || '';
  const cachedConnection = whatsappConnectionSnapshots.get(connectionId);
  whatsappProfileForm?.reset();
  if (whatsappProfileId) whatsappProfileId.value = connectionId;
  if (whatsappProfileNumberName) whatsappProfileNumberName.value = button.dataset.numberName || '';
  if (whatsappProfileName) {
    whatsappProfileName.value = '';
    whatsappProfileName.placeholder = cachedConnection ? GrupizoI18n.t('accounts.profile.name_example') : GrupizoI18n.t('accounts.profile.name_loading');
    whatsappProfileName.dataset.currentValue = '';
    whatsappProfileName.dataset.edited = 'false';
  }
  if (cachedConnection) {
    showWhatsAppProfileName(cachedConnection);
  } else if (whatsappProfileNameHint) {
    whatsappProfileNameHint.textContent = GrupizoI18n.t('accounts.profile.name_fetching');
  }
  if (whatsappProfileNumberPhone) {
    whatsappProfileNumberPhone.value = button.dataset.numberPhone || '';
    whatsappProfileNumberPhone.dispatchEvent(new Event('input'));
  }
  updateProfilePictureState();
  whatsappProfileDialog?.showModal();
  const requestId = ++whatsappProfileNameRequest;
  if (!cachedConnection) void loadWhatsAppProfileName(connectionId, requestId);
}));
document.querySelectorAll('[data-whatsapp-profile-close]').forEach((button) => button.addEventListener('click', () => whatsappProfileDialog?.close()));
whatsappProfileName?.addEventListener('input', () => { whatsappProfileName.dataset.edited = 'true'; });
whatsappProfileForm?.addEventListener('submit', () => {
  if (!whatsappProfileName) return;
  const currentValue = whatsappProfileName.dataset.currentValue || '';
  if (whatsappProfileName.dataset.edited !== 'true' || whatsappProfileName.value.trim() === currentValue) {
    whatsappProfileName.value = '';
  }
});
profilePictureInput?.addEventListener('change', updateProfilePictureState);
profilePictureRemove?.addEventListener('change', updateProfilePictureState);
profilePictureDropzone?.addEventListener('dragover', (event) => {
  event.preventDefault();
  if (profilePictureInput?.disabled) return;
  profilePictureDropzone.classList.add('is-dragging');
});
profilePictureDropzone?.addEventListener('dragleave', () => profilePictureDropzone.classList.remove('is-dragging'));
profilePictureDropzone?.addEventListener('drop', (event) => {
  event.preventDefault();
  profilePictureDropzone.classList.remove('is-dragging');
  if (profilePictureInput?.disabled || !event.dataTransfer?.files?.length) return;
  try {
    profilePictureInput.files = event.dataTransfer.files;
    profilePictureInput.dispatchEvent(new Event('change', { bubbles: true }));
  } catch {
    profilePictureInput.click();
  }
});

const bulkProfileDialog = document.querySelector('[data-bulk-profile-dialog]');
const bulkProfileForm = bulkProfileDialog?.querySelector('[data-bulk-profile-form]');
const bulkSelectionStep = bulkProfileDialog?.querySelector('[data-bulk-profile-step="select"]');
const bulkConfigureStep = bulkProfileDialog?.querySelector('[data-bulk-profile-step="configure"]');
const bulkSelectionInputs = [...(bulkProfileDialog?.querySelectorAll('[data-bulk-selection-input]') ?? [])];
const bulkNumberOptions = [...(bulkProfileDialog?.querySelectorAll('.bulk-number-option') ?? [])];
const bulkNumberSearch = bulkProfileDialog?.querySelector('[data-bulk-number-search]');
const bulkSearchEmpty = bulkProfileDialog?.querySelector('[data-bulk-number-search-empty]');
const bulkSelectionCount = bulkProfileDialog?.querySelector('[data-bulk-selection-count]');
const bulkConfigCount = bulkProfileDialog?.querySelector('[data-bulk-config-count]');
const bulkNextButton = bulkProfileDialog?.querySelector('[data-bulk-profile-next]');
const bulkSelectAllButton = bulkProfileDialog?.querySelector('[data-bulk-select-all]');
const bulkClearAllButton = bulkProfileDialog?.querySelector('[data-bulk-clear-all]');
const bulkPictureInput = bulkProfileDialog?.querySelector('[data-bulk-profile-picture-input]');
const bulkPictureName = bulkProfileDialog?.querySelector('[data-bulk-profile-picture-name]');
const bulkPictureTitle = bulkProfileDialog?.querySelector('[data-bulk-profile-picture-title]');
const bulkPictureDropzone = bulkProfileDialog?.querySelector('[data-bulk-profile-picture-dropzone]');
const bulkPictureRemove = bulkProfileDialog?.querySelector('[data-bulk-profile-picture-remove]');
const bulkConfirmedInput = bulkProfileDialog?.querySelector('[data-bulk-confirmed]');
const bulkConfirmDialog = document.querySelector('[data-bulk-confirm-dialog]');
const bulkConfirmCount = bulkConfirmDialog?.querySelector('[data-bulk-confirm-count]');
const bulkPictureHint = GrupizoI18n.t('accounts.profile.file_click_hint');
let bulkFormConfirmed = false;

const getBulkSelectionCount = () => bulkSelectionInputs.filter((input) => input.checked).length;
const formatBulkNumberCount = (count) => GrupizoI18n.t(count === 1 ? 'accounts.number_count.one' : 'accounts.number_count.other', { count });
const normalizeBulkSearch = (value) => value.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();

const filterBulkNumbers = () => {
  const query = normalizeBulkSearch((bulkNumberSearch?.value || '').trim());
  let matches = 0;
  bulkNumberOptions.forEach((option) => {
    const isMatch = query === '' || normalizeBulkSearch(option.textContent || '').includes(query);
    option.hidden = !isMatch;
    if (isMatch) matches++;
  });
  if (bulkSearchEmpty) bulkSearchEmpty.hidden = matches !== 0;
};

const syncBulkSelection = () => {
  const count = getBulkSelectionCount();
  bulkSelectionInputs.forEach((input) => input.closest('.bulk-number-option')?.classList.toggle('is-selected', input.checked));
  if (bulkSelectionCount) {
    bulkSelectionCount.textContent = count === 0 ? GrupizoI18n.t('accounts.bulk.none_selected') : GrupizoI18n.t(count === 1 ? 'accounts.bulk.selected_count.one' : 'accounts.bulk.selected_count.other', { count });
  }
  if (bulkConfigCount) bulkConfigCount.textContent = formatBulkNumberCount(count);
  if (bulkNextButton) bulkNextButton.disabled = count === 0;
};

const setBulkProfileStep = (step) => {
  if (bulkSelectionStep) bulkSelectionStep.hidden = step !== 'select';
  if (bulkConfigureStep) bulkConfigureStep.hidden = step !== 'configure';
};

const updateBulkPictureState = () => {
  const removingPicture = Boolean(bulkPictureRemove?.checked);
  if (removingPicture && bulkPictureInput) bulkPictureInput.value = '';
  const selectedFile = removingPicture ? null : bulkPictureInput?.files?.[0];
  if (bulkPictureInput) bulkPictureInput.disabled = removingPicture;
  if (bulkPictureDropzone) {
    bulkPictureDropzone.classList.toggle('is-selected', Boolean(selectedFile));
    bulkPictureDropzone.classList.toggle('is-disabled', removingPicture);
  }
  bulkPictureRemove?.closest('.profile-remove-option')?.classList.toggle('is-active', removingPicture);
  if (bulkPictureTitle) bulkPictureTitle.textContent = removingPicture ? GrupizoI18n.t('accounts.bulk.removing') : selectedFile ? GrupizoI18n.t('accounts.profile.selected') : GrupizoI18n.t('accounts.profile.upload');
  if (bulkPictureName) bulkPictureName.textContent = removingPicture ? GrupizoI18n.t('accounts.bulk.removing_hint') : selectedFile?.name || bulkPictureHint;
};

document.querySelectorAll('[data-bulk-profile-open]').forEach((button) => button.addEventListener('click', () => {
  bulkProfileForm?.reset();
  bulkFormConfirmed = false;
  if (bulkConfirmedInput) bulkConfirmedInput.value = '0';
  setBulkProfileStep('select');
  updateBulkPictureState();
  syncBulkSelection();
  filterBulkNumbers();
  bulkProfileDialog?.showModal();
}));

bulkProfileDialog?.querySelectorAll('[data-bulk-profile-close]').forEach((button) => button.addEventListener('click', () => bulkProfileDialog.close()));
bulkProfileDialog?.querySelectorAll('[data-bulk-profile-back]').forEach((button) => button.addEventListener('click', () => setBulkProfileStep('select')));
bulkSelectionInputs.forEach((input) => input.addEventListener('change', syncBulkSelection));
bulkNumberSearch?.addEventListener('input', filterBulkNumbers);
bulkNumberSearch?.addEventListener('search', filterBulkNumbers);
bulkSelectAllButton?.addEventListener('click', () => {
  bulkSelectionInputs.forEach((input) => { input.checked = true; });
  syncBulkSelection();
});
bulkClearAllButton?.addEventListener('click', () => {
  bulkSelectionInputs.forEach((input) => { input.checked = false; });
  syncBulkSelection();
});
bulkNextButton?.addEventListener('click', () => {
  if (getBulkSelectionCount() === 0) return;
  setBulkProfileStep('configure');
});
bulkPictureInput?.addEventListener('change', updateBulkPictureState);
bulkPictureRemove?.addEventListener('change', updateBulkPictureState);
bulkPictureDropzone?.addEventListener('dragover', (event) => {
  event.preventDefault();
  if (bulkPictureInput?.disabled) return;
  bulkPictureDropzone.classList.add('is-dragging');
});
bulkPictureDropzone?.addEventListener('dragleave', () => bulkPictureDropzone.classList.remove('is-dragging'));
bulkPictureDropzone?.addEventListener('drop', (event) => {
  event.preventDefault();
  bulkPictureDropzone.classList.remove('is-dragging');
  if (bulkPictureInput?.disabled || !event.dataTransfer?.files?.length) return;
  try {
    bulkPictureInput.files = event.dataTransfer.files;
    bulkPictureInput.dispatchEvent(new Event('change', { bubbles: true }));
  } catch {
    bulkPictureInput.click();
  }
});
bulkProfileForm?.addEventListener('submit', (event) => {
  if (bulkFormConfirmed) return;
  event.preventDefault();
  const count = getBulkSelectionCount();
  if (count === 0) {
    setBulkProfileStep('select');
    syncBulkSelection();
    return;
  }
  if (bulkConfirmCount) bulkConfirmCount.textContent = formatBulkNumberCount(count);
  bulkConfirmDialog?.showModal();
});
bulkConfirmDialog?.querySelectorAll('[data-bulk-confirm-cancel]').forEach((button) => button.addEventListener('click', () => bulkConfirmDialog.close()));
bulkConfirmDialog?.querySelectorAll('[data-bulk-confirm-apply]').forEach((button) => button.addEventListener('click', () => {
  if (bulkConfirmedInput) bulkConfirmedInput.value = '1';
  bulkFormConfirmed = true;
  bulkConfirmDialog.close();
  bulkProfileForm?.requestSubmit();
}));

const setProfileAvatar = (connectionId, profilePictureUrl) => {
  if (!connectionId || !profilePictureUrl) return;
  document.querySelectorAll('[data-number-avatar]').forEach((avatar) => {
    if (avatar.dataset.connectionId !== connectionId) return;
    const image = avatar.querySelector('[data-number-avatar-image]');
    if (image) {
      image.src = profilePictureUrl;
      image.hidden = false;
    }
  });
};

const refreshProfileAvatar = async (avatar, attemptsLeft = 6) => {
  try {
    const connection = await fetchWhatsAppConnection(avatar.dataset.connectionId || '');
    setProfileAvatar(connection.connectionId, connection.profilePictureUrl);
    if (connection.status === 'connecting' && attemptsLeft > 0) {
      window.setTimeout(() => { void refreshProfileAvatar(avatar, attemptsLeft - 1); }, 1_500);
    }
  } catch {
    // A foto é complementar; o monograma permanece como alternativa visual.
  }
};

const connectedProfileAvatars = [...document.querySelectorAll('[data-number-avatar][data-connected="true"]')];
document.querySelectorAll('[data-number-avatar]').forEach((avatar) => {
  const image = avatar.querySelector('[data-number-avatar-image]');
  image?.addEventListener('error', () => {
    const fallbackUrl = avatar.dataset.defaultAvatarUrl || '/assets/images/whatsapp-default-avatar.png';
    if (image.getAttribute('src') !== fallbackUrl) image.src = fallbackUrl;
  });
});
connectedProfileAvatars.forEach((avatar) => {
  void refreshProfileAvatar(avatar);
});
window.setInterval(() => {
  if (document.visibilityState !== 'visible') return;
  connectedProfileAvatars.forEach((avatar) => { void refreshProfileAvatar(avatar, 0); });
}, 5 * 60 * 1000);

const statusPanel = document.querySelector('[data-connection-status]');
if (statusPanel) {
  const title = statusPanel.querySelector('[data-connection-title]');
  const copy = statusPanel.querySelector('[data-connection-copy]');
  const state = statusPanel.querySelector('[data-connection-state]');
  const image = statusPanel.querySelector('[data-whatsapp-qr]');
  const placeholder = statusPanel.querySelector('[data-qr-placeholder]');
  const qrFrame = statusPanel.querySelector('[data-qr-frame]');
  const expiry = statusPanel.querySelector('[data-qr-expiry]');
  const refreshForm = statusPanel.querySelector('[data-refresh-qr-form]');
  let timer;
  let expiryTimer;
  let connectionFlowFinished = false;

  const finishConnectionFlow = () => {
    if (connectionFlowFinished) return;
    connectionFlowFinished = true;
    window.clearInterval(timer);
    window.clearInterval(expiryTimer);
    const destination = new URL(window.location.href);
    destination.searchParams.delete('connection');
    window.location.replace(`${destination.pathname}${destination.search}${destination.hash}`);
  };

  const renderExpiry = (expiresAt) => {
    if (!expiry) return;
    window.clearInterval(expiryTimer);
    if (!expiresAt) {
      expiry.hidden = true;
      return;
    }
    const updateExpiry = () => {
      const seconds = Math.ceil((Date.parse(expiresAt) - Date.now()) / 1000);
      if (seconds <= 0) {
        expiry.textContent = GrupizoI18n.t('accounts.qr.expired');
        return;
      }
      const minutes = String(Math.floor(seconds / 60)).padStart(2, '0');
      const remainder = String(seconds % 60).padStart(2, '0');
      expiry.textContent = GrupizoI18n.t('accounts.qr.expires', { time: `${minutes}:${remainder}` });
    };
    expiry.hidden = false;
    updateExpiry();
    expiryTimer = window.setInterval(updateExpiry, 1000);
  };

  const render = (connection) => {
    const status = connection.status;
    const messages = {
      registered: [GrupizoI18n.t('accounts.qr.registered_title'), GrupizoI18n.t('accounts.qr.registered_copy'), GrupizoI18n.t('accounts.qr.registered_state')],
      connecting: [GrupizoI18n.t('accounts.qr.preparing_title'), GrupizoI18n.t('accounts.qr.preparing_copy'), GrupizoI18n.t('accounts.status.connecting')],
      awaiting_qr: [GrupizoI18n.t('accounts.qr.scan_title'), GrupizoI18n.t('accounts.qr.scan_copy'), GrupizoI18n.t('accounts.qr.scan_state')],
      connected: [GrupizoI18n.t('accounts.qr.connected_title'), GrupizoI18n.t('accounts.qr.connected_copy'), GrupizoI18n.t('accounts.status.connected')],
      disconnected: [GrupizoI18n.t('accounts.qr.disconnected_title'), GrupizoI18n.t('accounts.qr.disconnected_copy'), GrupizoI18n.t('accounts.status.disconnected')],
      unavailable: [GrupizoI18n.t('accounts.qr.unavailable_title'), GrupizoI18n.t('accounts.qr.unavailable_copy'), GrupizoI18n.t('accounts.qr.unavailable_state')],
    };
    const [heading, description, label] = messages[status] ?? messages.connecting;
    if (title) title.textContent = heading;
    if (copy) copy.textContent = description;
    if (state) { state.textContent = label; state.dataset.status = status; }
    if (refreshForm) refreshForm.hidden = status === 'connected';
    renderExpiry(status === 'awaiting_qr' ? connection.qrExpiresAt : null);
    if (qrFrame) qrFrame.dataset.status = status;
    if (connection.qrDataUrl && image) {
      image.src = connection.qrDataUrl;
      image.hidden = false;
      if (placeholder) placeholder.hidden = true;
    } else if (image) {
      image.hidden = true;
      if (placeholder) {
        const qrMessages = {
          connecting: GrupizoI18n.t('accounts.qr.preparing_placeholder'),
          registered: GrupizoI18n.t('accounts.qr.registered_placeholder'),
          connected: GrupizoI18n.t('accounts.qr.connected_placeholder'),
          disconnected: GrupizoI18n.t('accounts.qr.disconnected_placeholder'),
          unavailable: GrupizoI18n.t('accounts.qr.unavailable_placeholder'),
        };
        placeholder.textContent = qrMessages[status] ?? GrupizoI18n.t('accounts.qr.awaiting_placeholder');
        placeholder.hidden = false;
      }
    }
    if (status === 'connected') setProfileAvatar(connection.connectionId, connection.profilePictureUrl);
    if (status === 'connected' || status === 'disconnected') window.clearInterval(timer);
  };

  const checkStatus = async () => {
    try {
      const response = await fetch(statusPanel.dataset.statusUrl, { credentials: 'same-origin', cache: 'no-store' });
      const connection = await response.json();
      if (response.ok && connection.status === 'connected') {
        finishConnectionFlow();
        return;
      }
      render(response.ok ? connection : { status: 'unavailable' });
    } catch {
      render({ status: 'unavailable' });
    }
  };

  checkStatus();
  timer = window.setInterval(checkStatus, 3000);
}
