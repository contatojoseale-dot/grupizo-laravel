/** Gerencia os diálogos da lista de bloqueio; validação e escopo ficam no PHP. */
(() => {
    'use strict';
    document.addEventListener('click', (event) => {
        const open = event.target.closest('[data-blacklist-open]');
        if (open) document.getElementById(open.dataset.blacklistOpen || '')?.showModal();
        const remove = event.target.closest('[data-blacklist-remove]');
        if (remove) {
            const dialog = document.getElementById('blacklist-remove-dialog');
            const id = dialog?.querySelector('[data-blacklist-remove-id]');
            const name = dialog?.querySelector('[data-blacklist-remove-name]');
            if (id) id.value = remove.dataset.entryId || '';
            if (name) name.textContent = remove.dataset.entryName || GrupizoI18n.t('blacklist.remove.fallback_person');
            dialog?.showModal();
        }
        if (event.target.closest('[data-blacklist-close]')) event.target.closest('dialog')?.close();
    });
    document.querySelectorAll('dialog').forEach((dialog) => dialog.addEventListener('click', (event) => {
        if (event.target === dialog) dialog.close();
    }));
})();
