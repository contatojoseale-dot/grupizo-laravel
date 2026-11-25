// Chamadas à API do editor de automações pelo feedback global (prazo, CSRF, erros de rede classificados).
// A API responde { ok: true, ... } ou { ok: false, error }: a mensagem do servidor tem prioridade; rede e prazo usam
// o texto de GrupizoFeedback.messageFor.

/**
 * @param {string} url
 * @param {object|undefined} body JSON do POST; sem body, a chamada é GET
 * @param {string} fallback mensagem quando o servidor não explica a falha
 * @returns {Promise<object>}
 */
export const apiRequest = async (url, body, fallback) => {
  let result;
  try {
    result = await window.GrupizoFeedback.json(url, body === undefined ? {} : { method: 'POST', json: body });
  } catch (error) {
    if (!(error instanceof window.GrupizoFeedback.RequestError)) throw error;
    const serverMessage = error.kind === 'http' && typeof error.payload?.error === 'string' ? error.payload.error : '';
    throw new Error(serverMessage || (error.kind === 'http' ? fallback : window.GrupizoFeedback.messageFor(error)));
  }
  if (result?.ok !== true) throw new Error(result?.error || fallback);
  return result;
};
