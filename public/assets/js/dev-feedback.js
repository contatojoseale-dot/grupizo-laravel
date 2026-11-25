// Página de demonstração dos componentes de feedback (/dev/feedback, só em ambiente local). As esperas aqui são
// simuladas de propósito para mostrar cada estado sem chamar o servidor; nas telas reais o estado vem da operação.
(() => {
  const root = document.querySelector('[data-dev-feedback]');
  if (!root) return;
  const data = root.dataset;
  const wait = (ms) => new Promise((resolve) => { window.setTimeout(resolve, ms); });

  root.querySelectorAll('[data-demo-busy]').forEach((button) => {
    button.addEventListener('click', () => {
      GrupizoFeedback.busy(button, () => wait(1800)).then(() => {
        if (button.dataset.demoBusy === 'error') GrupizoFeedback.notifyError(new GrupizoFeedback.RequestError('http', { status: 500 }));
        else GrupizoToast.show('success', data.toastSuccess);
      });
    });
  });

  const range = root.querySelector('[data-demo-range]');
  range?.addEventListener('input', () => {
    const value = Number(range.value) / 100;
    root.querySelectorAll('[data-demo-circular], [data-demo-bar]').forEach((element) => GrupizoFeedback.progress(element, value));
  });

  const list = root.querySelector('[data-demo-list]');
  const table = root.querySelector('[data-demo-table]');
  const renderLoaded = () => {
    const items = [1, 2, 3].map((n) => {
      const row = document.createElement('div');
      row.className = 'dev-feedback-item';
      row.textContent = data.loadedItem.replace(':n', String(n));
      return row;
    });
    list.replaceChildren(...items);
    table.replaceChildren(...[1, 2, 3].map((n) => {
      const row = document.createElement('tr');
      [data.loadedItem.replace(':n', String(n)), '—', new Date().toLocaleDateString(document.documentElement.lang || undefined)].forEach((value) => row.append(Object.assign(document.createElement('td'), { textContent: value })));
      return row;
    }));
  };
  const load = async () => {
    const doneList = GrupizoFeedback.skeleton(list, { rows: 3 });
    const doneTable = GrupizoFeedback.skeleton(table, { rows: 3 });
    await wait(1500);
    doneList();
    doneTable();
    renderLoaded();
  };
  const loadButton = root.querySelector('[data-demo-load]');
  loadButton?.addEventListener('click', () => GrupizoFeedback.busy(loadButton, load));
  load();

  const overlayCard = root.querySelector('[data-demo-overlay-card]');
  root.querySelector('[data-demo-overlay]')?.addEventListener('click', async () => {
    const release = GrupizoFeedback.overlay(overlayCard, data.overlayLabel);
    await wait(2000);
    release();
  });

  // Erro com "Tentar de novo": a primeira tentativa falha, a segunda mostra o estado vazio.
  const errorBox = root.querySelector('[data-demo-error-state]');
  let attempts = 0;
  const showError = () => GrupizoFeedback.errorState(errorBox, new GrupizoFeedback.RequestError('timeout'), async () => {
    attempts += 1;
    await wait(1200);
    if (attempts < 2) showError();
    else GrupizoFeedback.state(errorBox, { title: data.emptyTitle, message: data.emptyMessage });
  });
  if (errorBox) showError();

  root.querySelectorAll('[data-demo-toast]').forEach((button) => {
    button.addEventListener('click', async () => {
      const type = button.dataset.demoToast;
      if (type !== 'processing') { GrupizoToast.show(type, data[`toast${type[0].toUpperCase()}${type.slice(1)}`]); return; }
      const toast = GrupizoToast.show('processing', data.toastProcessing);
      await wait(2200);
      toast.update('success', data.toastDone);
    });
  });

  const styles = getComputedStyle(document.documentElement);
  root.querySelectorAll('[data-token]').forEach((node) => { node.textContent = styles.getPropertyValue(node.dataset.token).trim(); });
})();
