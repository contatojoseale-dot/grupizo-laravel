import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { createHash, createHmac, randomUUID } from 'node:crypto';
import { appendFile, cp, mkdir, mkdtemp, readFile, rm, symlink, writeFile } from 'node:fs/promises';
import { createServer } from 'node:http';
import { tmpdir } from 'node:os';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

// Worker processing of a scheduled Community model with a cover image, using fake transport only.
// The connector runs as a child process; its fake socket appends each WhatsApp call to a local file,
// so the test can count what the worker really did. Dispatch is allowed by a local signed guard.
if (process.env.MCP_ISOLATED_CONNECTOR_TEST !== '1') throw new Error('Isolated connector test only.');
const dependencies = process.env.MCP_CONNECTOR_DEPENDENCIES;
if (!dependencies) throw new Error('Missing isolated connector dependencies.');
const source = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const root = await mkdtemp(join(tmpdir(), 'grupizo-model-worker-'));
const connector = join(root, 'whatsapp-connector');
const storage = join(root, 'storage', 'whatsapp-broadcasts');
const callsFile = join(root, 'transport-calls.jsonl');
const token = 'model-worker-' + 'b'.repeat(48);
const connectionId = 'model-worker-connection';
const communityId = '120363400000000000@g.us';
let child;
let output = '';
let callback;
let guard;
let guardRequests = 0;
const readCalls = async () => {
  try {
    return (await readFile(callsFile, 'utf8')).split('\n').filter(Boolean).map(line => JSON.parse(line));
  } catch {
    return [];
  }
};
const count = async (kind) => (await readCalls()).filter(call => call.kind === kind).length;
const waitFor = async (check, label) => {
  const end = Date.now() + 60_000;
  while (Date.now() < end) {
    try { if (await check()) return; } catch { /* startup or pending */ }
    await new Promise(resolveWait => setTimeout(resolveWait, 100));
  }
  throw new Error(`${label} timed out: ${output}`);
};
const stop = async () => {
  if (!child || child.exitCode !== null || child.signalCode !== null) return;
  const stopped = new Promise(resolveStop => child.once('exit', resolveStop));
  child.kill('SIGKILL');
  await stopped;
};
let port;
const request = (path, method = 'GET', body) => fetch(`http://127.0.0.1:${port}/connections/${connectionId}/${path}`, {
  method, headers: { Authorization: `Bearer ${token}`, 'Content-Type': 'application/json' },
  body: body === undefined ? undefined : JSON.stringify(body), signal: AbortSignal.timeout(5000),
});
const start = async () => {
  child = spawn(process.execPath, ['src/server.mjs'], { cwd: connector, stdio: ['ignore', 'pipe', 'pipe'], env: {
    ...process.env, WHATSAPP_AUTH_DIR: join(root, 'auth'), WHATSAPP_CONNECTOR_API_TOKEN: token,
    WHATSAPP_CONNECTOR_CALLBACK_TOKEN: token, WHATSAPP_CONNECTOR_PORT: String(port),
    WHATSAPP_CONNECTOR_HOST: '127.0.0.1', REDIS_URL: '', WHATSAPP_REQUIRE_REDIS_LOCKS: 'false',
    WHATSAPP_CONNECTOR_DISPATCH_GUARD_URL: `http://127.0.0.1:${guard.address().port}/guard`,
    WHATSAPP_CONNECTOR_CALLBACK_URL: `http://127.0.0.1:${callback.address().port}/callback`,
  } });
  child.stdout.on('data', data => { output += data; });
  child.stderr.on('data', data => { output += data; });
  await waitFor(async () => (await request('community-template-operations/none-check')).status !== 0, 'connector health');
};

