import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { createHmac, randomUUID } from 'node:crypto';
import { createServer } from 'node:http';
import { cp, mkdir, mkdtemp, readFile, rm, symlink, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

if (process.env.MCP_ISOLATED_CONNECTOR_TEST !== '1') throw new Error('Isolated connector test only.');
const dependencyRoot = process.env.MCP_CONNECTOR_DEPENDENCIES;
if (!dependencyRoot) throw new Error('Missing isolated connector dependencies.');
const source = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const root = await mkdtemp(join(tmpdir(), 'grupizo-mcp-race-test-'));
const connector = join(root, 'whatsapp-connector');
const storage = join(root, 'storage', 'whatsapp-broadcasts');
const token = 'race-test-' + 'a'.repeat(48);
const connectionId = 'race-connection';
const jobId = randomUUID();
let child;
let guard;
let callback;
let releaseGuard;
let releaseSendingCallback;
let guardRequested = false;
let sendingCallbackRequested = false;
let guardMode = 'delayed-allow';

const portFor = async (server) => {
  await new Promise((resolveListen) => server.listen(0, '127.0.0.1', resolveListen));
  return server.address().port;
};
const waitFor = async (check) => {
  const end = Date.now() + 15000;
  while (Date.now() < end) {
    try { if (await check()) return; } catch { /* startup */ }
    await new Promise((resolveWait) => setTimeout(resolveWait, 25));
  }
  throw new Error('Timed out waiting for race checkpoint.');
};
const signed = async (request) => {
  let body = '';
  for await (const chunk of request) body += chunk;
  assert.equal(request.headers['x-grupizo-signature'], createHmac('sha256', token).update(body).digest('hex'));
  return JSON.parse(body);
};

try {
  await mkdir(connector, { recursive: true });
  await mkdir(storage, { recursive: true });
  await cp(join(source, 'src'), join(connector, 'src'), { recursive: true });
  // Only the temporary offline copy receives a fictitious connected session.
  // Conditional edits now verify their sender; never relax that production check.
  const serverFile = join(connector, 'src', 'connector', 'state.mjs');
  const serverSource = await readFile(serverFile, 'utf8');
  const sessionAnchor = 'const sessions = new Map();';
  assert.equal(serverSource.split(sessionAnchor).length, 2, 'Session fixture anchor changed.');
  await writeFile(serverFile, serverSource.replace(sessionAnchor, `${sessionAnchor}\nsessions.set(${JSON.stringify(connectionId)}, {
    status: 'connected', socket: { sendMessage: async () => { throw new Error('No WhatsApp transport in race fixture'); } }
  });`));
  await writeFile(join(connector, 'package.json'), '{"type":"module"}');
  await symlink(dependencyRoot, join(connector, 'node_modules'), 'dir');
  const scheduled = (id) => ({ id, connectionId, communityIds: ['120363400000000000@g.us'], routes: [],
    message: 'test only', scheduledAt: new Date(Date.now() + 500).toISOString(),
    status: 'scheduled', attempts: 0, maxAttempts: 1, results: [],
    createdAt: new Date().toISOString(), updatedAt: new Date().toISOString() });
  await writeFile(join(storage, 'scheduled.json'), JSON.stringify([scheduled(jobId)]));

  guard = createServer(async (request, response) => {
    const payload = await signed(request);
    assert.equal(payload.connectionId, connectionId);
    guardRequested = true;
    if (guardMode === 'delayed-allow') await new Promise((resolveWait) => { releaseGuard = resolveWait; });
    response.writeHead(200, { 'Content-Type': 'application/json' });
    response.end('{"allowed":true}');
  });
  callback = createServer(async (request, response) => {
    const payload = await signed(request);
    if (payload.job?.status === 'sending') {
      sendingCallbackRequested = true;
      await new Promise((resolveWait) => { releaseSendingCallback = resolveWait; });
    }
    response.writeHead(204);
    response.end();
  });
  const guardPort = await portFor(guard);
  const callbackPort = await portFor(callback);
  const portProbe = createServer();
  const port = await portFor(portProbe);
  await new Promise((resolveClose) => portProbe.close(resolveClose));
  const url = (id) => `http://127.0.0.1:${port}/connections/${connectionId}/broadcasts/${id}`;
  const request = async (id, method = 'GET', body = undefined) => fetch(url(id), {
    method, headers: { Authorization: `Bearer ${token}`, 'Content-Type': 'application/json' },
    body: body === undefined ? undefined : JSON.stringify(body), signal: AbortSignal.timeout(5000),
  });
  child = spawn(process.execPath, ['src/server.mjs'], { cwd: connector, stdio: 'ignore', env: {
    ...process.env, WHATSAPP_AUTH_DIR: join(root, 'whatsapp-auth'), WHATSAPP_CONNECTOR_API_TOKEN: token,
    WHATSAPP_CONNECTOR_CALLBACK_TOKEN: token, WHATSAPP_CONNECTOR_PORT: String(port),
    WHATSAPP_CONNECTOR_HOST: '127.0.0.1', REDIS_URL: '', WHATSAPP_REQUIRE_REDIS_LOCKS: 'false',
    WHATSAPP_CONNECTOR_DISPATCH_GUARD_URL: `http://127.0.0.1:${guardPort}/guard`,
    WHATSAPP_CONNECTOR_CALLBACK_URL: `http://127.0.0.1:${callbackPort}/callback`,
  } });
  await waitFor(async () => (await request(jobId)).ok);
  await waitFor(() => guardRequested);
  const current = await (await request(jobId)).json();
  const movedAt = new Date(Date.now() + 60_000).toISOString();
  assert.equal((await request(jobId, 'PATCH', { scheduledAt: movedAt,
    expectedScheduledAt: new Date(0).toISOString() })).status, 409, 'Stale schedule changed the job.');
  const rescheduleOperationId = `mcp-reschedule-${'b'.repeat(48)}`;
  const movePayload = { scheduledAt: movedAt,
    expectedScheduledAt: current.scheduledAt.replace('Z', '+00:00'), rescheduleOperationId };
  const move = await request(jobId, 'PATCH', movePayload);
  assert.equal(move.status, 200, `Conditional reschedule was rejected: ${await move.text()}`);
  assert.equal((await (await request(jobId)).json()).lastRescheduleOperationId, rescheduleOperationId);
  assert.equal((await request(jobId, 'PATCH', movePayload)).status, 200);
  assert.equal((await (await request(jobId)).json()).revision, 1, 'Reschedule replay mutated revision.');
  assert.equal((await request(jobId, 'PATCH', { ...movePayload,
    scheduledAt: new Date(Date.now() + 120_000).toISOString() })).status, 409,
    'Reschedule identity accepted divergent parameters.');
  const editOperationId = `mcp-schedule-edit-${'a'.repeat(48)}`;
  const staleEdit = await request(jobId, 'PATCH', { editOperationId, expectedRevision: 0,
    scheduledAt: movedAt, message: 'Updated test message', disableReplies: true });
  assert.equal(staleEdit.status, 409, `Stale revision edited the scheduled job: ${await staleEdit.text()}`);
  const editPayload = { editOperationId, expectedRevision: 1, scheduledAt: movedAt,
    message: 'Updated test message', disableReplies: true };
  const edited = await request(jobId, 'PATCH', editPayload);
  assert.equal(edited.status, 200, `Scheduled edit was rejected: ${await edited.text()}`);
  assert.equal((await (await request(jobId)).json()).revision, 2);
  assert.equal((await request(jobId, 'PATCH', editPayload)).status, 200, 'Edit replay was not idempotent.');
  assert.equal((await request(jobId, 'PATCH', { ...editPayload, message: 'Different message' })).status, 409,
    'Edit operation accepted changed parameters.');
  const stored = JSON.parse(await readFile(join(storage, 'scheduled.json'), 'utf8'));
  assert.equal(stored.find((job) => job.id === jobId)?.message, 'Updated test message', 'Edited content was not persisted.');
  releaseGuard();
  await new Promise((resolveWait) => setTimeout(resolveWait, 150));
  assert.equal((await (await request(jobId)).json()).status, 'scheduled', 'Old timer sent a rescheduled job.');
  assert.equal(sendingCallbackRequested, false, 'Rescheduled job crossed the sending checkpoint.');
  child.kill('SIGTERM');
  await new Promise((resolveExit) => child.once('exit', resolveExit));
  child = spawn(process.execPath, ['src/server.mjs'], { cwd: connector, stdio: 'ignore', env: {
    ...process.env, WHATSAPP_AUTH_DIR: join(root, 'whatsapp-auth'), WHATSAPP_CONNECTOR_API_TOKEN: token,
    WHATSAPP_CONNECTOR_CALLBACK_TOKEN: token, WHATSAPP_CONNECTOR_PORT: String(port),
    WHATSAPP_CONNECTOR_HOST: '127.0.0.1', REDIS_URL: '', WHATSAPP_REQUIRE_REDIS_LOCKS: 'false',
    WHATSAPP_CONNECTOR_DISPATCH_GUARD_URL: `http://127.0.0.1:${guardPort}/guard`,
    WHATSAPP_CONNECTOR_CALLBACK_URL: `http://127.0.0.1:${callbackPort}/callback`,
  } });
  await waitFor(async () => (await request(jobId)).ok);
  const restored = await (await request(jobId)).json();
  assert.equal(restored.lastRescheduleOperationId, rescheduleOperationId, 'Receipt lost after process restart.');
  assert.equal(restored.revision, 2);
  assert.equal(sendingCallbackRequested, false, 'GET after restart started a send.');
  assert.equal((await request(jobId, 'DELETE')).status, 200);
  await new Promise((resolveWait) => setTimeout(resolveWait, 150));
  assert.equal((await (await request(jobId)).json()).status, 'cancelled', 'Delayed allow revived a cancelled job.');
  assert.equal(sendingCallbackRequested, false, 'Cancelled job crossed the sending checkpoint.');

  // A second fictitious job reaches the sending checkpoint first. DELETE must
  // be rejected, not falsely reported as a successful cancellation.
  guardMode = 'immediate-allow';
  guardRequested = false;
  const secondJob = randomUUID();
  // Connector accepts scheduling only for real connected sessions; use a test
  // restart with an additional persisted fictitious job instead.
  child.kill('SIGTERM');
  await new Promise((resolveExit) => child.once('exit', resolveExit));
  child = undefined;
  await writeFile(join(storage, 'scheduled.json'), JSON.stringify([scheduled(jobId), scheduled(secondJob)]));
  child = spawn(process.execPath, ['src/server.mjs'], { cwd: connector, stdio: 'ignore', env: {
    ...process.env, WHATSAPP_AUTH_DIR: join(root, 'whatsapp-auth'), WHATSAPP_CONNECTOR_API_TOKEN: token,
    WHATSAPP_CONNECTOR_CALLBACK_TOKEN: token, WHATSAPP_CONNECTOR_PORT: String(port),
    WHATSAPP_CONNECTOR_HOST: '127.0.0.1', REDIS_URL: '', WHATSAPP_REQUIRE_REDIS_LOCKS: 'false',
    WHATSAPP_CONNECTOR_DISPATCH_GUARD_URL: `http://127.0.0.1:${guardPort}/guard`,
    WHATSAPP_CONNECTOR_CALLBACK_URL: `http://127.0.0.1:${callbackPort}/callback`,
  } });
  await waitFor(async () => (await request(secondJob)).ok);
  await waitFor(() => sendingCallbackRequested);
  assert.equal((await (await request(secondJob)).json()).status, 'sending');
  assert.equal((await request(secondJob, 'DELETE')).status, 409, 'Already-started send was reported as cancelled.');
  releaseSendingCallback();
  console.log('Scheduled cancel/dispatch race: cancel-before-dispatch blocked; dispatch-before-cancel rejected OK');
} finally {
  if (typeof releaseGuard === 'function') releaseGuard();
  if (typeof releaseSendingCallback === 'function') releaseSendingCallback();
  if (child) {
    child.kill('SIGTERM');
    await Promise.race([new Promise((resolveExit) => child.once('exit', resolveExit)),
      new Promise((resolveWait) => setTimeout(resolveWait, 3000))]);
    if (child.exitCode === null) child.kill('SIGKILL');
  }
  if (guard) await new Promise((resolveClose) => guard.close(resolveClose));
  if (callback) await new Promise((resolveClose) => callback.close(resolveClose));
  if (!root.startsWith(join(tmpdir(), 'grupizo-mcp-race-test-'))) throw new Error('Unsafe cleanup path.');
  await rm(root, { recursive: true, force: true });
}
