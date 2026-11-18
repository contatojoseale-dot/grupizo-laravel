(() => {
  'use strict';
  const node = document.getElementById('grupizo-translations');
  let messages = {};
  try {
    messages = JSON.parse(node?.textContent || '{}');
  } catch {
    // Missing/invalid payloads must not stop the rest of the interface.
  }
  window.GrupizoI18n = Object.freeze({
    t(key, parameters = {}) {
      const text = Object.prototype.hasOwnProperty.call(messages, key) && typeof messages[key] === 'string'
        ? messages[key] : key;
      // One pass: parameter values are not interpreted as more placeholders.
      return text.replace(/:([a-z][a-z0-9_]*)/g, (match, name) => (
        Object.prototype.hasOwnProperty.call(parameters, name) ? String(parameters[name] ?? '') : match
      ));
    },
  });
})();
