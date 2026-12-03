import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { createHash, randomUUID } from 'node:crypto';
import { createServer } from 'node:http';
import { cp, mkdir, mkdtemp, readFile, rm, symlink, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { runInNewContext } from 'node:vm';
import { broadcastContentRevision } from '../src/services/whatsapp/broadcast-content-revision.mjs';

if (process.env.MCP_ISOLATED_CONNECTOR_TEST !== '1') throw new Error('Isolated connector test only.');
const dependencies = process.env.MCP_CONNECTOR_DEPENDENCIES;
if (!dependencies) throw new Error('Missing isolated connector dependencies.');
const source = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const root = await mkdtemp(join(tmpdir(), 'grupizo-content-edit-'));
const connector = join(root, 'whatsapp-connector');
const storage = join(root, 'storage', 'whatsapp-broadcasts');
const mediaDirectory = join(root, 'storage', 'campaign-message-uploads');
const token = 'content-edit-' + 'a'.repeat(48);
const connectionId = 'content-edit-connection';
const jobId = randomUUID();
assert.equal(broadcastContentRevision({ message: 'Imagem', imagePath: '/php/storage/campaign-message-uploads/immutable.png' }),
  broadcastContentRevision({ message: 'Imagem', imagePath: '/node/storage/campaign-message-uploads/immutable.png' }),
  'Shared storage mount roots must not change the content revision.');
let child;
let callback;
let output = '';
const waitFor = async (check) => {
  const end = Date.now() + 15000;
  while (Date.now() < end) {
    try { if (await check()) return; } catch { /* startup */ }
    await new Promise(resolveWait => setTimeout(resolveWait, 30));
  }
  throw new Error('Content edit checkpoint timed out: ' + output);
};
const stop = async () => {
  // A child killed by a signal has exitCode null; its exit event already fired, so waiting again hangs forever.
  if (!child || child.exitCode !== null || child.signalCode !== null) return;
  const stopped = new Promise(resolveStop => child.once('exit', resolveStop));
  child.kill('SIGKILL');
  await stopped;
};
try {
  await mkdir(connector, { recursive: true });
  await mkdir(storage, { recursive: true });
  await mkdir(mediaDirectory, { recursive: true });
  await cp(join(source, 'src'), join(connector, 'src'), { recursive: true });
  // Declarations end where the next top-level one starts, exported or not.
  const declarationEnd = (text, name, from) => {
    const match = new RegExp(`\\n(?:export )?const ${name} =`).exec(text.slice(from));
    return match ? from + match.index : -1;
  };
  const sendSource = await readFile(join(connector, 'src', 'connector', 'broadcast-send.mjs'), 'utf8');
  const sendStart = sendSource.indexOf('const sendCommunityBroadcast = async');
  const sendEnd = declarationEnd(sendSource, 'validateDirectContactBroadcast', sendStart);
  let unintendedSend = 0;
  const checkedSend = runInNewContext(sendSource.slice(sendStart,sendEnd)+'\nsendCommunityBroadcast;', {
    validateBroadcast: payload => ({ ...payload, routes: [] }), normalizeBroadcastRoutes: () => [],
    readCampaignMessageImage: async () => Buffer.from('changed-after-queue'),
    readCampaignVoiceNote: async () => null, createHash,
    resolveBroadcastSender: () => { unintendedSend++; throw new Error('Unexpected transport'); },
  });
  await assert.rejects(checkedSend(connectionId,{ communityIds: ['fixture@g.us'], message: 'Image',
    imagePath: 'fixture.png', audioPath: null, mediaSha256: '0'.repeat(64) }), /Approved broadcast media changed/);
  assert.equal(unintendedSend,0);
  // Execute the real dispatcher with a barrier at the guard response. A media
  // hash read can be in progress without having changed the job revision yet.
  const scheduleSource = await readFile(join(connector, 'src', 'connector', 'broadcast-schedule.mjs'), 'utf8');
  const dispatchStart = scheduleSource.indexOf('const dispatchScheduledBroadcast = async (jobId) => {');
  const dispatchEnd = declarationEnd(scheduleSource, 'scheduleStoredBroadcast', dispatchStart);
  assert.ok(dispatchStart >= 0 && dispatchEnd > dispatchStart);
  let releaseGuard;
  const mutations = new Set();
  const raceJob = { status: 'scheduled', scheduledAt: 'future', revision: 0 };
  const dispatcher = runInNewContext(scheduleSource.slice(dispatchStart, dispatchEnd)
    + '\ndispatchScheduledBroadcast;', {
    scheduledBroadcasts: new Map([[jobId, raceJob]]), scheduledBroadcastMutations: mutations,
    clearScheduledBroadcastTimer: () => {},
    dispatchAllowed: () => new Promise(resolveGuard => { releaseGuard = resolveGuard; }),
    persistAndNotifyBroadcast: () => { throw new Error('Dispatch crossed content mutation fence'); },
  });
  const racingDispatch = dispatcher(jobId);
  mutations.add(jobId);
  releaseGuard(true);
  await racingDispatch;
  assert.equal(raceJob.status, 'scheduled');
  const stateFile = join(connector, 'src', 'connector', 'state.mjs');
  const stateSource = await readFile(stateFile, 'utf8');
  const anchor = 'const sessions = new Map();';
  assert.equal(stateSource.split(anchor).length, 2);
  await writeFile(stateFile, stateSource.replace(anchor, `${anchor}\nsessions.set(${JSON.stringify(connectionId)}, {
    status: 'connected', socket: { sendMessage: async () => { throw new Error('External transport forbidden'); } }
  });\nsessions.set('route-alternate-sender', {
    status: 'connected', socket: { sendMessage: async () => { throw new Error('External transport forbidden'); } }
  });`));
  await writeFile(join(connector, 'package.json'), '{"type":"module"}');
  await symlink(dependencies, join(connector, 'node_modules'), 'dir');
  const scheduledAt = new Date(Date.now() + 3600_000).toISOString();
  await writeFile(join(storage, 'scheduled.json'), JSON.stringify([{
    id: jobId, connectionId, communityIds: ['120363400000000000@g.us'], routes: [],
    message: 'Original', imagePath: null, audioPath: null, poll: null, disableReplies: false,
    status: 'scheduled', revision: 0, scheduledAt, attempts: 0, maxAttempts: 1, results: [],
    createdAt: new Date().toISOString(), updatedAt: new Date().toISOString(),
  }]));
  const probe = createServer();
  await new Promise(done => probe.listen(0, '127.0.0.1', done));
  const port = probe.address().port;
  await new Promise(done => probe.close(done));
  callback = createServer((request, response) => { request.resume(); response.writeHead(204); response.end(); });
  await new Promise(done => callback.listen(0, '127.0.0.1', done));
  const callbackPort = callback.address().port;
  const request = (method = 'GET', body) => fetch(`http://127.0.0.1:${port}/connections/${connectionId}/broadcasts/${jobId}`, {
    method, headers: { Authorization: `Bearer ${token}`, 'Content-Type': 'application/json' },
    body: body === undefined ? undefined : JSON.stringify(body), signal: AbortSignal.timeout(5000),
  });
  const start = async () => {
    child = spawn(process.execPath, ['src/server.mjs'], { cwd: connector, stdio: ['ignore', 'pipe', 'pipe'], env: {
      ...process.env, WHATSAPP_AUTH_DIR: join(root, 'auth'), WHATSAPP_CONNECTOR_API_TOKEN: token,
      WHATSAPP_CONNECTOR_CALLBACK_TOKEN: token, WHATSAPP_CONNECTOR_PORT: String(port),
      WHATSAPP_CONNECTOR_HOST: '127.0.0.1', REDIS_URL: '', WHATSAPP_REQUIRE_REDIS_LOCKS: 'false',
      WHATSAPP_CONNECTOR_DISPATCH_GUARD_URL: 'http://127.0.0.1:1/no-dispatch',
      WHATSAPP_CONNECTOR_CALLBACK_URL: `http://127.0.0.1:${callbackPort}/callback`,
    } });
    child.stdout.on('data', data => { output += data; });
    child.stderr.on('data', data => { output += data; });
    await waitFor(async () => (await request()).ok);
  };
  await start();
  const initial = await (await request()).json();
  const poll = { question: 'Teste?', options: ['A', 'B'], selectableCount: 1 };
  const edit = { editOperationId: 'mcp-schedule-edit-' + 'a'.repeat(48), expectedRevision: 0,
    expectedContentRevision: initial.contentRevision, scheduledAt, message: 'Teste?', disableReplies: false,
    content: { imagePath: null, audioPath: null, poll, mediaSha256: null } };
  const responses = await Promise.all([request('PATCH', edit), request('PATCH', edit)]);
  assert.ok(responses.some(response => response.status === 200));
  assert.ok(responses.every(response => [200, 409].includes(response.status)));
  await stop();
  await start();
  const restored = await (await request()).json();
  assert.equal(restored.id, jobId);
  assert.equal(restored.revision, 1);
  assert.equal(restored.lastEditOperationId, edit.editOperationId);
  assert.notEqual(restored.contentRevision, initial.contentRevision);
  assert.equal((await request('PATCH', edit)).status, 200, 'Replay after restart must use durable receipt.');
  assert.equal((await request('PATCH', { ...edit, content: { ...edit.content,
    poll: { ...poll, options: ['A', 'C'] } } })).status, 409);
  assert.equal((await request('PATCH', { ...edit, editOperationId: 'mcp-schedule-edit-' + 'b'.repeat(48) })).status, 409);
  const bytes = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Wl0WgAAAABJRU5ErkJggg==', 'base64');
  const imagePath = join(mediaDirectory, 'test.png');
  await writeFile(imagePath, bytes);
  const imageEdit = { ...edit, editOperationId: 'mcp-schedule-edit-' + 'c'.repeat(48),
    expectedRevision: 1, expectedContentRevision: restored.contentRevision, message: 'Imagem',
    content: { imagePath, audioPath: null, poll: null, mediaSha256: '0'.repeat(64) } };
  assert.equal((await request('PATCH', imageEdit)).status, 409, 'Media hash mismatch must not change job.');
  assert.equal((await (await request()).json()).revision, 1);
  imageEdit.content.mediaSha256 = createHash('sha256').update(bytes).digest('hex');
  const changed = await request('PATCH', imageEdit);
  assert.equal(changed.status, 200, await changed.text());
  await stop();
  await start();
  const after = await (await request()).json();
  assert.equal(after.revision, 2);
  for (let index = 0; index < 3; index++) assert.deepEqual(await (await request()).json(), after);
  const persisted = JSON.parse(await readFile(join(storage, 'scheduled.json'), 'utf8'));
  assert.equal(persisted[0].imagePath, imagePath);
  assert.equal(persisted[0].mediaSha256, imageEdit.content.mediaSha256);
  assert.equal(persisted[0].status, 'scheduled');
  assert.equal(persisted[0].attempts, 0);
  assert.deepEqual(persisted[0].results, []);
  const queueOperation = 'rich-broadcast-' + randomUUID();
  const queuePayload = { operationId: queueOperation, communityIds: ['120363400000000000@g.us'],
    message: 'Imagem', imagePath, audioPath: null, disableReplies: false, mediaSha256: imageEdit.content.mediaSha256 };
  const queueRequest = (body) => fetch(`http://127.0.0.1:${port}/connections/${connectionId}/broadcasts/queue`, {
    method: 'POST', headers: { Authorization: `Bearer ${token}`, 'Content-Type': 'application/json' }, body: JSON.stringify(body) });
  assert.equal((await queueRequest({ ...queuePayload, mediaSha256: '0'.repeat(64) })).status, 409);
  const queuedResponse = await queueRequest(queuePayload);
  assert.equal(queuedResponse.status, 202);
  const queued = await queuedResponse.json();
  await stop(); await start();
  assert.equal((await (await queueRequest(queuePayload)).json()).jobId, queued.jobId);
  assert.equal((await queueRequest({ ...queuePayload, mediaSha256: '1'.repeat(64) })).status, 409);
  const richPersisted = JSON.parse(await readFile(join(storage, 'scheduled.json'), 'utf8'));
  assert.equal(richPersisted.find(job => job.id === queued.jobId).mediaSha256, queuePayload.mediaSha256);
  const scheduledPayload = { ...queuePayload, operationId: 'scheduled-media-' + randomUUID(), scheduledAt };
  const scheduleRequest = (body) => fetch(`http://127.0.0.1:${port}/connections/${connectionId}/broadcasts/schedule`, {
    method: 'POST', headers: { Authorization: `Bearer ${token}`, 'Content-Type': 'application/json' }, body: JSON.stringify(body) });
  assert.equal((await scheduleRequest({ ...scheduledPayload, mediaSha256: '0'.repeat(64) })).status, 409);
  const scheduledResponse = await scheduleRequest(scheduledPayload);
  assert.equal(scheduledResponse.status, 202);
  const scheduledMedia = await scheduledResponse.json();
  await stop(); await start();
  assert.equal((await (await scheduleRequest(scheduledPayload)).json()).jobId, scheduledMedia.jobId);
  assert.equal((await scheduleRequest({ ...scheduledPayload, mediaSha256: '1'.repeat(64) })).status, 409);
  const scheduledPersisted = JSON.parse(await readFile(join(storage, 'scheduled.json'), 'utf8'));
  assert.equal(scheduledPersisted.find(job => job.id === scheduledMedia.jobId).mediaSha256, scheduledPayload.mediaSha256);
  // Exercise the real PATCH implementation with immutable rich content and new
  // routing, then kill/restart the connector before observing the receipt.
  for (const format of ['image', 'poll']) {
    if (format === 'poll') {
      const current = await (await request()).json();
      const response = await request('PATCH', { ...edit, editOperationId: 'mcp-schedule-edit-' + 'd'.repeat(48),
        expectedRevision: current.revision, expectedContentRevision: current.contentRevision });
      assert.equal(response.status, 200, await response.text());
    }
    const beforeRoute = await (await request()).json();
    const routeEdit = { editOperationId: 'mcp-schedule-edit-' + (format === 'image' ? 'e' : 'f').repeat(48),
      expectedRevision: beforeRoute.revision, expectedContentRevision: beforeRoute.contentRevision,
      scheduledAt, message: format === 'image' ? 'Imagem' : 'Teste?', disableReplies: false,
      content: format === 'image' ? imageEdit.content : edit.content,
      communityIds: ['120363400000000001@g.us'],
      routes: [{ communityId: '120363400000000001@g.us', connectionId: 'route-alternate-sender', strictSender: true }] };
    const responses = await Promise.all([request('PATCH', routeEdit), request('PATCH', routeEdit)]);
    assert.ok(responses.some(response => response.status === 200));
    assert.ok(responses.every(response => [200, 409].includes(response.status)));
    await stop(); await start();
    const recoveredRoute = await (await request()).json();
    assert.equal(recoveredRoute.id, jobId);
    assert.equal(recoveredRoute.contentRevision, beforeRoute.contentRevision);
    assert.equal(recoveredRoute.revision, beforeRoute.revision + 1);
    assert.equal(recoveredRoute.lastEditOperationId, routeEdit.editOperationId);
    assert.deepEqual(recoveredRoute.communityIds, routeEdit.communityIds);
    assert.equal(recoveredRoute.routes[0].connectionId, 'route-alternate-sender');
    assert.equal((await request('PATCH', routeEdit)).status, 200);
    assert.equal((await request('PATCH', { ...routeEdit, communityIds: ['120363400000000002@g.us'],
      routes: [{ communityId: '120363400000000002@g.us', connectionId, strictSender: true }] })).status, 409);
    for (let count = 0; count < 3; count++) assert.deepEqual(await (await request()).json(), recoveredRoute);
    const jobs = JSON.parse(await readFile(join(storage, 'scheduled.json'), 'utf8'));
    const originalJob = jobs.find(job => job.id === jobId);
    assert.equal(originalJob.attempts, 0); assert.deepEqual(originalJob.results, []);
  }
  const modelRequest = (path, method = 'GET', body) => fetch(`http://127.0.0.1:${port}/connections/${connectionId}/${path}`, {
    method, headers: { Authorization: `Bearer ${token}`, 'Content-Type': 'application/json' },
    body: body === undefined ? undefined : JSON.stringify(body), signal: AbortSignal.timeout(5000),
  });
  const modelPayload = { operationId: 'model-test-' + randomUUID(), scheduledAt,
    targets: [{ communityId: '120363400000000000@g.us', communityName: 'Nome de teste' }],
    communityDescription: 'Descrição de teste', picturePath: null };
  const modelResponses = await Promise.all([modelRequest('community-template-updates/schedule', 'POST', modelPayload),
    modelRequest('community-template-updates/schedule', 'POST', modelPayload)]);
  assert.deepEqual(modelResponses.map(response => response.status), [202, 202]);
  const modelA = await modelResponses[0].json();
  const modelB = await modelResponses[1].json();
  assert.equal(modelA.jobId, modelB.jobId);
  assert.equal((await modelRequest('community-template-updates/schedule', 'POST', {
    ...modelPayload, communityDescription: 'Alterada sem nova operação',
  })).status, 409);
  await stop();
  await start();
  const recovered = await (await modelRequest('community-template-operations/' + modelPayload.operationId)).json();
  assert.equal(recovered.jobId, modelA.jobId);
  assert.equal(recovered.status, 'scheduled');
  assert.equal((await (await modelRequest('community-template-updates/schedule', 'POST', modelPayload)).json()).jobId, modelA.jobId);
  await stop();
  const modelStorage = join(storage, 'community-model-updates.json');
  const models = JSON.parse(await readFile(modelStorage, 'utf8'));
  assert.equal(models.length, 1);
  models[0].status = 'completed'; // Fictitious terminal evidence, never a WhatsApp call.
  models[0].completedAt = new Date().toISOString();
  await writeFile(modelStorage, JSON.stringify(models));
  await start();
  const terminal = await (await modelRequest('community-template-operations/' + modelPayload.operationId)).json();
  assert.equal(terminal.status, 'completed', 'Terminal receipt was pruned after acknowledgement');
  assert.equal((await (await modelRequest('community-template-updates/schedule', 'POST', modelPayload)).json()).jobId, modelA.jobId);
  assert.equal(JSON.parse(await readFile(modelStorage, 'utf8')).length, 1);
  const immediatePayload = { ...modelPayload, operationId: 'model-now-' + randomUUID(), scheduledAt: 'immediate' };
  const immediateResponse = await modelRequest('community-template-updates/schedule', 'POST', immediatePayload);
  assert.equal(immediateResponse.status, 202);
  const immediate = await immediateResponse.json();
  assert.ok(Date.parse(immediate.scheduledAt) > Date.now());
  assert.equal((await modelRequest('community-template-updates/' + immediate.jobId, 'DELETE')).status, 200);
  await stop();
  await start();
  const immediateReplay = await (await modelRequest('community-template-updates/schedule', 'POST', immediatePayload)).json();
  assert.equal(immediateReplay.jobId, immediate.jobId);
  assert.equal(immediateReplay.status, 'cancelled');
  assert.equal((await modelRequest('community-template-updates/schedule', 'POST', {
    ...immediatePayload, scheduledAt,
  })).status, 409, 'Changing immediate intent to a scheduled date reused the approval identity');
  console.log('Scheduled content: same job, concurrent edits, restart, lost response replay, stale revisions, media hash and read-only status OK');
  // Cover image in the PHP managed-media folder, with the approved picture hash: must be accepted (202),
  // recovered by operation id, and a file in another upload folder must be refused (422).
  const coverDirectory = join(root, "storage", "app", "managed-media", "campaign-community-uploads");
  await mkdir(coverDirectory, { recursive: true });
  const coverPath = join(coverDirectory, "capa-sintetica.png");
  const coverBytes = Buffer.from("capa-sintetica-png");
  await writeFile(coverPath, coverBytes);
  const coverSha256 = createHash("sha256").update(coverBytes).digest("hex");
  const coverPayload = { ...modelPayload, operationId: "model-cover-" + randomUUID(), picturePath: coverPath,
    pictureSha256: coverSha256, scheduledAt: new Date(Date.now() + 3600_000).toISOString() };
  const coverResponse = await modelRequest("community-template-updates/schedule", "POST", coverPayload);
  console.log("COVER_SCHEDULE_STATUS", coverResponse.status, await coverResponse.clone().text());
  assert.equal(coverResponse.status, 202, "Scheduling with a managed cover must be accepted");
  const coverJob = await coverResponse.json();
  const coverReceipt = await (await modelRequest("community-template-operations/" + coverPayload.operationId)).json();
  assert.equal(coverReceipt.jobId, coverJob.jobId);
  assert.equal(coverReceipt.status, "scheduled");
  const outsideDirectory = join(root, "storage", "campaign-group-uploads");
  await mkdir(outsideDirectory, { recursive: true });
  const outsidePath = join(outsideDirectory, "fora.png");
  await writeFile(outsidePath, coverBytes);
  const outsideResponse = await modelRequest("community-template-updates/schedule", "POST", { ...coverPayload,
    operationId: "model-outside-" + randomUUID(), picturePath: outsidePath });
  assert.equal(outsideResponse.status, 422, "A file in another upload folder must be refused");
  // Receipt persistence check for the cover job (NOT worker processing): the test writes a completed status into the
  // stored file, so it proves only that the connector reloads a completed receipt and keeps one job. It does not prove
  // that the worker sends, nor the absence of duplication in the worker. Stop the connector, mark the stored job completed with fictitious
  // evidence (the socket above forbids WhatsApp transport), restart and check the receipt keeps the approved hash.
  await stop();
  const coverModels = JSON.parse(await readFile(modelStorage, "utf8"));
  const coverRecord = coverModels.find(job => job.id === coverJob.jobId);
  assert.ok(coverRecord, "Cover job must be persisted before processing");
  assert.equal(coverRecord.pictureSha256, coverSha256, "Stored job must keep the approved cover hash");
  coverRecord.status = "completed";
  coverRecord.completedAt = new Date().toISOString();
  await writeFile(modelStorage, JSON.stringify(coverModels));
  await start();
  const coverTerminal = await (await modelRequest("community-template-operations/" + coverPayload.operationId)).json();
  assert.equal(coverTerminal.status, "completed", "Cover job must reach a terminal receipt");
  assert.equal(coverTerminal.jobId, coverJob.jobId);
  assert.equal(JSON.parse(await readFile(modelStorage, "utf8")).filter(job => job.id === coverJob.jobId).length, 1, "No duplicate cover job");
  console.log("COVER_RECEIPT_PERSISTED", coverTerminal.status, coverTerminal.jobId);
  await stop();
  console.log('Scheduled model identity: concurrent reservation, restart, GET-only lookup, changed parameters and retained terminal receipt OK');
} finally {
  await stop();
  if (callback) await new Promise(done => callback.close(done));
  await rm(root, { recursive: true, force: true });
}
