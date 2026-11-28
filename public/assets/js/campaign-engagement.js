// Página de engajamento da campanha: ranking por participante, filtros no endereço, exportação e aplicação de tag.
const uiLocale = () => document.documentElement.lang || 'pt-BR';
const campaignLoadErrorMessage = (error, fallbackKey) => (
  error instanceof GrupizoFeedback.RequestError && error.kind !== 'http' ? GrupizoFeedback.messageFor(error) : GrupizoI18n.t(fallbackKey)
);

const engagementRoot = document.querySelector('[data-campaign-engagement]');
if (engagementRoot instanceof HTMLElement) {
  const rows = engagementRoot.querySelector('[data-engagement-rows]');
  const state = engagementRoot.querySelector('[data-engagement-state]');
  const summary = engagementRoot.querySelector('[data-engagement-summary]');
  const pagination = engagementRoot.querySelector('[data-engagement-pagination]');
  const communityFilter = engagementRoot.querySelector('[data-engagement-community]');
  const classificationFilter = engagementRoot.querySelector('[data-engagement-classification]');
  const selectAll = engagementRoot.querySelector('[data-engagement-select-all]');
  const selectionCount = engagementRoot.querySelector('[data-engagement-selection-count]');
  const tagSelect = engagementRoot.querySelector('[data-engagement-tag]');
  const tagButton = engagementRoot.querySelector('[data-engagement-apply-tag]');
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
    const enabled = [...engagementRoot.querySelectorAll('[data-engagement-member]:not(:disabled)')];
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
    engagementRoot.querySelectorAll('[data-engagement-export]').forEach((link) => {
      if (!(link instanceof HTMLAnchorElement)) return;
      const params = new URLSearchParams({ format: link.dataset.engagementExport || 'csv' });
      if (current.community) params.set('community', current.community);
      if (current.classification) params.set('classification', current.classification);
      link.href = `${engagementRoot.dataset.engagementExportUrl}&${params}`;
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

  // Os filtros ficam no endereço para que a visão possa ser recarregada ou compartilhada com a equipe.
  const address = new URL(window.location.href);
  const initialAddress = {
    community: address.searchParams.get('community') || '',
    classification: address.searchParams.get('classification') || '',
    page: Math.max(1, Number.parseInt(address.searchParams.get('page') || '1', 10) || 1),
  };
  const syncAddress = (current, page) => {
    const next = new URL(window.location.href);
    ['community', 'classification', 'page'].forEach((key) => next.searchParams.delete(key));
    if (current.community) next.searchParams.set('community', current.community);
    if (current.classification) next.searchParams.set('classification', current.classification);
    if (page > 1) next.searchParams.set('page', String(page));
    window.history.replaceState(window.history.state, '', next);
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
    syncAddress(current, page);
    try {
      const data = await GrupizoFeedback.json(`${engagementRoot.dataset.engagementUrl}&${params}`);
      if (sequence !== requestSequence) return;
      finishLoading();
      if (!communitiesLoaded && communityFilter instanceof HTMLSelectElement) {
        data.communities.forEach((community) => communityFilter.add(new Option(community.community_name, String(community.id))));
        communitiesLoaded = true;
        if (initialAddress.community && communityFilter.value !== initialAddress.community && [...communityFilter.options].some((option) => option.value === initialAddress.community)) {
          communityFilter.value = initialAddress.community;
          load(initialAddress.page);
          return;
        }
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

  communityFilter?.addEventListener('change', () => load(1));
  classificationFilter?.addEventListener('change', () => load(1));
  tagSelect?.addEventListener('change', updateSelection);
  selectAll?.addEventListener('change', () => {
    engagementRoot.querySelectorAll('[data-engagement-member]:not(:disabled)').forEach((input) => {
      input.checked = selectAll.checked;
      selectAll.checked ? selected.add(Number(input.value)) : selected.delete(Number(input.value));
    });
    updateSelection();
  });
  tagButton?.addEventListener('click', async () => {
    if (!(tagButton instanceof HTMLButtonElement) || !(tagSelect instanceof HTMLSelectElement) || selected.size === 0 || tagSelect.value === '') return;
    try {
      const result = await GrupizoFeedback.busy(tagButton, () => GrupizoFeedback.json(engagementRoot.dataset.engagementUrl, {
        method: 'POST',
        json: { csrf_token: engagementRoot.dataset.engagementCsrf, tag_id: Number(tagSelect.value), member_ids: [...selected] },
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

  if (classificationFilter instanceof HTMLSelectElement && [...classificationFilter.options].some((option) => option.value === initialAddress.classification)) {
    classificationFilter.value = initialAddress.classification;
  }
  load(initialAddress.community ? 1 : initialAddress.page);
}
