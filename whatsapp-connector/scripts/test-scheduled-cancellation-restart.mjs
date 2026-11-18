import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { createHmac, randomUUID } from 'node:crypto';
import { createServer } from 'node:http';
import { cp, mkdir, mkdtemp, readFile, rm, symlink, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

if (process.env.MCP_ISOLATED_CONNECTOR_TEST !== '1') throw new Error('Run only in an isolated, network-disabled container.');
const here = dirname(fileURLToPath(import.meta.url));
const source = resolve(here, '..');
const dependencyRoot = process.env.MCP_CONNECTOR_DEPENDENCIES;
if (!dependencyRoot) throw new Error('MCP_CONNECTOR_DEPENDENCIES is required.');
const root = await mkdtemp(join(tmpdir(), 'grupizo-mcp-connector-test-'));
const connector = join(root, 'whatsapp-connector');
const storage = join(root, 'storage', 'whatsapp-broadcasts');
const token = 'test-only-token-' + 'a'.repeat(48);
const jobId = randomUUID();
const connectionId = 'isolated-connection';
const guardCalls = [];
let child;
let guard;

const waitFor = async (check, timeoutMs = 15000) => {
  const deadline = Date.now() + timeoutMs;
  while (Date.now() < deadline) {
    try { const value = await check(); if (value) return value; } catch { /* startup or restart */ }
    await new Promise((resolveWait) => setTimeout(resolveWait, 100));
  }
  throw new Error('Timed out waiting for isolated connector state.');
};
const freePort = async () => {
  const server = createServer();
  await new Promise((resolveListen) => server.listen(0, '127.0.0.1', resolveListen));
  const port = server.address().port;
  await new Promise((resolveClose) => server.close(resolveClose));
  return port;
};
const stop = async () => {
  if (!child) return;
  const processToStop = child;
  child = undefined;
  processToStop.kill('SIGTERM');
  await Promise.race([
    new Promise((resolveExit) => processToStop.once('exit', resolveExit)),
    new Promise((resolveTimeout) => setTimeout(resolveTimeout, 5000)),
  ]);
  if (processToStop.exitCode === null) processToStop.kill('SIGKILL');
};

try {
  await mkdir(storage, { recursive: true });
  await mkdir(connector, { recursive: true });
  await cp(join(source, 'src'), join(connector, 'src'), { recursive: true });
  await writeFile(join(connector, 'package.json'), '{"type":"module"}', 'utf8');
  await symlink(dependencyRoot, join(connector, 'node_modules'), 'dir');
  await writeFile(join(storage, 'scheduled.json'), JSON.stringify([{
    id: jobId, connectionId, communityIds: ['123456@g.us'], routes: [], message: 'never send',
    scheduledAt: new Date(Date.now() + 300).toISOString(), status: 'scheduled', attempts: 0,
    maxAttempts: 1, results: [], createdAt: new Date().toISOString(), updatedAt: new Date().toISOString(),
  }]), 'utf8');

  guard = createServer(async (request, response) => {
    let body = '';
    for await (const chunk of request) body += chunk;
    const expected = createHmac('sha256', token).update(body).digest('hex');
    assert.equal(request.headers['x-grupizo-signature'], expected);
    guardCalls.push(JSON.parse(body));
    response.writeHead(409, { 'Content-Type': 'application/json' });
    response.end('{"allowed":false}');
  });
  await new Promise((resolveListen) => guard.listen(0, '127.0.0.1', resolveListen));
  const guardUrl = `http://127.0.0.1:${guard.address().port}/guard`;
  const port = await freePort();
  const jobUrl = `http://127.0.0.1:${port}/connections/${connectionId}/broadcasts/${jobId}`;
  const status = async () => {
    const response = await fetch(jobUrl, { headers: { Authorization: `Bearer ${token}` }, signal: AbortSignal.timeout(2000) });
    return response.ok ? response.json() : null;
  };
  const start = () => {
    child = spawn(process.execPath, ['src/server.mjs'], { cwd: connector, stdio: 'ignore', env: {
      ...process.env, WHATSAPP_AUTH_DIR: join(root, 'whatsapp-auth'), WHATSAPP_CONNECTOR_API_TOKEN: token,
      WHATSAPP_CONNECTOR_CALLBACK_TOKEN: token, WHATSAPP_CONNECTOR_PORT: String(port),
      WHATSAPP_CONNECTOR_HOST: '127.0.0.1', WHATSAPP_CONNECTOR_CALLBACK_URL: '',
      WHATSAPP_CONNECTOR_DISPATCH_GUARD_URL: guardUrl, REDIS_URL: '', WHATSAPP_REQUIRE_REDIS_LOCKS: 'false',
    } });
  };

  start();
  await waitFor(async () => (await status())?.status === 'scheduled');
  await waitFor(() => guardCalls.length > 0);
  assert.equal((await status()).status, 'scheduled', 'Denied guard allowed a send to start.');
  const cancelled = await fetch(jobUrl, { method: 'DELETE', headers: { Authorization: `Bearer ${token}` } });
  assert.equal(cancelled.status, 200);
  assert.equal((await status()).status, 'cancelled');
  const saved = JSON.parse(await readFile(join(storage, 'scheduled.json'), 'utf8'));
  assert.equal(saved.find((entry) => entry.id === jobId)?.status, 'cancelled');
  await stop();

  start();
  await waitFor(async () => (await status())?.status === 'cancelled');
  const before = guardCalls.length;
  await new Promise((resolveWait) => setTimeout(resolveWait, 500));
  assert.equal((await status()).status, 'cancelled');
  assert.equal(guardCalls.length, before, 'Cancelled job was dispatched again after restart.');
  console.log('Scheduled cancellation restart: guard held job, tombstone restored, no dispatch after restart OK');
} finally {
  await stop();
  if (guard) await new Promise((resolveClose) => guard.close(resolveClose));
  if (!root.startsWith(join(tmpdir(), 'grupizo-mcp-connector-test-'))) throw new Error('Unsafe test cleanup path.');
  await rm(root, { recursive: true, force: true });
}
