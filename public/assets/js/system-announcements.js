(() => {
  'use strict';

  const storageKey = (id) => `grupizo:announcement:${id}:dismissed`;
  document.querySelectorAll('[data-system-announcement]').forEach((notice) => {
    const id = notice.dataset.systemAnnouncement;
    try {
      if (sessionStorage.getItem(storageKey(id)) === '1') notice.hidden = true;
    } catch (_) {}
  });

  document.addEventListener('click', (event) => {
    const button = event.target.closest('[data-system-announcement-dismiss]');
    if (!button) return;
    const notice = button.closest('[data-system-announcement]');
    if (!notice) return;
    try { sessionStorage.setItem(storageKey(notice.dataset.systemAnnouncement), '1'); } catch (_) {}
    notice.hidden = true;
  });
})();
