import { createHmac } from 'node:crypto';

/** A transport or authorization error must never be interpreted as permission to send. */
export const scheduledDispatchAllowed = async ({ url, token, kind, connectionId, jobId, operationId = null, fetchImpl = fetch }) => {
  if (typeof url !== 'string' || url === '' || typeof token !== 'string' || token === '') return false;
  if (!['broadcast', 'model_update', 'mcp_photo', 'mcp_permissions', 'mcp_blocklist', 'welcome_configuration', 'group_provision'].includes(kind)) return false;
  try {
    const body = JSON.stringify({ kind, connectionId, jobId, operationId });
    const signature = createHmac('sha256', token).update(body).digest('hex');
    const response = await fetchImpl(url, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'X-Grupizo-Signature': signature },
      body,
      signal: AbortSignal.timeout(5_000),
    });
    if (!response.ok) return false;
    return (await response.json()).allowed === true;
  } catch {
    return false;
  }
};
