/** Interações da central de grupos e Comunidades; toda autorização é revalidada pelo PHP. */
(() => {
  'use strict';

  const editDialog = document.getElementById('group-edit-dialog');
  const messageDialog = document.getElementById('group-message-dialog');
  const removeDialog = document.getElementById('group-remove-dialog');
  const cropDialog = document.getElementById('group-edit-crop-dialog');
  const editImage = document.querySelector('[data-group-edit-image]');
  const messageText = document.querySelector('[data-group-message-text]');
  const messageImage = document.querySelector('[data-group-message-image]');
  const previewText = document.querySelector('[data-group-preview-text]');
  const previewImage = document.querySelector('[data-group-preview-image]');
  const syncForm = document.querySelector('[data-groups-sync-form]');
  let previewImageUrl = null;
  let activeEntityType = 'group';

  document.querySelectorAll('.group-card-avatar > img').forEach((image) => {
    const showInitial = () => image.remove();
    image.addEventListener('error', showInitial, { once: true });
    if (image.complete && image.naturalWidth === 0) showInitial();
  });

  syncForm?.addEventListener('submit', () => {
    const button = syncForm.querySelector('[data-groups-sync-button]');
    const label = syncForm.querySelector('[data-groups-sync-label]');
    if (!(button instanceof HTMLButtonElement) || button.disabled) return;
    button.disabled = true;
    button.classList.add('is-loading');
    button.setAttribute('aria-busy', 'true');
    if (label) label.textContent = GrupizoI18n.t('groups.sync.loading');
  });

  const closeDialog = (dialog) => dialog instanceof HTMLDialogElement && dialog.close();

  const copyText = async (value) => {
    if (navigator.clipboard?.writeText) {
      await navigator.clipboard.writeText(value);
      return;
    }
    const helper = document.createElement('textarea');
    helper.value = value;
    helper.setAttribute('readonly', '');
    helper.style.position = 'fixed';
    helper.style.opacity = '0';
    document.body.append(helper);
    helper.select();
    const copied = document.execCommand('copy');
    helper.remove();
    if (!copied) throw new Error('Clipboard unavailable');
  };

  const parseInviteUrl = (value) => {
    try {
      const invite = new URL(typeof value === 'string' ? value : '');
      return invite.protocol === 'https:' && invite.hostname === 'chat.whatsapp.com'
        && /^\/[A-Za-z0-9_-]{8,64}$/.test(invite.pathname) ? invite.href : null;
    } catch { return null; }
  };

  const inviteFeedback = (container, message, state = '') => {
    const feedback = container?.querySelector('[data-group-invite-feedback]');
    if (!feedback) return;
    feedback.textContent = message;
    feedback.dataset.state = state;
    window.clearTimeout(Number(feedback.dataset.timer || 0));
    feedback.dataset.timer = String(window.setTimeout(() => {
      feedback.textContent = '';
      feedback.dataset.state = '';
    }, 2200));
  };

  const copyInvite = async (button) => {
    if (!(button instanceof HTMLButtonElement) || button.disabled || button.classList.contains('is-loading')) return;
    const container = button.closest('[data-group-invite]');
    const invite = parseInviteUrl(button.dataset.inviteUrl || '');
    if (!invite) {
      inviteFeedback(container, GrupizoI18n.t('groups.invite.first'), 'error');
      return;
    }
    button.classList.add('is-loading');
    try {
      await copyText(invite);
      button.classList.add('is-copied');
      inviteFeedback(container, GrupizoI18n.t('groups.invite.copied'), 'success');
    } catch {
      inviteFeedback(container, GrupizoI18n.t('groups.invite.copy_failed'), 'error');
    } finally {
      button.classList.remove('is-loading');
      window.setTimeout(() => button.classList.remove('is-copied'), 2200);
    }
  };

  const refreshInvite = async (button) => {
    if (!(button instanceof HTMLButtonElement) || button.disabled || button.classList.contains('is-loading')) return;
    const container = button.closest('[data-group-invite]');
    const value = container?.querySelector('[data-group-invite-value]');
    const copyButton = container?.querySelector('[data-group-copy-invite]');
    button.classList.add('is-loading');
    button.setAttribute('aria-busy', 'true');
    if (copyButton instanceof HTMLButtonElement) copyButton.disabled = true;
    inviteFeedback(container, GrupizoI18n.t('groups.invite.loading'));
    try {
      const response = await fetch(button.dataset.inviteEndpoint || '', {
        method: 'GET',
        credentials: 'same-origin',
        headers: { Accept: 'application/json' },
      });
      const payload = await response.json();
      const invite = parseInviteUrl(payload.inviteUrl);
      if (!response.ok || !invite) {
        throw new Error(typeof payload.error === 'string' ? payload.error : GrupizoI18n.t('groups.invite.unavailable'));
      }
      if (value instanceof HTMLAnchorElement) {
        value.href = invite;
        value.target = '_blank';
        value.rel = 'noopener noreferrer';
        value.removeAttribute('aria-disabled');
        value.classList.remove('is-empty');
        value.textContent = invite;
      }
      if (copyButton instanceof HTMLButtonElement) {
        copyButton.dataset.inviteUrl = invite;
        copyButton.disabled = false;
      }
      inviteFeedback(container, GrupizoI18n.t('groups.invite.updated'), 'success');
    } catch (error) {
      inviteFeedback(container, error instanceof Error ? error.message : GrupizoI18n.t('groups.invite.failed'), 'error');
    } finally {
      button.classList.remove('is-loading');
      button.removeAttribute('aria-busy');
      if (copyButton instanceof HTMLButtonElement && parseInviteUrl(copyButton.dataset.inviteUrl || '')) {
        copyButton.disabled = false;
      }
    }
  };

  document.addEventListener('click', (event) => {
    const close = event.target.closest('[data-group-dialog-close]');
    if (close) closeDialog(close.closest('dialog'));

    const invite = event.target.closest('[data-group-copy-invite]');
    if (invite) void copyInvite(invite);

    const refresh = event.target.closest('[data-group-refresh-invite]');
    if (refresh) void refreshInvite(refresh);

    const edit = event.target.closest('[data-group-edit]');
    if (edit && !edit.disabled && editDialog) {
      try {
        const group = JSON.parse(edit.dataset.group || '{}');
        activeEntityType = group.entityType === 'community' ? 'community' : 'group';
        const entityLabel = activeEntityType === 'community' ? GrupizoI18n.t('groups.type.community') : GrupizoI18n.t('groups.type.group_lower');
        editDialog.querySelector('[data-group-edit-id]').value = String(group.id || '');
        editDialog.querySelector('[data-group-edit-name]').value = group.name || '';
        editDialog.querySelector('[data-group-edit-description]').value = group.description || '';
        editDialog.querySelector('[data-group-edit-title]').textContent = GrupizoI18n.t('groups.edit.named', { name: group.name || entityLabel });
        editDialog.querySelector('[data-group-edit-kicker]').textContent = GrupizoI18n.t(activeEntityType === 'community' ? 'groups.edit.kicker_community' : 'groups.edit.kicker');
        editDialog.querySelector('[data-group-edit-name-label]').textContent = GrupizoI18n.t(activeEntityType === 'community' ? 'groups.edit.name_community' : 'groups.edit.name_group');
        if (editImage) editImage.value = '';
        updateEditImageLabel();
        editDialog.showModal();
      } catch { /* Dataset inválido é ignorado; o servidor nunca o aceitaria. */ }
    }

    const send = event.target.closest('[data-group-send]');
    if (send && !send.disabled && messageDialog) {
      const isCommunity = send.dataset.entityType === 'community';
      messageDialog.querySelector('[data-group-message-id]').value = send.dataset.groupId || '';
      messageDialog.querySelector('[data-group-message-title]').textContent = send.dataset.groupName || (isCommunity ? GrupizoI18n.t('groups.type.community') : GrupizoI18n.t('groups.type.group_lower'));
      messageDialog.querySelector('[data-group-message-kicker]').textContent = isCommunity ? GrupizoI18n.t('groups.send.kicker_community') : GrupizoI18n.t('groups.send.kicker_group');
      messageDialog.querySelector('[data-group-message-copy]').textContent = isCommunity
        ? GrupizoI18n.t('groups.send.description_community')
        : GrupizoI18n.t('groups.send.description_group');
      const phoneTitle = messageDialog.querySelector('.group-message-phone-screen header strong');
      if (phoneTitle) phoneTitle.textContent = send.dataset.groupName || GrupizoI18n.t('groups.type.group');
      const avatar = messageDialog.querySelector('.group-message-phone-avatar');
      if (avatar) {
        avatar.replaceChildren();
        if (send.dataset.groupPicture) {
          const image = new Image();
          image.src = safeImageUrl(send.dataset.groupPicture);
          image.alt = '';
          avatar.append(image);
        } else {
          avatar.textContent = (send.dataset.groupName || 'G').trim().charAt(0).toUpperCase() || 'G';
        }
      }
      if (messageText) messageText.value = '';
      if (messageImage) messageImage.value = '';
      clearPreviewImage();
      updateMessagePreview();
      updateMessageImageLabel();
      messageDialog.showModal();
    }

    const remove = event.target.closest('[data-group-remove]');
    if (remove && !remove.disabled && removeDialog) {
      const isCommunity = remove.dataset.entityType === 'community';
      removeDialog.querySelector('[data-group-remove-id]').value = remove.dataset.groupId || '';
      removeDialog.querySelector('[data-group-remove-name]').textContent = remove.dataset.groupName || (isCommunity ? GrupizoI18n.t('groups.remove.default_community') : GrupizoI18n.t('groups.remove.default_group'));
      removeDialog.querySelector('[data-group-remove-number]').textContent = remove.dataset.groupNumber || GrupizoI18n.t('groups.remove.selected_number');
      removeDialog.querySelector('[data-group-remove-kicker]').textContent = isCommunity ? GrupizoI18n.t('groups.remove.kicker_community') : GrupizoI18n.t('groups.remove.kicker_group');
      removeDialog.querySelector('[data-group-remove-title]').textContent = GrupizoI18n.t(isCommunity ? 'groups.remove.title_community' : 'groups.remove.title_group');
      removeDialog.querySelector('[data-group-remove-copy]').textContent = GrupizoI18n.t(isCommunity ? 'groups.remove.copy_community' : 'groups.remove.copy_group');
      const campaign = remove.dataset.groupCampaign || '';
      const wrap = removeDialog.querySelector('[data-group-remove-campaign-wrap]');
      wrap.hidden = campaign === '';
      const campaignName = removeDialog.querySelector('[data-group-remove-campaign]');
      if (campaignName) campaignName.textContent = campaign;
      removeDialog.showModal();
    }
  });

  document.querySelectorAll('dialog').forEach((dialog) => dialog.addEventListener('click', (event) => {
    if (event.target === dialog) dialog.close();
  }));

  const safeImageUrl = (value) => {
    try {
      const url = new URL(value);
      return url.protocol === 'https:' && (url.hostname === 'whatsapp.net' || url.hostname.endsWith('.whatsapp.net')) ? url.href : '/assets/brand/app-icon-256.webp';
    } catch { return '/assets/brand/app-icon-256.webp'; }
  };

  const updateEditImageLabel = (file = null) => {
    const title = document.querySelector('[data-group-edit-image-title]');
    const name = document.querySelector('[data-group-edit-image-name]');
    if (title) title.textContent = file ? GrupizoI18n.t('groups.media.ready') : GrupizoI18n.t(activeEntityType === 'community' ? 'groups.edit.photo_community' : 'groups.edit.photo_group');
    if (name) name.textContent = file ? `${file.name} · ${(file.size / 1024 / 1024).toFixed(1)} MB · 640 × 640` : GrupizoI18n.t('groups.media.hint');
  };

  const updateMessageImageLabel = () => {
    const file = messageImage?.files?.[0];
    const title = document.querySelector('[data-group-message-image-title]');
    const name = document.querySelector('[data-group-message-image-name]');
    if (title) title.textContent = file ? GrupizoI18n.t('groups.media.selected') : GrupizoI18n.t('groups.media.add');
    if (name) name.textContent = file ? `${file.name} · ${(file.size / 1024 / 1024).toFixed(1)} MB` : GrupizoI18n.t('groups.media.hint');
  };

  const clearPreviewImage = () => {
    if (previewImageUrl) URL.revokeObjectURL(previewImageUrl);
    previewImageUrl = null;
    if (previewImage) {
      previewImage.hidden = true;
      previewImage.removeAttribute('src');
    }
  };

  const updateMessagePreview = () => {
    const value = messageText?.value || '';
    if (previewText) previewText.textContent = value || GrupizoI18n.t('groups.preview.placeholder');
    const count = document.querySelector('[data-group-message-count]');
    if (count) count.textContent = String(value.length);
    document.querySelectorAll('[data-group-preview-time]').forEach((element) => {
      element.textContent = new Intl.DateTimeFormat('pt-BR', { hour: '2-digit', minute: '2-digit' }).format(new Date());
    });
  };
  messageText?.addEventListener('input', updateMessagePreview);
  document.querySelectorAll('[data-group-format]').forEach((button) => button.addEventListener('click', () => {
    if (!(messageText instanceof HTMLTextAreaElement)) return;
    const start = messageText.selectionStart;
    const end = messageText.selectionEnd;
    const selected = messageText.value.slice(start, end) || GrupizoI18n.t('groups.format.default_text');
    const type = button.dataset.groupFormat;
    const replacement = type === 'list'
      ? selected.split(/\r?\n/).map((line) => `- ${line.replace(/^[-*]\s*/, '')}`).join('\n')
      : type === 'bold' ? `*${selected}*`
        : type === 'italic' ? `_${selected}_`
          : type === 'strike' ? `~${selected}~`
            : `\`\`\`${selected}\`\`\``;
    messageText.setRangeText(replacement, start, end, 'select');
    messageText.focus();
    updateMessagePreview();
  }));
  messageImage?.addEventListener('change', () => {
    clearPreviewImage();
    const file = messageImage.files?.[0];
    if (file && previewImage) {
      previewImageUrl = URL.createObjectURL(file);
      previewImage.src = previewImageUrl;
      previewImage.hidden = false;
    }
    updateMessageImageLabel();
  });
  messageDialog?.addEventListener('close', clearPreviewImage);

  // Recorte quadrado usado pelo WhatsApp para a foto circular do item.
  const canvas = document.querySelector('[data-group-crop-canvas]');
  const zoom = document.querySelector('[data-group-crop-zoom]');
  let crop = null;
  const clamp = () => {
    if (!crop) return;
    const width = crop.image.naturalWidth * crop.scale;
    const height = crop.image.naturalHeight * crop.scale;
    crop.offsetX = Math.max(-(width - 640) / 2, Math.min((width - 640) / 2, crop.offsetX));
    crop.offsetY = Math.max(-(height - 640) / 2, Math.min((height - 640) / 2, crop.offsetY));
  };
  const render = () => {
    if (!crop || !canvas) return;
    const context = canvas.getContext('2d');
    const width = crop.image.naturalWidth * crop.scale;
    const height = crop.image.naturalHeight * crop.scale;
    context.fillStyle = '#0b1220';
    context.fillRect(0, 0, 640, 640);
    context.drawImage(crop.image, 320 - width / 2 + crop.offsetX, 320 - height / 2 + crop.offsetY, width, height);
  };
  const cancelCrop = () => {
    crop = null;
    if (editImage) editImage.value = '';
    updateEditImageLabel();
    closeDialog(cropDialog);
    editDialog?.showModal();
  };
  editImage?.addEventListener('change', () => {
    const file = editImage.files?.[0];
    if (!file || !file.type.startsWith('image/') || !canvas || !cropDialog) return;
    const cropKicker = document.querySelector('[data-group-crop-kicker]');
    if (cropKicker) cropKicker.textContent = GrupizoI18n.t(activeEntityType === 'community' ? 'groups.crop.kicker_community' : 'groups.crop.kicker_group');
    const reader = new FileReader();
    reader.onload = () => {
      const image = new Image();
      image.onload = () => {
        const minimumScale = Math.max(640 / image.naturalWidth, 640 / image.naturalHeight);
        crop = { image, minimumScale, scale: minimumScale, offsetX: 0, offsetY: 0, dragging: null };
        if (zoom) zoom.value = '100';
        render();
        editDialog?.close();
        cropDialog.showModal();
      };
      image.src = String(reader.result || '');
    };
    reader.readAsDataURL(file);
  });
  zoom?.addEventListener('input', () => {
    if (!crop) return;
    crop.scale = crop.minimumScale * (Number(zoom.value) / 100);
    clamp(); render();
  });
  canvas?.addEventListener('pointerdown', (event) => {
    if (!crop) return;
    crop.dragging = { x: event.clientX, y: event.clientY, offsetX: crop.offsetX, offsetY: crop.offsetY };
    canvas.setPointerCapture?.(event.pointerId);
  });
  canvas?.addEventListener('pointermove', (event) => {
    if (!crop?.dragging) return;
    crop.offsetX = crop.dragging.offsetX + ((event.clientX - crop.dragging.x) * (640 / canvas.clientWidth));
    crop.offsetY = crop.dragging.offsetY + ((event.clientY - crop.dragging.y) * (640 / canvas.clientHeight));
    clamp(); render();
  });
  ['pointerup', 'pointercancel'].forEach((name) => canvas?.addEventListener(name, () => { if (crop) crop.dragging = null; }));
  document.querySelectorAll('[data-group-crop-cancel]').forEach((button) => button.addEventListener('click', cancelCrop));
  document.querySelector('[data-group-crop-apply]')?.addEventListener('click', () => {
    if (!canvas || !editImage || !crop) return;
    canvas.toBlob((blob) => {
      if (!blob) return;
      const file = new File([blob], 'foto-do-grupo.jpg', { type: 'image/jpeg', lastModified: Date.now() });
      const transfer = new DataTransfer();
      transfer.items.add(file);
      editImage.files = transfer.files;
      updateEditImageLabel(file);
      crop = null;
      cropDialog?.close();
      editDialog?.showModal();
    }, 'image/jpeg', .92);
  });
})();
