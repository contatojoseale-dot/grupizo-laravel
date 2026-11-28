/**
 * Central de contatos.
 *
 * Mantém seleção em massa, diálogos e o drawer de detalhes em um único
 * módulo. O servidor continua revalidando propriedade e CSRF em toda ação.
 */
(() => {
    'use strict';

    const selectAll = document.querySelector('[data-contacts-select-all]');
    const contactChecks = [...document.querySelectorAll('[data-contact-select]')];
    const bulkBar = document.querySelector('[data-contacts-bulk-bar]');
    const selectedCount = document.querySelector('[data-contacts-selected-count]');
    const selectedLabel = document.querySelector('[data-contacts-selected-label]');
    const broadcastCount = document.querySelector('[data-contact-broadcast-count]');
    const broadcastSummary = document.querySelector('[data-contact-broadcast-summary]');
    const drawer = document.getElementById('contact-detail-drawer');
    const drawerContent = document.querySelector('[data-contact-drawer-content]');

    const selectedIds = () => contactChecks.filter((input) => input.checked).map((input) => input.value);

    const updateSelection = () => {
        const count = selectedIds().length;
        if (bulkBar) bulkBar.hidden = count === 0;
        if (selectedCount) selectedCount.textContent = String(count);
        if (selectedLabel) selectedLabel.textContent = GrupizoI18n.t(count === 1 ? 'contacts.bulk.selected.one' : 'contacts.bulk.selected.other');
        if (broadcastCount) broadcastCount.textContent = String(count);
        if (broadcastSummary) broadcastSummary.textContent = GrupizoI18n.t(count === 1 ? 'contacts.broadcast.recipients.one' : 'contacts.broadcast.recipients.other');
        if (selectAll) {
            selectAll.checked = contactChecks.length > 0 && count === contactChecks.length;
            selectAll.indeterminate = count > 0 && count < contactChecks.length;
        }
    };

    const populateSelectedInputs = (dialog) => {
        const ids = selectedIds();
        dialog.querySelectorAll('[data-contact-selected-inputs]').forEach((container) => {
            container.replaceChildren(...ids.map((id) => {
                const input = document.createElement('input');
                input.type = 'hidden';
                input.name = 'contact_ids[]';
                input.value = id;
                return input;
            }));
        });
    };

    const syncTagDialogValidation = (dialog) => {
        if (!(dialog instanceof HTMLDialogElement) || dialog.id !== 'contact-tag-dialog') return;
        const action = dialog.querySelector('[data-contact-tag-action]');
        const tagSelect = dialog.querySelector('[data-contact-tag-select]');
        const newTagInput = dialog.querySelector('[data-contact-tag-new]');
        if (!(tagSelect instanceof HTMLSelectElement)) return;
        const remove = action?.value === 'bulk_remove_tag';
        tagSelect.required = remove;
        if (remove) {
            tagSelect.setCustomValidity('');
            return;
        }
        const hasExistingTag = tagSelect.value !== '';
        const hasNewTag = newTagInput instanceof HTMLInputElement && newTagInput.value.trim() !== '';
        tagSelect.setCustomValidity(hasExistingTag || hasNewTag ? '' : GrupizoI18n.t('contacts.errors.select_tag'));
    };

    const openDialog = (dialog, trigger = null) => {
        if (!(dialog instanceof HTMLDialogElement)) return;
        populateSelectedInputs(dialog);
        if (dialog.id === 'contact-tag-dialog') {
            const remove = trigger?.dataset.tagMode === 'remove';
            const action = dialog.querySelector('[data-contact-tag-action]');
            const title = dialog.querySelector('[data-contact-tag-title]');
            const create = dialog.querySelector('[data-contact-create-tag]');
            const tagSelect = dialog.querySelector('[data-contact-tag-select]');
            const newTagInput = dialog.querySelector('[data-contact-tag-new]');
            const submit = dialog.querySelector('[data-contact-tag-submit]');
            if (action) action.value = remove ? 'bulk_remove_tag' : 'bulk_add_tag';
            if (title) title.textContent = remove ? GrupizoI18n.t('contacts.bulk.remove_tag') : GrupizoI18n.t('contacts.bulk.add_tag');
            if (create) create.hidden = remove;
            if (tagSelect instanceof HTMLSelectElement) tagSelect.value = '';
            if (newTagInput instanceof HTMLInputElement) {
                newTagInput.value = '';
                newTagInput.disabled = remove;
            }
            if (submit instanceof HTMLButtonElement) {
                submit.textContent = remove ? GrupizoI18n.t('contacts.bulk.remove_tag') : GrupizoI18n.t('contacts.bulk.apply_tag');
                const busyLabel = remove ? submit.dataset.removeBusyLabel : submit.dataset.addBusyLabel;
                if (busyLabel) submit.dataset.busyLabel = busyLabel;
            }
            syncTagDialogValidation(dialog);
        }
        dialog.showModal();
    };

    document.addEventListener('click', (event) => {
        const open = event.target.closest('[data-contacts-dialog-open]');
        if (open) {
            const dialog = document.getElementById(open.dataset.contactsDialogOpen || '');
            if (selectedIds().length === 0 && dialog?.querySelector('[data-contact-selected-inputs]')) return;
            openDialog(dialog, open);
            return;
        }
        const close = event.target.closest('[data-contacts-dialog-close]');
        if (close) close.closest('dialog')?.close();
    });

    document.querySelectorAll('dialog').forEach((dialog) => {
        dialog.addEventListener('click', (event) => {
            if (event.target === dialog) dialog.close();
        });
    });

    selectAll?.addEventListener('change', () => {
        contactChecks.forEach((input) => { input.checked = selectAll.checked; });
        updateSelection();
    });
    contactChecks.forEach((input) => input.addEventListener('change', updateSelection));
    updateSelection();

    const appendList = (parent, title, values, emptyText) => {
        const section = document.createElement('section');
        const heading = document.createElement('h3');
        heading.textContent = title;
        section.append(heading);
        const list = document.createElement('div');
        list.className = 'contact-drawer-list';
        if (!Array.isArray(values) || values.length === 0) {
            const empty = document.createElement('span');
            empty.textContent = emptyText;
            list.append(empty);
        } else {
            values.forEach((value) => {
                const item = document.createElement('span');
                item.textContent = String(value.name || GrupizoI18n.t('contacts.detail.unidentified'));
                list.append(item);
            });
        }
        section.append(list);
        parent.append(section);
    };

    const renderDrawer = (contact) => {
        const fragment = document.createDocumentFragment();
        const header = document.createElement('header');
        const avatar = document.createElement('span');
        avatar.className = 'contact-drawer-avatar';
        avatar.textContent = String(contact.name || '?').trim().charAt(0).toUpperCase() || '?';
        const copy = document.createElement('div');
        const kicker = document.createElement('small');
        kicker.textContent = GrupizoI18n.t('contacts.detail.saved_contact');
        const name = document.createElement('h2');
        name.textContent = contact.name || GrupizoI18n.t('contacts.list.unnamed');
        const phone = document.createElement('p');
        phone.textContent = contact.phone || '';
        copy.append(kicker, name, phone);
        header.append(avatar, copy);
        fragment.append(header);
        appendList(fragment, GrupizoI18n.t('contacts.list.tags'), contact.tags, GrupizoI18n.t('contacts.list.no_tags'));
        appendList(fragment, GrupizoI18n.t('contacts.detail.campaigns'), contact.campaigns, GrupizoI18n.t('contacts.detail.no_campaign'));
        appendList(fragment, GrupizoI18n.t('contacts.detail.communities'), contact.communities, GrupizoI18n.t('contacts.detail.no_community'));
        const actions = document.createElement('div');
        actions.className = 'contact-drawer-actions';
        const editButton = document.createElement('button');
        editButton.type = 'button';
        editButton.textContent = GrupizoI18n.t('contacts.name.edit');
        const tagButton = document.createElement('button');
        tagButton.type = 'button';
        tagButton.textContent = GrupizoI18n.t('contacts.bulk.add_tag');
        const deleteButton = document.createElement('button');
        deleteButton.type = 'button';
        deleteButton.className = 'is-danger';
        deleteButton.textContent = GrupizoI18n.t('contacts.detail.delete_contact');
        const selectContact = () => {
            contactChecks.forEach((input) => { input.checked = input.value === String(contact.id); });
            updateSelection();
            drawer.close();
        };
        editButton.addEventListener('click', () => {
            const dialog = document.getElementById('contact-name-dialog');
            const idInput = dialog?.querySelector('[data-contact-name-id]');
            const nameInput = dialog?.querySelector('[data-contact-name-input]');
            if (!(dialog instanceof HTMLDialogElement) || !(idInput instanceof HTMLInputElement) || !(nameInput instanceof HTMLInputElement)) return;
            idInput.value = String(contact.id);
            nameInput.value = String(contact.name || '');
            drawer.close();
            dialog.showModal();
            nameInput.focus();
        });
        tagButton.addEventListener('click', () => {
            selectContact();
            openDialog(document.getElementById('contact-tag-dialog'), { dataset: { tagMode: 'add' } });
        });
        deleteButton.addEventListener('click', () => {
            selectContact();
            openDialog(document.getElementById('contact-delete-dialog'));
        });
        actions.append(editButton, tagButton, deleteButton);
        fragment.append(actions);
        const meta = document.createElement('footer');
        const date = new Date(String(contact.created_at || '').replace(' ', 'T') + 'Z');
        meta.textContent = Number.isNaN(date.getTime()) ? '' : GrupizoI18n.t('contacts.detail.saved_at', { date: date.toLocaleString(document.documentElement.lang || 'pt-BR') });
        fragment.append(meta);
        drawerContent.replaceChildren(fragment);
    };

    document.querySelectorAll('[data-contact-details]').forEach((button) => {
        button.addEventListener('click', async () => {
            if (!drawer || !drawerContent) return;
            const finishLoading = GrupizoFeedback.skeleton(drawerContent, { rows: 4, label: GrupizoI18n.t('contacts.detail.loading') });
            drawer.showModal();
            try {
                const payload = await GrupizoFeedback.json(`${drawer?.dataset.contactDetailsUrl || '/contacts/details'}?contact=${encodeURIComponent(button.dataset.contactId || '')}`);
                if (!payload?.contact) throw new GrupizoFeedback.RequestError('http', { status: 404 });
                finishLoading();
                renderDrawer(payload.contact);
            } catch (error) {
                finishLoading();
                // Falha de rede ou prazo esgotado ganham a mensagem própria; o resto mantém o texto da tela.
                const generic = !(error instanceof GrupizoFeedback.RequestError) || error.kind === 'http';
                drawerContent.textContent = generic ? GrupizoI18n.t('contacts.errors.load_contact') : GrupizoFeedback.messageFor(error);
            }
        });
    });

    const tagDialog = document.getElementById('contact-tag-dialog');
    if (tagDialog instanceof HTMLDialogElement) {
        tagDialog.querySelector('[data-contact-tag-select]')?.addEventListener('change', () => syncTagDialogValidation(tagDialog));
        tagDialog.querySelector('[data-contact-tag-new]')?.addEventListener('input', () => syncTagDialogValidation(tagDialog));
    }

    document.querySelectorAll('[data-contact-bulk-action-form]').forEach((form) => {
        // O estado de envio (anel no botão e trava de clique duplo) vem do feedback global.
        form.addEventListener('submit', (event) => {
            const dialog = form.closest('dialog');
            syncTagDialogValidation(dialog);
            if (!form.reportValidity()) {
                event.preventDefault();
                event.stopImmediatePropagation();
                return;
            }
            populateSelectedInputs(dialog);
        });
    });
})();
