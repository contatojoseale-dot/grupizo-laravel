(() => {
  'use strict';

  const createDialog = document.querySelector('[data-automation-create-dialog]');
  const deleteDialog = document.querySelector('[data-automation-delete-dialog]');
  const folderCreateDialog = document.querySelector('[data-folder-create-dialog]');
  const folderRenameDialog = document.querySelector('[data-folder-rename-dialog]');
  const folderDeleteDialog = document.querySelector('[data-folder-delete-dialog]');
  const automationMoveDialog = document.querySelector('[data-automation-move-dialog]');
  const closeDialog = (dialog) => {
    if (dialog instanceof HTMLDialogElement && dialog.open) dialog.close();
  };

  document.querySelectorAll('[data-automation-create-open]').forEach((button) => {
    button.addEventListener('click', () => createDialog?.showModal());
  });
  document.querySelectorAll('[data-folder-create-open]').forEach((button) => {
    button.addEventListener('click', () => folderCreateDialog?.showModal());
  });
  document.querySelectorAll('[data-automation-dialog-close]').forEach((button) => {
    button.addEventListener('click', () => closeDialog(button.closest('dialog')));
  });
  document.querySelectorAll('dialog').forEach((dialog) => {
    dialog.addEventListener('click', (event) => {
      if (event.target === dialog) closeDialog(dialog);
    });
  });

  document.querySelectorAll('[data-automation-menu-button]').forEach((button) => {
    button.addEventListener('click', (event) => {
      event.stopPropagation();
      const menu = button.nextElementSibling;
      document.querySelectorAll('.automation-menu').forEach((candidate) => {
        if (candidate !== menu) candidate.hidden = true;
      });
      if (menu instanceof HTMLElement) menu.hidden = !menu.hidden;
    });
  });
  document.addEventListener('click', () => {
    document.querySelectorAll('.automation-menu').forEach((menu) => { menu.hidden = true; });
  });

  document.querySelectorAll('[data-automation-delete]').forEach((button) => {
    button.addEventListener('click', () => {
      if (!(deleteDialog instanceof HTMLDialogElement)) return;
      const id = deleteDialog.querySelector('[data-automation-delete-id]');
      const name = deleteDialog.querySelector('[data-automation-delete-name]');
      if (id instanceof HTMLInputElement) id.value = button.dataset.automationId || '';
      if (name instanceof HTMLElement) name.textContent = button.dataset.automationName || GrupizoI18n.t('automations.js_fallback.automation');
      deleteDialog.showModal();
    });
  });

  document.querySelectorAll('[data-folder-rename]').forEach((button) => {
    button.addEventListener('click', () => {
      if (!(folderRenameDialog instanceof HTMLDialogElement)) return;
      const id = folderRenameDialog.querySelector('[data-folder-rename-id]');
      const name = folderRenameDialog.querySelector('[data-folder-rename-name]');
      if (id instanceof HTMLInputElement) id.value = button.dataset.folderId || '';
      if (name instanceof HTMLInputElement) name.value = button.dataset.folderName || '';
      folderRenameDialog.showModal();
      if (name instanceof HTMLInputElement) {
        requestAnimationFrame(() => { name.focus(); name.select(); });
      }
    });
  });

  document.querySelectorAll('[data-folder-delete]').forEach((button) => {
    button.addEventListener('click', () => {
      if (!(folderDeleteDialog instanceof HTMLDialogElement)) return;
      const id = folderDeleteDialog.querySelector('[data-folder-delete-id]');
      const name = folderDeleteDialog.querySelector('[data-folder-delete-name]');
      if (id instanceof HTMLInputElement) id.value = button.dataset.folderId || '';
      if (name instanceof HTMLElement) name.textContent = button.dataset.folderName || GrupizoI18n.t('automations.js_fallback.folder');
      folderDeleteDialog.showModal();
    });
  });

  document.querySelectorAll('[data-automation-move-open]').forEach((button) => {
    button.addEventListener('click', () => {
      if (!(automationMoveDialog instanceof HTMLDialogElement)) return;
      const id = automationMoveDialog.querySelector('[data-automation-move-id]');
      const name = automationMoveDialog.querySelector('[data-automation-move-name]');
      const folder = automationMoveDialog.querySelector('[data-automation-move-folder]');
      if (id instanceof HTMLInputElement) id.value = button.dataset.automationId || '';
      if (name instanceof HTMLElement) name.textContent = button.dataset.automationName || GrupizoI18n.t('automations.js_fallback.workflow');
      if (folder instanceof HTMLSelectElement) folder.value = button.dataset.folderId === '0' ? '' : (button.dataset.folderId || '');
      automationMoveDialog.showModal();
    });
  });

  // Drag and drop no overview: o POST continua passando pelas mesmas regras
  // de CSRF e pertencimento usadas pelo seletor acessível do modal.
  const dragForm = document.querySelector('[data-automation-drag-form]');
  const draggedAutomationInput = dragForm?.querySelector('[data-drag-automation-id]');
  const destinationFolderInput = dragForm?.querySelector('[data-drag-folder-id]');
  const dropTargets = [...document.querySelectorAll('[data-folder-drop]')];
  const clearDragState = () => {
    document.body.classList.remove('is-dragging-workflow');
    document.querySelectorAll('.is-dragging, .is-drop-target').forEach((element) => {
      element.classList.remove('is-dragging', 'is-drop-target');
    });
  };

  document.querySelectorAll('[data-automation-drag]').forEach((card) => {
    card.addEventListener('dragstart', (event) => {
      const automationId = card.dataset.automationId || '';
      if (!automationId || !event.dataTransfer) {
        event.preventDefault();
        return;
      }
      event.dataTransfer.effectAllowed = 'move';
      event.dataTransfer.setData('application/x-grupizo-automation', automationId);
      event.dataTransfer.setData('text/plain', automationId);
      card.classList.add('is-dragging');
      document.body.classList.add('is-dragging-workflow');
    });
    card.addEventListener('dragend', clearDragState);
  });

  dropTargets.forEach((target) => {
    target.addEventListener('dragover', (event) => {
      event.preventDefault();
      if (event.dataTransfer) event.dataTransfer.dropEffect = 'move';
      dropTargets.forEach((candidate) => candidate.classList.toggle('is-drop-target', candidate === target));
    });
    target.addEventListener('dragleave', (event) => {
      const related = event.relatedTarget;
      if (!(related instanceof Node) || !target.contains(related)) target.classList.remove('is-drop-target');
    });
    target.addEventListener('drop', (event) => {
      event.preventDefault();
      const automationId = event.dataTransfer?.getData('application/x-grupizo-automation')
        || event.dataTransfer?.getData('text/plain') || '';
      if (!(dragForm instanceof HTMLFormElement)
        || !(draggedAutomationInput instanceof HTMLInputElement)
        || !(destinationFolderInput instanceof HTMLInputElement)
        || !/^\d+$/.test(automationId)) {
        clearDragState();
        return;
      }
      draggedAutomationInput.value = automationId;
      destinationFolderInput.value = target.dataset.folderId || '';
      target.classList.add('is-drop-complete');
      dragForm.requestSubmit();
    });
  });
})();
