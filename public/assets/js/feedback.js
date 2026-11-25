// Feedback visual global da Grupizo. Um módulo para toda operação que espera o servidor:
//   GrupizoFeedback.request / json  fetch com prazo, CSRF e erros classificados (timeout, rede, HTTP)
//   GrupizoFeedback.busy            botão ocupado enquanto uma promessa roda, sem clique duplo
//   GrupizoFeedback.skeleton        linhas com shimmer no lugar do conteúdo que está chegando
//   GrupizoFeedback.progress        barra determinada (valor real) ou indeterminada (null)
//   GrupizoFeedback.notifyError     toast com a mensagem certa para o erro
// Além disso, sem configuração: formulários que recarregam a página, uploads com porcentagem real, faixa de
// navegação e aviso de conexão perdida. CSS e tokens: components/feedback.css. Guia: docs/feedback-visual.md.
(() => {
  'use strict';

  const INDICATOR_DELAY_MS = 200;
  const DEFAULT_TIMEOUT_MS = 20000;
  const UPLOAD_HEADER = 'X-Grupizo-Upload';

  const t = (key, parameters = {}) => (window.GrupizoI18n ? window.GrupizoI18n.t(key, parameters) : key);
  const reducedMotion = () => window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  const toast = (type, message, options = {}) => window.GrupizoToast?.show(type, message, options);
  const csrfToken = () => document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';

  /** Erro de requisição com o motivo já classificado para a interface. */
  class RequestError extends Error {
    /**
     * @param {'timeout'|'network'|'aborted'|'http'} kind
     * @param {{status?: number, payload?: unknown}} [details]
     */
    constructor(kind, details = {}) {
      super(kind === 'http' ? `HTTP ${details.status}` : kind);
      this.name = 'RequestError';
      this.kind = kind;
      this.status = details.status ?? 0;
      this.payload = details.payload ?? null;
    }
  }

  /** Mensagem para a pessoa: diz o que aconteceu e o que fazer. */
  const messageFor = (error) => {
    if (!(error instanceof RequestError)) return t('common.feedback.failed');
    if (error.kind === 'timeout') return t('common.feedback.timeout');
    if (error.kind === 'network') return t(navigator.onLine === false ? 'common.feedback.offline' : 'common.feedback.network');
    const serverMessage = error.payload && typeof error.payload === 'object' && typeof error.payload.message === 'string' ? error.payload.message : '';
    switch (error.status) {
      case 401: case 419: return t('common.feedback.session_expired');
      case 403: return serverMessage || t('common.feedback.forbidden');
      case 404: return t('common.feedback.not_found');
      case 413: return t('common.feedback.too_large');
      case 429: return t('common.feedback.rate_limited');
      default:
        if (error.status >= 500) return t('common.feedback.server');
        return serverMessage || t('common.feedback.failed');
    }
  };

  const notifyError = (error) => {
    if (error instanceof RequestError && error.kind === 'aborted') return;
    toast('error', messageFor(error));
  };

  /**
   * fetch com prazo. Rejeita com RequestError em timeout, falha de rede ou resposta fora de 2xx (com o JSON do
   * servidor em error.payload, quando houver).
   * @param {string} url
   * @param {RequestInit & {timeout?: number, json?: unknown}} [options]
   * @returns {Promise<Response>}
   */
  const request = async (url, options = {}) => {
    const { timeout = DEFAULT_TIMEOUT_MS, json, signal, headers = {}, ...init } = options;
    const controller = new AbortController();
    let timedOut = false;
    const timer = window.setTimeout(() => { timedOut = true; controller.abort(); }, timeout);
    const forwardAbort = () => controller.abort();
    if (signal) {
      if (signal.aborted) controller.abort();
      else signal.addEventListener('abort', forwardAbort, { once: true });
    }
    const finalHeaders = new Headers(headers);
    if (!finalHeaders.has('Accept')) finalHeaders.set('Accept', 'application/json');
    const method = String(init.method || 'GET').toUpperCase();
    if (method !== 'GET' && method !== 'HEAD' && !finalHeaders.has('X-CSRF-TOKEN') && csrfToken()) finalHeaders.set('X-CSRF-TOKEN', csrfToken());
    if (json !== undefined) {
      finalHeaders.set('Content-Type', 'application/json');
      init.body = JSON.stringify(json);
    }

    let response;
    try {
      response = await fetch(url, { credentials: 'same-origin', ...init, method, headers: finalHeaders, signal: controller.signal });
    } catch (error) {
      if (timedOut) throw new RequestError('timeout');
      if (signal?.aborted) throw new RequestError('aborted');
      throw new RequestError('network');
    } finally {
      window.clearTimeout(timer);
      signal?.removeEventListener('abort', forwardAbort);
    }
    if (!response.ok) {
      const payload = await response.clone().json().catch(() => null);
      throw new RequestError('http', { status: response.status, payload });
    }
    return response;
  };

  /** request() que devolve o JSON da resposta (null em 204). */
  const json = async (url, options = {}) => {
    const response = await request(url, options);
    return response.status === 204 ? null : response.json();
  };

  // ---- Botão ocupado ---------------------------------------------------------------------------------------

  const indicators = new WeakMap();

  // Região única anunciada a leitores de tela: "Salvando…", "Enviando arquivo: 40%".
  let announcer = null;
  const announce = (message) => {
    if (!message) return;
    if (!announcer) {
      announcer = Object.assign(document.createElement('div'), { className: 'gz-visually-hidden' });
      announcer.setAttribute('aria-live', 'polite');
      document.body.append(announcer);
    }
    announcer.textContent = message;
  };

  /** Texto da ação em andamento: data-busy-label do botão; sem ele, o anel sozinho. */
  const busyLabelOf = (button) => {
    const label = (button.dataset.busyLabel || '').trim();
    const hasVisibleText = [...button.childNodes].some((node) => node.nodeType === Node.TEXT_NODE ? node.textContent.trim() !== '' : node instanceof HTMLElement && node.tagName !== 'svg' && node.textContent.trim() !== '');
    return label !== '' && hasVisibleText ? label : '';
  };

  const setIndicatorText = (indicator, text) => {
    let span = indicator.querySelector('.gz-busy-label');
    if (!text) { span?.remove(); return; }
    if (!span) { span = Object.assign(document.createElement('span'), { className: 'gz-busy-label' }); indicator.append(span); }
    span.textContent = text;
    // O botão não muda de tamanho: se o texto não cabe, fica só o anel (o texto continua anunciado).
    if (span.scrollWidth > span.clientWidth + 1) span.remove();
  };

  const showIndicator = (button) => {
    if (!button.isConnected || indicators.has(button)) return indicators.get(button);
    const style = getComputedStyle(button);
    button.style.setProperty('--busy-color', style.color);
    if (style.position === 'static') button.style.position = 'relative';
    // O texto some em vez de ser trocado: o botão mantém a largura e nada ao redor se desloca.
    if (!reducedMotion()) button.style.transition = 'color 120ms ease-out';
    button.style.color = 'transparent';
    const indicator = document.createElement('span');
    indicator.className = 'gz-busy-indicator';
    indicator.setAttribute('aria-hidden', 'true');
    button.append(indicator);
    button.setAttribute('data-busy', '');
    indicators.set(button, indicator);
    const label = busyLabelOf(button);
    setIndicatorText(indicator, label);
    announce(label);
    return indicator;
  };

  const clearIndicator = (button) => {
    indicators.get(button)?.remove();
    indicators.delete(button);
    for (const property of ['--busy-color', 'position', 'color', 'transition']) button.style.removeProperty(property);
    button.removeAttribute('data-busy');
  };

  const markBusy = (button) => {
    button.setAttribute('aria-busy', 'true');
    button.dataset.busyPending = 'true';
    window.setTimeout(() => { if (button.dataset.busyPending === 'true') showIndicator(button); }, INDICATOR_DELAY_MS);
  };

  const unmarkBusy = (button) => {
    delete button.dataset.busyPending;
    button.removeAttribute('aria-busy');
    clearIndicator(button);
  };

  const running = new WeakMap();

  /**
   * Mantém o botão ocupado enquanto a tarefa roda. Chamadas repetidas durante a espera devolvem a mesma promessa,
   * então um clique duplo não dispara a ação duas vezes.
   * @template T
   * @param {HTMLElement} button
   * @param {Promise<T>|(() => Promise<T>)} task
   * @returns {Promise<T>}
   */
  const busy = (button, task) => {
    if (running.has(button)) return running.get(button);
    markBusy(button);
    const promise = Promise.resolve()
      .then(() => (typeof task === 'function' ? task() : task))
      .finally(() => { running.delete(button); unmarkBusy(button); });
    running.set(button, promise);
    return promise;
  };

  // ---- Barra de progresso e skeleton ---------------------------------------------------------------------------

  /**
   * @param {HTMLElement} element .gz-progress com role="progressbar"
   * @param {number|null} value fração de 0 a 1 vinda de dados reais; null quando não há como medir
   */
  const progress = (element, value) => {
    const indeterminate = value === null || !Number.isFinite(value);
    const ring = element.querySelector(':scope > svg .gz-circular__value');
    const center = element.querySelector(':scope > strong');
    element.classList.toggle('is-indeterminate', indeterminate);
    if (indeterminate) {
      element.removeAttribute('aria-valuenow');
      element.style.removeProperty('--progress');
      // Arco fixo de 28% girando: forma de "carregando", não um valor.
      ring?.setAttribute('stroke-dashoffset', '72');
      if (center) center.hidden = true;
      return;
    }
    const ratio = Math.min(1, Math.max(0, value));
    const percent = Math.round(ratio * 100);
    element.style.setProperty('--progress', String(ratio));
    ring?.setAttribute('stroke-dashoffset', String(100 - ratio * 100));
    if (center) { center.hidden = false; center.textContent = `${percent}%`; }
    element.setAttribute('aria-valuemin', '0');
    element.setAttribute('aria-valuemax', '100');
    element.setAttribute('aria-valuenow', String(percent));
  };

  const createProgress = (label) => {
    const element = document.createElement('span');
    element.className = 'gz-progress is-indeterminate';
    element.setAttribute('role', 'progressbar');
    if (label) element.setAttribute('aria-label', label);
    const bar = document.createElement('span');
    bar.className = 'gz-progress__bar';
    element.append(bar);
    return element;
  };

  // Em tabelas o skeleton são linhas com uma célula por coluna; o estado ocupado fica na tabela.
  const tableSkeleton = (body, rows) => {
    const table = body.closest('table');
    const columns = Math.max(1, table?.tHead?.rows[0]?.cells.length ?? 1);
    const skeletonRows = [];
    for (let index = 0; index < rows; index += 1) {
      const row = document.createElement('tr');
      row.className = 'gz-skeleton-tr';
      row.setAttribute('aria-hidden', 'true');
      for (let column = 0; column < columns; column += 1) {
        const cell = document.createElement('td');
        cell.append(Object.assign(document.createElement('span'), { className: 'gz-skeleton' }));
        row.append(cell);
      }
      skeletonRows.push(row);
    }
    table?.setAttribute('aria-busy', 'true');
    body.replaceChildren(...skeletonRows);
    return () => {
      skeletonRows.forEach((row) => row.remove());
      table?.removeAttribute('aria-busy');
    };
  };

  /**
   * Põe linhas com shimmer no lugar do conteúdo enquanto ele carrega. Devolve a função que tira o skeleton.
   * @param {HTMLElement} container
   * @param {{rows?: number, label?: string}} [options]
   * @returns {() => void}
   */
  const skeleton = (container, options = {}) => {
    const rows = Math.max(1, options.rows ?? 3);
    if (container instanceof HTMLTableSectionElement) return tableSkeleton(container, rows);
    // Num contêiner em grid, as linhas entram direto nas colunas dele: o skeleton fica com a forma da lista final.
    const inGrid = getComputedStyle(container).display.includes('grid');
    const list = document.createElement(inGrid ? 'div' : 'ul');
    list.className = inGrid ? 'gz-skeleton-grid' : 'gz-skeleton-list';
    list.setAttribute('aria-hidden', 'true');
    for (let index = 0; index < rows; index += 1) {
      const row = document.createElement(inGrid ? 'div' : 'li');
      row.className = 'gz-skeleton-row';
      row.append(Object.assign(document.createElement('span'), { className: 'gz-skeleton' }), Object.assign(document.createElement('span'), { className: 'gz-skeleton' }));
      list.append(row);
    }
    const label = Object.assign(document.createElement('span'), { className: 'gz-visually-hidden', textContent: options.label || t('common.feedback.loading') });
    label.setAttribute('role', 'status');
    container.setAttribute('aria-busy', 'true');
    container.replaceChildren(list, label);
    return () => {
      list.remove();
      label.remove();
      container.removeAttribute('aria-busy');
      container.classList.add('gz-reveal');
      container.addEventListener('animationend', () => container.classList.remove('gz-reveal'), { once: true });
    };
  };

  /**
   * Bloqueia só uma seção enquanto a operação roda, com o texto do que está acontecendo. Devolve a função que libera.
   * @param {HTMLElement} section
   * @param {string} [label]
   * @returns {() => void}
   */
  const overlay = (section, label = t('common.feedback.processing')) => {
    const layer = document.createElement('div');
    layer.className = 'gz-overlay';
    layer.setAttribute('role', 'status');
    const spinner = Object.assign(document.createElement('span'), { className: 'gz-spinner' });
    spinner.setAttribute('aria-hidden', 'true');
    layer.append(spinner, Object.assign(document.createElement('span'), { textContent: label }));
    section.classList.add('gz-overlay-host');
    section.setAttribute('aria-busy', 'true');
    // inert tira a seção do teclado e do leitor de tela enquanto está bloqueada; o resto da página segue usável.
    const content = [...section.children];
    content.forEach((child) => { child.inert = true; });
    section.append(layer);
    return () => {
      layer.remove();
      content.forEach((child) => { child.inert = false; });
      section.removeAttribute('aria-busy');
      section.classList.remove('gz-overlay-host');
    };
  };

  /**
   * Mostra um estado no lugar do conteúdo: vazio, erro ou sem conexão, com "Tentar de novo" quando houver retry.
   * @param {HTMLElement} container
   * @param {{type?: 'empty'|'error'|'offline', title?: string, message?: string, retry?: () => Promise<unknown>|void, retryLabel?: string}} options
   */
  const state = (container, options) => {
    const type = options.type || 'empty';
    const box = document.createElement('div');
    box.className = 'gz-state gz-reveal';
    box.dataset.state = type;
    if (type !== 'empty') box.setAttribute('role', 'alert');
    if (options.title) box.append(Object.assign(document.createElement('strong'), { textContent: options.title }));
    if (options.message) box.append(Object.assign(document.createElement('p'), { textContent: options.message }));
    if (typeof options.retry === 'function') {
      const retry = Object.assign(document.createElement('button'), { type: 'button', className: 'confirm-cancel', textContent: options.retryLabel || t('common.feedback.retry') });
      retry.dataset.busyLabel = t('common.feedback.actions.retrying');
      retry.addEventListener('click', () => busy(retry, () => options.retry()));
      box.append(retry);
    }
    container.replaceChildren(box);
    return box;
  };

  /** Estado de erro já com a mensagem certa para a falha e o botão de tentar de novo. */
  const errorState = (container, error, retry) => state(container, {
    type: error instanceof RequestError && error.kind === 'network' && navigator.onLine === false ? 'offline' : 'error',
    message: messageFor(error),
    retry,
  });

  // ---- Faixa de navegação ----------------------------------------------------------------------------------

  let navBar = null;
  const startNavigation = () => {
    if (!navBar) {
      navBar = createProgress(t('common.feedback.navigating'));
      navBar.classList.add('gz-nav-progress');
      document.body.append(navBar);
    }
    navBar.classList.add('is-active');
  };
  const stopNavigation = () => navBar?.classList.remove('is-active');

  const leavesThePage = (link, event) => {
    if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return false;
    if (link.hasAttribute('download') || link.hasAttribute('data-no-nav-progress')) return false;
    if ((link.getAttribute('target') || '_self') !== '_self') return false;
    const url = new URL(link.href, window.location.href);
    if (url.origin !== window.location.origin || !/^https?:$/.test(url.protocol)) return false;
    // Âncoras na mesma página não navegam.
    return !(url.hash && url.pathname === window.location.pathname && url.search === window.location.search);
  };

  window.addEventListener('click', (event) => {
    const link = event.target instanceof Element ? event.target.closest('a[href]') : null;
    if (link instanceof HTMLAnchorElement && leavesThePage(link, event)) startNavigation();
  });

  // ---- Formulários que recarregam a página e uploads ------------------------------------------------------------

  const opensElsewhere = (form, submitter) => {
    const target = submitter?.getAttribute('formtarget') || form.getAttribute('target') || '';
    return target !== '' && target !== '_self';
  };

  const hasSelectedFile = (form) => [...form.querySelectorAll('input[type="file"]')]
    .some((input) => !input.disabled && input.files && input.files.length > 0);

  const releaseForm = (form, submitter) => {
    delete form.dataset.submitting;
    form.removeAttribute('aria-busy');
    if (submitter instanceof HTMLButtonElement) unmarkBusy(submitter);
    stopNavigation();
  };

  /** Envia o formulário por XHR para medir o upload; o servidor responde com o destino (UploadProgressRedirects). */
  const uploadWithProgress = (form, submitter) => {
    const data = new FormData(form, submitter || undefined);
    const xhr = new XMLHttpRequest();
    const action = submitter?.getAttribute('formaction') || form.getAttribute('action') || window.location.href;
    xhr.open((submitter?.getAttribute('formmethod') || form.method || 'post').toUpperCase(), action);
    xhr.setRequestHeader(UPLOAD_HEADER, '1');

    let bar = null;
    let indicator = null;
    const busyLabel = submitter instanceof HTMLButtonElement ? busyLabelOf(submitter) : '';
    if (submitter instanceof HTMLButtonElement) {
      markBusy(submitter);
      indicator = showIndicator(submitter);
      bar = createProgress(t('common.feedback.uploading', { percent: 0 }));
      indicator.classList.add('has-progress');
      indicator.removeAttribute('aria-hidden');
      indicator.append(bar);
    }
    let lastAnnounced = -1;
    xhr.upload.addEventListener('progress', (event) => {
      if (!bar || !indicator) return;
      if (!event.lengthComputable) { progress(bar, null); return; }
      const percent = Math.round((event.loaded / event.total) * 100);
      progress(bar, event.loaded / event.total);
      bar.setAttribute('aria-label', t('common.feedback.uploading', { percent }));
      setIndicatorText(indicator, busyLabel ? `${busyLabel} ${percent}%` : `${percent}%`);
      // A cada 25%, para o leitor de tela não ser inundado.
      if (Math.floor(percent / 25) !== Math.floor(lastAnnounced / 25)) { announce(t('common.feedback.uploading', { percent })); lastAnnounced = percent; }
    });
    // Arquivo enviado: agora é o servidor processando, sem porcentagem para mostrar.
    xhr.upload.addEventListener('load', () => {
      if (!indicator) return;
      indicator.classList.remove('has-progress');
      indicator.setAttribute('aria-hidden', 'true');
      bar?.remove();
      setIndicatorText(indicator, busyLabel);
    });
    xhr.addEventListener('load', () => {
      let payload = null;
      try { payload = JSON.parse(xhr.responseText); } catch { payload = null; }
      if (xhr.status >= 200 && xhr.status < 300 && payload && typeof payload.redirect === 'string') {
        window.location.assign(payload.redirect);
        return;
      }
      // Resposta em HTML (a ação devolveu uma página em vez de redirecionar): mostra essa página, como o navegador faria.
      if (xhr.status >= 200 && xhr.status < 300 && payload === null && xhr.responseText !== '') {
        document.open();
        document.write(xhr.responseText);
        document.close();
        return;
      }
      releaseForm(form, submitter);
      notifyError(new RequestError('http', { status: xhr.status, payload }));
    });
    xhr.addEventListener('error', () => { releaseForm(form, submitter); notifyError(new RequestError('network')); });
    xhr.addEventListener('abort', () => releaseForm(form, submitter));
    xhr.send(data);
  };

  window.addEventListener('submit', (event) => {
    const form = event.target;
    if (!(form instanceof HTMLFormElement)) return;

    if (form.dataset.submitting === 'true') {
      event.preventDefault();
      return;
    }

    const submitter = event.submitter instanceof HTMLElement ? event.submitter : null;
    // Envios tratados por outro script (fetch), fechamento de diálogo e janelas novas não deixam a página.
    if (event.defaultPrevented || form.method === 'dialog' || opensElsewhere(form, submitter)) return;

    form.dataset.submitting = 'true';
    form.setAttribute('aria-busy', 'true');
    if (form.method === 'post' && form.enctype === 'multipart/form-data' && hasSelectedFile(form) && form.dataset.uploadProgress !== 'off') {
      event.preventDefault();
      uploadWithProgress(form, submitter);
      return;
    }
    startNavigation();
    if (submitter instanceof HTMLButtonElement) markBusy(submitter);
  });

  // Se a CSP bloqueia o envio (form-action), o navegador não navega nem avisa a página: sem isto, o botão ficaria
  // ocupado para sempre. Libera os formulários em envio e mostra o erro.
  document.addEventListener('securitypolicyviolation', (event) => {
    if (event.effectiveDirective !== 'form-action') return;
    const pending = document.querySelectorAll('form[data-submitting="true"]');
    if (pending.length === 0) return;
    // Só os botões do formulário bloqueado (form.elements inclui os de fora com form="id"); fetch em andamento seguem.
    pending.forEach((form) => {
      [...form.elements].filter((el) => el.matches('[data-busy-pending], [data-busy]')).forEach(unmarkBusy);
      releaseForm(form, null);
    });
    toast('error', t('common.feedback.blocked'));
  });

  // Ao voltar pelo histórico, o navegador pode restaurar a página como estava no envio.
  window.addEventListener('pageshow', () => {
    document.querySelectorAll('form[data-submitting="true"]').forEach((form) => releaseForm(form, null));
    document.querySelectorAll('[data-busy-pending], [data-busy]').forEach(unmarkBusy);
    stopNavigation();
  });

  // ---- Conexão ---------------------------------------------------------------------------------------------

  let offlineToast = null;
  window.addEventListener('offline', () => { offlineToast = toast('warning', t('common.feedback.offline'), { duration: 0 }) || null; });
  window.addEventListener('online', () => {
    offlineToast?.dismiss();
    offlineToast = null;
    toast('success', t('common.feedback.online'));
  });

  // Barras renderizadas pelo servidor (x-feedback.progress) trazem o valor inicial em data-progress.
  document.querySelectorAll('.gz-progress[data-progress]').forEach((element) => progress(element, Number.parseFloat(element.dataset.progress || '')));

  window.GrupizoFeedback = Object.freeze({ request, json, busy, skeleton, progress, overlay, state, errorState, notifyError, messageFor, announce, RequestError });
})();
