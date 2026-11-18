import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { randomUUID } from 'node:crypto';
import { createServer } from 'node:http';
import { cp, mkdir, mkdtemp, readFile, rm, symlink, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

if (process.env.MCP_ISOLATED_CONNECTOR_TEST !== '1') {
  throw new Error('Run only in an isolated, network-disabled container.');
}
const source = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const dependencyRoot = process.env.MCP_CONNECTOR_DEPENDENCIES;
if (!dependencyRoot) throw new Error('MCP_CONNECTOR_DEPENDENCIES is required.');
const root = await mkdtemp(join(tmpdir(), 'grupizo-mcp-poll-restart-'));
const connector = join(root, 'whatsapp-connector');
const storage = join(root, 'storage', 'whatsapp-broadcasts');
const token = 'test-only-token-' + 'a'.repeat(48);
const connectionId = 'isolated-poll';
const completedId = randomUUID();
const uncertainId = randomUUID();
let child;

const waitFor = async (check, timeoutMs = 15000) => {
  const deadline = Date.now() + timeoutMs;
  while (Date.now() < deadline) {
    try { const result = await check(); if (result) return result; } catch { /* process starting */ }
    await new Promise((resolveWait) => setTimeout(resolveWait, 100));
  }
  throw new Error('Timed out waiting for isolated poll connector.');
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
  const running = child;
  child = undefined;
  running.kill('SIGTERM');
  await Promise.race([
    new Promise((resolveExit) => running.once('exit', resolveExit)),
    new Promise((resolveTimeout) => setTimeout(resolveTimeout, 5000)),
  ]);
  if (running.exitCode === null) running.kill('SIGKILL');
};

try {
  await mkdir(storage, { recursive: true });
  await mkdir(connector, { recursive: true });
  await cp(join(source, 'src'), join(connector, 'src'), { recursive: true });
  await writeFile(join(connector, 'package.json'), '{"type":"module"}', 'utf8');
  await symlink(dependencyRoot, join(connector, 'node_modules'), 'dir');
  const now = new Date().toISOString();
  const communityId = '123456@g.us';
  const base = (id, operationId) => ({
    id, operationId, operationHash: 'isolated-test-hash', connectionId,
    communityIds: [communityId], routes: [], message: 'Enquete fictícia?',
    imagePath: null, audioPath: null, disableReplies: false,
    poll: { name: 'Enquete fictícia?', values: ['Sim', 'Não'], selectableCount: 1 },
    scheduledAt: new Date(Date.now() - 5000).toISOString(), attempts: 1, maxAttempts: 1,
    createdAt: now, updatedAt: now,
  });
  await writeFile(join(storage, 'scheduled.json'), JSON.stringify([
    { ...base(completedId, 'mcp-poll-completed'), status: 'completed', completedAt: now,
      results: [{ communityId, status: 'confirmed', messageId: 'provider-test-1' }] },
    { ...base(uncertainId, 'mcp-poll-uncertain'), status: 'sending',
      results: [{ communityId, status: 'in_flight', messageId: null }] },
  ]), 'utf8');

  const port = await freePort();
  const operation = async (id) => {
    const response = await fetch(`http://127.0.0.1:${port}/connections/${connectionId}/broadcast-operations/${id}`,
      { headers: { Authorization: `Bearer ${token}` }, signal: AbortSignal.timeout(2000) });
    return response.ok ? response.json() : null;
  };
  const start = () => {
    child = spawn(process.execPath, ['src/server.mjs'], { cwd: connector, stdio: 'ignore', env: {
      ...process.env, WHATSAPP_AUTH_DIR: join(root, 'whatsapp-auth'), WHATSAPP_CONNECTOR_API_TOKEN: token,
      WHATSAPP_CONNECTOR_CALLBACK_TOKEN: token, WHATSAPP_CONNECTOR_PORT: String(port),
      WHATSAPP_CONNECTOR_HOST: '127.0.0.1', WHATSAPP_CONNECTOR_CALLBACK_URL: '',
      REDIS_URL: '', WHATSAPP_REQUIRE_REDIS_LOCKS: 'false',
    } });
  };

  start();
  const completed = await waitFor(async () => {
    const result = await operation('mcp-poll-completed');
    return result?.status === 'completed' ? result : null;
  });
  const uncertain = await waitFor(async () => {
    const result = await operation('mcp-poll-uncertain');
    return result?.status === 'unconfirmed' ? result : null;
  });
  assert.equal(completed.id, completedId);
  assert.equal(uncertain.id, uncertainId);
  assert.equal(uncertain.results[0].status, 'unconfirmed');
  await stop();

  start();
  const afterRestart = await waitFor(async () => {
    const result = await operation('mcp-poll-uncertain');
    return result?.status === 'unconfirmed' ? result : null;
  });
  assert.equal((await operation('mcp-poll-completed')).status, 'completed');
  assert.equal(afterRestart.id, uncertainId);
  assert.equal(afterRestart.results[0].status, 'unconfirmed');
  const saved = JSON.parse(await readFile(join(storage, 'scheduled.json'), 'utf8'));
  assert.equal(saved.find((job) => job.id === completedId)?.attempts, 1);
  assert.equal(saved.find((job) => job.id === uncertainId)?.attempts, 1);
  assert.equal(saved.find((job) => job.id === uncertainId)?.status, 'unconfirmed');
  console.log('Poll restart: operation identity, terminal receipt and uncertainty persist; GET did not dispatch OK');
} finally {
  await stop();
  if (!root.startsWith(join(tmpdir(), 'grupizo-mcp-poll-restart-'))) throw new Error('Unsafe test cleanup path.');
  await rm(root, { recursive: true, force: true });
}
