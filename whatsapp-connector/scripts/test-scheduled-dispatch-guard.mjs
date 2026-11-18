import assert from 'node:assert/strict';
import { createHmac } from 'node:crypto';
import { scheduledDispatchAllowed } from '../src/infrastructure/scheduled-dispatch-guard.mjs';

const args = { url: 'http://127.0.0.1:19080/api/mcp-schedule-dispatch-guard.php', token: 'isolated-test-token',
  kind: 'broadcast', connectionId: 'fixture', jobId: '11111111-1111-4111-8111-111111111111' };
let requestCount = 0;
const allow = await scheduledDispatchAllowed({ ...args, fetchImpl: async (url, request) => {
  requestCount++;
  assert.equal(url, args.url);
  assert.equal(request.headers['X-Grupizo-Signature'], createHmac('sha256', args.token).update(request.body).digest('hex'));
  assert.deepEqual(JSON.parse(request.body), { kind: args.kind, connectionId: args.connectionId, jobId: args.jobId, operationId: null });
  return { ok: true, json: async () => ({ allowed: true }) };
} });
assert.equal(allow, true);
assert.equal(requestCount, 1);
const operationId = 'mcp-photo-test-123';
assert.equal(await scheduledDispatchAllowed({ ...args, operationId, fetchImpl: async (_url, request) => {
  assert.deepEqual(JSON.parse(request.body), { kind: args.kind, connectionId: args.connectionId, jobId: args.jobId, operationId });
  assert.equal(request.headers['X-Grupizo-Signature'], createHmac('sha256', args.token).update(request.body).digest('hex'));
  return { ok: true, json: async () => ({ allowed: true }) };
} }), true);
assert.equal(await scheduledDispatchAllowed({ ...args, fetchImpl: async () => ({ ok: false }) }), false);
assert.equal(await scheduledDispatchAllowed({ ...args, fetchImpl: async () => ({ ok: true, json: async () => ({ allowed: false }) }) }), false);
assert.equal(await scheduledDispatchAllowed({ ...args, fetchImpl: async () => { throw new Error('connection lost'); } }), false);
assert.equal(await scheduledDispatchAllowed({ ...args, url: '' }), false);
assert.equal(await scheduledDispatchAllowed({ ...args, kind: 'unknown' }), false);
console.log('Scheduled dispatch guard: signed allow, denial and fail-closed transport OK');