try {
  await mkdir(connector, { recursive: true });
  await mkdir(storage, { recursive: true });
  await cp(join(source, 'src'), join(connector, 'src'), { recursive: true });

  // Local signed dispatch guard: allows only requests carrying a valid HMAC for the shared token.
  guard = createServer(async (incoming, response) => {
    let body = '';
    for await (const chunk of incoming) body += chunk;
    guardRequests += 1;
    const valid = incoming.headers['x-grupizo-signature'] === createHmac('sha256', token).update(body).digest('hex');
    response.writeHead(200, { 'Content-Type': 'application/json' });
    response.end(JSON.stringify({ allowed: valid }));
  });
  await new Promise(done => guard.listen(0, '127.0.0.1', done));
  callback = createServer((incoming, response) => { incoming.resume(); response.writeHead(204); response.end(); });
  await new Promise(done => callback.listen(0, '127.0.0.1', done));
  const probe = createServer();
  await new Promise(done => probe.listen(0, '127.0.0.1', done));
  port = probe.address().port;
  await new Promise(done => probe.close(done));

  // Fake transport: the socket records each WhatsApp call to disk instead of calling WhatsApp.
  const stateFile = join(connector, 'src', 'connector', 'state.mjs');
  const stateSource = await readFile(stateFile, 'utf8');
  const anchor = 'const sessions = new Map();';
  assert.equal(stateSource.split(anchor).length, 2);
  // state.mjs does not import appendFile, so the recorder loads it itself; otherwise each call would throw.
  const record = `async (kind, data) => (await import('node:fs/promises')).appendFile(${JSON.stringify(callsFile)}, JSON.stringify({ kind, ...data }) + '\\n')`;
  await writeFile(stateFile, stateSource.replace(anchor, `${anchor}\nconst recordTransport = ${record};\nsessions.set(${JSON.stringify(connectionId)}, {
    status: 'connected', socket: {
      communityUpdateSubject: async (id, name) => recordTransport('subject', { id, name }),
      groupUpdateDescription: async (id, description) => recordTransport('description', { id, description }),
      updateProfilePicture: async (id, bytes) => recordTransport('picture', { id, sha256: (await import('node:crypto')).createHash('sha256').update(bytes).digest('hex') }),
      sendMessage: async () => { throw new Error('External transport forbidden'); },
    }
  });`));
  await writeFile(join(connector, 'package.json'), '{"type":"module"}');
  await symlink(dependencies, join(connector, 'node_modules'), 'dir');

  // Cover image in the PHP managed-media folder, with its approved hash.
  const coverDirectory = join(root, 'storage', 'app', 'managed-media', 'campaign-community-uploads');
  await mkdir(coverDirectory, { recursive: true });
  const coverPath = join(coverDirectory, 'capa-sintetica.png');
  // Must be a decodable image: the worker decodes the cover before transport (generateProfilePicture).
  const coverBytes = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==', 'base64');
  await writeFile(coverPath, coverBytes);
  const coverSha256 = createHash('sha256').update(coverBytes).digest('hex');
  const operationId = 'model-worker-' + randomUUID();
  const payload = { operationId, scheduledAt: new Date(Date.now() + 8_000).toISOString(),
    targets: [{ communityId, communityName: 'Nome de teste' }], communityDescription: 'Descrição de teste',
    picturePath: coverPath, pictureSha256: coverSha256 };

  await start();
  const scheduled = await request('community-template-updates/schedule', 'POST', payload);
  assert.equal(scheduled.status, 202, 'Cover scheduling must be accepted');
  const job = await scheduled.json();

  // The worker must dispatch by itself when the scheduled time is reached: no manual trigger here.
  await waitFor(async () => {
    const receipt = await (await request('community-template-operations/' + operationId)).json();
    return receipt.status === 'completed' || receipt.status === 'unconfirmed' || receipt.status === 'failed';
  }, 'worker processing');
  const receipt = await (await request('community-template-operations/' + operationId)).json();
  assert.equal(receipt.status, 'completed', `Worker must complete the cover job; receipt=${JSON.stringify(receipt)} connector=${output.slice(-1500)}`);
  assert.equal(receipt.jobId, job.jobId);
  assert.ok(guardRequests >= 1, 'Dispatch must pass through the signed guard');
  const calls = await readCalls();
  assert.equal(calls.filter(call => call.kind === 'subject').length, 1, 'One subject update per community');
  assert.equal(calls.filter(call => call.kind === 'description').length, 1, 'One description update per community');
  const pictureCalls = calls.filter(call => call.kind === 'picture');
  assert.equal(pictureCalls.length, 1, 'One cover update per community');
  assert.equal(pictureCalls[0].sha256, coverSha256, 'The cover sent must be the approved bytes');
  console.log('WORKER_COMPLETED', receipt.status, 'calls', calls.length);

  // Restart and replay the same request: no new job, no second transport call.
  await stop();
  await start();
  const replay = await request('community-template-updates/schedule', 'POST', payload);
  assert.equal(replay.status, 202);
  assert.equal((await replay.json()).jobId, job.jobId, 'Replay must return the same job');
  await new Promise(done => setTimeout(done, 10_000));
  assert.equal(await count('subject'), 1, 'No duplicate subject after restart');
  assert.equal(await count('description'), 1, 'No duplicate description after restart');
  assert.equal(await count('picture'), 1, 'No duplicate cover after restart');
  assert.equal((await (await request('community-template-operations/' + operationId)).json()).status, 'completed');
  console.log('WORKER_NO_DUPLICATE after restart and replay');

  // Rejection before reservation: a file outside the managed folder is refused, no job is created.
  const jobsBefore = JSON.parse(await readFile(join(storage, 'community-model-updates.json'), 'utf8')).length;
  const outsideDirectory = join(root, 'storage', 'campaign-group-uploads');
  await mkdir(outsideDirectory, { recursive: true });
  const outsidePath = join(outsideDirectory, 'fora.png');
  await writeFile(outsidePath, coverBytes);
  const rejected = await request('community-template-updates/schedule', 'POST', { ...payload,
    operationId: 'model-worker-outside-' + randomUUID(), picturePath: outsidePath });
  const rejectedBody = await rejected.json();
  assert.equal(rejected.status, 422);
  assert.equal(rejectedBody.code, 'MODEL_REJECTED_BEFORE_RESERVATION');
  assert.equal(JSON.parse(await readFile(join(storage, 'community-model-updates.json'), 'utf8')).length, jobsBefore, 'Rejected request must not reserve a job');
  console.log('REJECTED_BEFORE_RESERVATION 422', rejectedBody.code);
  console.log('Scheduled model worker: fake-transport processing, signed dispatch, no duplicate after restart, pre-reservation rejection OK');
} finally {
  await stop();
  if (callback) await new Promise(done => callback.close(done));
  if (guard) await new Promise(done => guard.close(done));
  await rm(root, { recursive: true, force: true });
}
