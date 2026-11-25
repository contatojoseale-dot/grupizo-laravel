// Broadcast history: list (same layout as polls), "..." actions, detail with the WhatsApp phone, delete for everyone.
(() => {
  const dialog = document.querySelector('#campaign-broadcasts-dialog');
  if (!(dialog instanceof HTMLDialogElement) || !dialog.dataset.broadcastsUrl) return;
  const $ = (selector) => dialog.querySelector(selector);
  const listView = $('[data-broadcasts-list-view]');
  const detailView = $('[data-broadcast-detail-view]');
  const list = $('[data-broadcasts-list]');
  const state = $('[data-broadcasts-state]');
  const summary = $('[data-broadcasts-summary]');
  const pagination = $('[data-broadcasts-pagination]');
  const detailState = $('[data-broadcast-detail-state]');
  const detailBody = $('.campaign-broadcast-detail-body');
  const detailMeta = $('[data-broadcast-detail-meta]');
  const detailNote = $('[data-broadcast-detail-note]');
  const detailAudio = $('[data-broadcast-detail-audio]');
  const detailTargets = $('[data-broadcast-detail-targets]');
  const revokeButton = $('[data-broadcast-revoke]');
  const retryButton = $('[data-broadcast-retry]');
  const phoneText = $('[data-broadcast-detail-text]');
  const phoneImage = $('[data-broadcast-detail-image]');
  const phoneVoice = $('[data-broadcast-detail-voice]');
  const phoneTime = $('[data-broadcast-detail-time]');
  const confirmDialog = document.querySelector('#campaign-broadcast-revoke-dialog');
  const confirmButton = confirmDialog?.querySelector('[data-broadcast-revoke-confirm]');
  const retryDialog = document.querySelector('#campaign-broadcast-retry-dialog');
  const retryConfirm = retryDialog?.querySelector('[data-broadcast-retry-confirm]');
  const data = dialog.dataset;
  const text = (key, values = {}) => Object.entries(values).reduce((out, [name, value]) => out.replace(`:${name}`, String(value)), data[key] || '');
  const t = (key, fallback) => (window.GrupizoI18n ? window.GrupizoI18n.t(key) : '') || fallback;
  const statusLabel = {
    scheduled: t('campaigns.status.scheduled', 'Agendado'),
    retrying: t('campaigns.detail.interaction.tentando_novamente', 'Tentando novamente'),
    sending: t('campaigns.detail.interaction.sending', 'Enviando'),
    completed: t('campaigns.status.completed', 'Concluído'),
    partially_sent: t('campaigns.detail.interaction.envio_parcial', 'Envio parcial'),
    unconfirmed: t('campaigns.detail.interaction.aguardando_confirmacao', 'Aguardando confirmação'),
    failed: t('campaigns.detail.interaction.com_falha', 'Com falha'),
  };
  const targetLabel = (status) => ({ sent: text('broadcastTargetSent'), failed: text('broadcastTargetFailed'), revoked: text('broadcastTargetRevoked'),
    unconfirmed: text('broadcastTargetUnconfirmed'), unknown: text('broadcastTargetUnconfirmed') }[status] || text('broadcastTargetPending'));
  const targetTone = (status) => ({ sent: 'completed', failed: 'failed', revoked: 'revoked', unconfirmed: 'unconfirmed', unknown: 'unconfirmed' }[status] || 'scheduled');
  const parseDate = (value) => { const parsed = value ? new Date(String(value).replace(' ', 'T')) : null; return parsed && !Number.isNaN(parsed.getTime()) ? parsed : null; };
  const formatDate = (value) => { const parsed = parseDate(value); return parsed ? new Intl.DateTimeFormat(document.documentElement.lang || 'pt-BR', { day: '2-digit', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' }).format(parsed).replace('.', '') : ''; };
  const formatTime = (value) => { const parsed = parseDate(value); return parsed ? new Intl.DateTimeFormat(document.documentElement.lang || 'pt-BR', { hour: '2-digit', minute: '2-digit' }).format(parsed) : '--:--'; };
  const element = (tag, className, content) => { const node = document.createElement(tag); if (className) node.className = className; if (content !== undefined) node.textContent = content; return node; };
  // WhatsApp markup (*bold*, _italic_, ~strike~, ```mono```) rendered with DOM nodes, never innerHTML.
  const renderWhatsAppText = (target, value) => {
    target.replaceChildren();
    const pattern = /```([\s\S]+?)```|\*([^*\n]+)\*|_([^_\n]+)_|~([^~\n]+)~/g;
    let last = 0;
    for (const match of value.matchAll(pattern)) {
      if (match.index > last) target.append(document.createTextNode(value.slice(last, match.index)));
      const [tag, inner] = match[1] !== undefined ? ['code', match[1]] : match[2] !== undefined ? ['strong', match[2]] : match[3] !== undefined ? ['em', match[3]] : ['s', match[4]];
      target.append(element(tag, '', inner));
      last = match.index + match[0].length;
    }
    if (last < value.length) target.append(document.createTextNode(value.slice(last)));
  };
  let sequence = 0;
  let currentPage = 1;
  let current = null;

  const showList = () => { listView.hidden = false; detailView.hidden = true; };
  const closeMenus = () => dialog.querySelectorAll('.campaign-broadcast-menu').forEach((menu) => { menu.hidden = true; menu.classList.remove('is-up'); menu.closest('.campaign-broadcasts-item')?.classList.remove('has-open-menu'); menu.previousElementSibling?.setAttribute('aria-expanded', 'false'); });

  const renderPagination = (page) => {
    pagination.replaceChildren();
    pagination.hidden = Number(page.pages || 1) <= 1;
    if (pagination.hidden) return;
    const button = (label, target, disabled, className = '') => { const node = element('button', className, label); node.type = 'button'; node.disabled = disabled; node.addEventListener('click', () => load(target)); return node; };
    const indicator = element('button', 'campaign-polls-page is-current', `${page.page}/${page.pages}`);
    indicator.type = 'button';
    indicator.setAttribute('aria-current', 'page');
    pagination.append(button(text('previous'), page.page - 1, page.page <= 1), indicator, button(text('next'), page.page + 1, page.page >= page.pages));
  };

  const renderList = (page) => {
    summary.textContent = text(Number(page.total) === 1 ? 'summaryOne' : 'summaryOther', { count: Number(page.total) || 0 });
    if (!Array.isArray(page.items) || page.items.length === 0) { state.hidden = false; state.textContent = text('empty'); return; }
    state.hidden = true;
    page.items.forEach((broadcast) => {
      const item = element('div', `campaign-polls-item campaign-broadcasts-item${broadcast.revoked ? ' is-revoked' : ''}`);
      item.tabIndex = 0;
      item.setAttribute('role', 'button');
      const open = () => showDetail(broadcast.id);
      item.addEventListener('click', (event) => { if (!event.target.closest('.campaign-broadcast-menu-button, .campaign-broadcast-menu')) open(); });
      item.addEventListener('keydown', (event) => { if ((event.key === 'Enter' || event.key === ' ') && event.target === item) { event.preventDefault(); open(); } });
      const status = broadcast.revoked
        ? element('span', 'campaign-polls-status is-revoked', text('broadcastRevoked'))
        : element('span', `campaign-polls-status is-${broadcast.status}`, statusLabel[broadcast.status] || broadcast.status);
      const copy = element('span', 'campaign-polls-item-copy');
      const message = String(broadcast.message_text || '').trim();
      const type = broadcast.content_type.charAt(0).toUpperCase() + broadcast.content_type.slice(1);
      copy.append(element('strong', '', message !== '' ? message : text('untitled')),
        element('small', '', [text(`type${type}`), formatDate(broadcast.scheduled_for || broadcast.created_at)].filter(Boolean).join(' · ')));
      const metric = element('span', 'campaign-polls-item-metric');
      metric.append(element('strong', '', `${broadcast.sent_target_count}/${broadcast.target_count}`), element('small', '', text('sent')));
      const menuButton = element('button', 'campaign-broadcast-menu-button', '⋯');
      menuButton.type = 'button';
      menuButton.setAttribute('aria-label', text('broadcastActions'));
      menuButton.setAttribute('aria-haspopup', 'menu');
      menuButton.setAttribute('aria-expanded', 'false');
      const menu = element('div', 'campaign-broadcast-menu');
      menu.setAttribute('role', 'menu');
      menu.hidden = true;
      const view = element('button', '', text('broadcastView'));
      view.type = 'button';
      view.setAttribute('role', 'menuitem');
      view.addEventListener('click', () => { closeMenus(); open(); });
      const remove = element('button', 'is-danger', text('broadcastRevoke'));
      remove.type = 'button';
      remove.setAttribute('role', 'menuitem');
      remove.disabled = broadcast.revoked;
      remove.addEventListener('click', async () => { closeMenus(); await showDetail(broadcast.id); actions.revoke(broadcast.id, afterRevoke); });
      const retry = element('button', '', text('broadcastRetry'));
      retry.type = 'button';
      retry.setAttribute('role', 'menuitem');
      retry.addEventListener('click', () => { closeMenus(); actions.retry(broadcast.id); });
      menu.append(view, ...(broadcast.can_retry ? [retry] : []), remove);
      menuButton.addEventListener('click', (event) => {
        event.stopPropagation();
        const willOpen = menu.hidden;
        closeMenus();
        menu.hidden = !willOpen;
        menuButton.setAttribute('aria-expanded', String(willOpen));
        if (willOpen) {
          item.classList.add('has-open-menu');
          // Near the bottom of the scrolling shell the menu opens upward instead of being clipped.
          const shell = dialog.querySelector('.campaign-polls-shell');
          const limit = shell ? shell.getBoundingClientRect().bottom : window.innerHeight;
          if (menu.getBoundingClientRect().bottom > limit - 8) menu.classList.add('is-up');
        }
      });
      item.append(status, copy, metric, menuButton, menu);
      list.append(item);
    });
    renderPagination(page);
  };

  const load = async (page = 1) => {
    const request = ++sequence;
    currentPage = page;
    showList();
    state.hidden = true;
    pagination.hidden = true;
    const finishLoading = GrupizoFeedback.skeleton(list, { rows: 4, label: text('loading') });
    try {
      const separator = data.broadcastsUrl.includes('?') ? '&' : '?';
      const result = await GrupizoFeedback.json(`${data.broadcastsUrl}${separator}page=${encodeURIComponent(page)}`, { cache: 'no-store' });
      if (request !== sequence) return;
      finishLoading();
      renderList(result);
    } catch (error) {
      if (request !== sequence) return;
      finishLoading();
      list.replaceChildren();
      state.hidden = false;
      state.textContent = error instanceof GrupizoFeedback.RequestError && error.kind !== 'http' ? GrupizoFeedback.messageFor(error) : text('error');
    }
  };

  const renderDetail = (broadcast) => {
    current = broadcast;
    detailMeta.replaceChildren(
      broadcast.revoked ? element('span', 'campaign-polls-status is-revoked', text('broadcastRevoked')) : element('span', `campaign-polls-status is-${broadcast.status}`, statusLabel[broadcast.status] || broadcast.status),
      element('strong', '', formatDate(broadcast.sent_at)),
    );
    renderWhatsAppText(phoneText, String(broadcast.message_text || ''));
    phoneTime.textContent = formatTime(broadcast.sent_at);
    phoneImage.hidden = !broadcast.image_url;
    if (broadcast.image_url) phoneImage.src = broadcast.image_url; else phoneImage.removeAttribute('src');
    phoneVoice.hidden = !broadcast.audio_url;
    detailAudio.hidden = !broadcast.audio_url;
    if (broadcast.audio_url) { detailAudio.src = broadcast.audio_url; detailAudio.setAttribute('aria-label', text('broadcastAudioLabel')); } else detailAudio.removeAttribute('src');
    detailTargets.replaceChildren(...broadcast.targets.map((target) => {
      const row = element('li');
      row.append(element('span', '', target.name || '—'), element('em', `campaign-polls-status is-${targetTone(target.status)}`, targetLabel(target.status)));
      return row;
    }));
    revokeButton.hidden = !broadcast.can_revoke;
    retryButton.hidden = !broadcast.can_retry;
    detailNote.hidden = broadcast.can_revoke || broadcast.revoked;
    detailNote.textContent = text('broadcastRevokeUnavailable');
  };

  const showDetail = async (id) => {
    listView.hidden = true;
    detailView.hidden = false;
    detailBody.hidden = true;
    detailState.hidden = false;
    const finishLoading = GrupizoFeedback.skeleton(detailState, { rows: 3, label: text('broadcastLoadingDetail') });
    try {
      renderDetail(await detailOf(id));
      finishLoading();
      detailBody.hidden = false;
      detailState.hidden = true;
    } catch (error) {
      finishLoading();
      detailState.textContent = error instanceof GrupizoFeedback.RequestError && error.kind !== 'http' ? GrupizoFeedback.messageFor(error) : text('error');
    }
  };

  // Shared with the polls dialog (polls are broadcasts with options): delete for everyone, resend the failed ones.
  let pending = null;
  const detailOf = (id) => GrupizoFeedback.json(`${data.detailUrl}&broadcast=${encodeURIComponent(id)}`, { cache: 'no-store' });
  const post = async (id, action) => {
    const body = new FormData();
    body.append('action', action);
    body.append('csrf_token', data.csrf || '');
    // fetch direto, sem o prazo de GrupizoFeedback.request: abortar apagar-para-todos ou reenvio no meio deixaria a
    // ação talvez já aplicada no WhatsApp marcada como falha. A espera aparece pelo botão ocupado (GrupizoFeedback.busy).
    const response = await fetch(`${data.detailUrl}&broadcast=${encodeURIComponent(id)}`, { method: 'POST', body, headers: { Accept: 'application/json' } });
    const result = await response.json().catch(() => ({}));
    if (typeof result.csrf_token === 'string') data.csrf = result.csrf_token;
    return { ok: response.ok, result };
  };
  const actions = {
    async revoke(id, done) {
      let detail;
      try { detail = await detailOf(id); } catch (_) { done?.({ message: text('broadcastRevokeFailed') }); return; }
      if (!detail.can_revoke) { done?.({ message: text(detail.is_poll ? 'pollRevokeUnavailable' : 'broadcastRevokeUnavailable') }); return; }
      pending = { id, done };
      confirmDialog.querySelector('[data-revoke-title]').textContent = text(detail.is_poll ? 'pollRevokeTitle' : 'broadcastRevokeTitle');
      confirmDialog.querySelector('[data-revoke-text]').textContent = text(detail.is_poll ? 'pollRevokeText' : 'broadcastRevokeText');
      confirmDialog.showModal();
    },
    async retry(id, done) {
      let detail;
      try { detail = await detailOf(id); } catch (_) { done?.({ message: text('broadcastRetryFailed') }); return; }
      if (!detail.can_retry) { done?.({ message: text('broadcastRetryUnavailable') }); return; }
      pending = { id, done };
      retryDialog.querySelector('[data-retry-text]').textContent = text('broadcastRetryText', { count: detail.retryable_count });
      retryDialog.showModal();
    },
  };
  window.GrupizoBroadcastActions = { ...actions, detail: detailOf, text };

  confirmButton?.addEventListener('click', async () => {
    if (!pending) return;
    const { id, done } = pending;
    try {
      const { ok, result } = await GrupizoFeedback.busy(confirmButton, () => post(id, 'revoke'));
      confirmDialog.close();
      if (!ok) { done?.({ message: result.message || text('broadcastRevokeFailed') }); return; }
      done?.({ refresh: true, message: Number(result.failed) > 0
        ? text('broadcastRevokePartial', { ok: result.revoked, failed: result.failed })
        : text('broadcastRevokeDone', { count: result.revoked }) });
    } catch (_) {
      confirmDialog.close();
      done?.({ message: text('broadcastRevokeFailed') });
    } finally {
      pending = null;
    }
  });

  retryConfirm?.addEventListener('click', async () => {
    if (!pending) return;
    const { id, done } = pending;
    try {
      const { result } = await GrupizoFeedback.busy(retryConfirm, async () => {
        const response = await post(id, 'retry');
        // The progress modal follows the resend; the button stays busy until the reloaded page replaces it.
        if (response.ok) { window.location.reload(); await new Promise(() => {}); }
        return response;
      });
      retryDialog.close();
      done?.({ message: result.message || text('broadcastRetryFailed') });
    } catch (_) {
      retryDialog.close();
      done?.({ message: text('broadcastRetryFailed') });
    } finally {
      pending = null;
    }
  });

  const showNote = (message) => { detailNote.hidden = false; detailNote.textContent = message; };
  const afterRevoke = async (outcome) => {
    if (outcome.refresh && current) await showDetail(current.id);
    showNote(outcome.message);
  };
  const askRevoke = () => { if (current) actions.revoke(current.id, afterRevoke); };
  retryButton?.addEventListener('click', () => { if (current) actions.retry(current.id, (outcome) => showNote(outcome.message)); });

  revokeButton?.addEventListener('click', askRevoke);
  $('[data-broadcast-back]')?.addEventListener('click', () => load(currentPage));
  dialog.addEventListener('click', (event) => { if (!event.target.closest('.campaign-broadcast-menu-button, .campaign-broadcast-menu')) closeMenus(); });
  dialog.addEventListener('close', () => { detailAudio.pause(); closeMenus(); });
  document.querySelectorAll('[data-dialog-open="campaign-broadcasts-dialog"]').forEach((button) => button.addEventListener('click', () => load(1)));
  // "Novo disparo" keeps data-dialog-open="campaign-broadcast-dialog", so the composer opens already reset.
  $('[data-broadcast-create]')?.addEventListener('click', () => dialog.close());
})();
