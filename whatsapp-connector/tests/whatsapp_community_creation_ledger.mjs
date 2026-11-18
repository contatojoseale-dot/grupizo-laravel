import assert from 'node:assert/strict';
import { mkdtemp, rm, readFile, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { PersistentCommunityCreationLedger } from '../src/infrastructure/persistent-community-creation-ledger.mjs';

const directory = await mkdtemp(join(tmpdir(), 'grupizo-community-ledger-'));
const path = join(directory, 'community-creation-ledger.json');
const connection = 'test-connection';
const createdKey = 'a'.repeat(32);
const uncertainKey = 'b'.repeat(32);
const interruptedKey = 'c'.repeat(32);
const partialKey = 'd'.repeat(32);
const concurrentKey = 'e'.repeat(32);
const payload = { communityName: 'Comunidade de teste', settings: { locked: true, announce: false } };
let calls = 0;

try {
  const ledger = new PersistentCommunityCreationLedger(path);
  await ledger.restore();
  const first = await ledger.execute(connection, createdKey, payload, async (checkpoint, markStep) => {
    calls++;
    await checkpoint('12345678@g.us');
    await markStep('settings', 'in_flight');
    await markStep('settings', 'confirmed');
    await markStep('metadata', 'in_flight');
    await markStep('metadata', 'confirmed');
    return { communityId: '12345678@g.us', warnings: ['picture pending'], groupCreationPermission: { requestedMode: 'admins_only' } };
  });
  assert.equal(first.status, 'created');
  assert.equal(first.steps.settings, 'confirmed');
  assert.equal(first.communityId, '12345678@g.us');
  assert.equal((await ledger.execute(connection, createdKey,
    { settings: { announce: false, locked: true }, communityName: 'Comunidade de teste' }, async () => { calls++; })).communityId,
  '12345678@g.us');
  assert.equal(calls, 1);
  await assert.rejects(() => ledger.execute(connection, createdKey, { name: 'Outro destino' }, async () => { calls++; }),
    (error) => error.statusCode === 409);
  const restarted = new PersistentCommunityCreationLedger(path);
  await restarted.restore();
  assert.equal((await restarted.execute(connection, createdKey, payload, async () => { calls++; })).status, 'created');
  assert.equal(calls, 1);

  assert.equal((await restarted.execute(connection, uncertainKey, payload, async () => {
    calls++;
    throw new Error('Lost response after external creation');
  })).status, 'uncertain');
  const afterFailureRestart = new PersistentCommunityCreationLedger(path);
  await afterFailureRestart.restore();
  assert.equal(afterFailureRestart.get(connection, uncertainKey).status, 'uncertain');
  assert.equal((await afterFailureRestart.execute(connection, uncertainKey, payload, async () => { calls++; })).status, 'uncertain');
  assert.equal(calls, 2, 'An uncertain creation was repeated after restart.');

  let started;
  const startedPromise = new Promise((resolve) => { started = resolve; });
  void afterFailureRestart.execute(connection, interruptedKey, payload, async () => {
    calls++;
    started();
    return new Promise(() => {});
  });
  await startedPromise;
  assert.equal(afterFailureRestart.get(connection, interruptedKey).status, 'in_flight');
  const afterInterruptedRestart = new PersistentCommunityCreationLedger(path);
  await afterInterruptedRestart.restore();
  assert.equal(afterInterruptedRestart.get(connection, interruptedKey).status, 'uncertain');
  assert.equal((await afterInterruptedRestart.execute(connection, interruptedKey, payload, async () => { calls++; })).status,
    'uncertain');
  assert.equal(calls, 3, 'Interrupted creation was repeated after restart.');
  assert.equal((await afterInterruptedRestart.execute(connection, partialKey, payload, async (checkpoint) => {
    calls++;
    await checkpoint('87654321@g.us');
    throw new Error('Picture update failed after community creation');
  })).status, 'external_created');
  const afterPartialRestart = new PersistentCommunityCreationLedger(path);
  await afterPartialRestart.restore();
  assert.equal(afterPartialRestart.get(connection, partialKey).externalCommunityId, '87654321@g.us');
  assert.equal(afterPartialRestart.get(connection, partialKey).communityId, null);
  assert.equal(afterPartialRestart.get(connection, partialKey).steps.metadata, 'pending');
  assert.equal((await afterPartialRestart.execute(connection, partialKey, payload, async () => { calls++; })).status,
    'external_created');
  assert.equal(calls, 4, 'Partially configured creation was repeated after restart.');
  let releaseCreate;
  const createHeld = new Promise((resolve) => { releaseCreate = resolve; });
  let notifyCreate;
  const createStarted = new Promise((resolve) => { notifyCreate = resolve; });
  const firstConcurrent = afterPartialRestart.execute(connection, concurrentKey, payload, async (checkpoint, markStep) => {
    calls++;
    notifyCreate();
    await createHeld;
    await checkpoint('99887766@g.us');
    await markStep('settings', 'confirmed');
    await markStep('metadata', 'confirmed');
    return { communityId: '99887766@g.us' };
  });
  await createStarted;
  assert.equal(afterPartialRestart.get(connection, concurrentKey).status, 'in_flight');
  const secondConcurrent = await afterPartialRestart.execute(connection, concurrentKey, payload, async () => { calls++; });
  assert.equal(secondConcurrent.status, 'in_flight');
  assert.equal(calls, 5, 'Concurrent requests started a second Community creation.');
  releaseCreate();
  assert.equal((await firstConcurrent).status, 'created');
  assert.equal(afterPartialRestart.get(connection, concurrentKey).communityId, '99887766@g.us');
  const pictureKey = 'f'.repeat(32);
  const picturePending = await afterPartialRestart.execute(connection, pictureKey,
    { ...payload, picturePath: 'managed-picture.png' }, async (checkpoint, markStep) => {
      calls++;
      await checkpoint('77889900@g.us');
      await markStep('picture', 'in_flight');
      await markStep('picture', 'uncertain');
      await markStep('settings', 'confirmed');
      await markStep('metadata', 'confirmed');
      return { communityId: '77889900@g.us', warnings: ['picture uncertain'] };
    });
  assert.equal(picturePending.status, 'external_created');
  assert.equal(picturePending.steps.picture, 'uncertain');
  const afterPictureRestart = new PersistentCommunityCreationLedger(path);
  await afterPictureRestart.restore();
  assert.equal(afterPictureRestart.get(connection, pictureKey).steps.picture, 'uncertain');
  assert.equal(afterPictureRestart.get(connection, pictureKey).externalCommunityId, '77889900@g.us');
  const metadataKey = '1'.repeat(32);
  const metadataPayload = { communityName: 'Modelo #1', communityDescription: 'Descrição', picturePath: null, settings: null };
  const pendingMetadata = await afterPictureRestart.execute(connection, metadataKey, metadataPayload,
    async (checkpoint, markStep) => {
      calls++;
      await checkpoint('88776655@g.us');
      await markStep('metadata', 'uncertain');
      return { communityId: '88776655@g.us' };
    });
  assert.equal(pendingMetadata.status, 'external_created');
  const stale = await afterPictureRestart.reconcileMetadata(connection, metadataKey,
    { communityId: '88776655@g.us', subject: 'Modelo antigo', description: 'Descrição' });
  assert.equal(stale.status, 'external_created', 'Stale metadata must not confirm creation.');
  const reconciled = await afterPictureRestart.reconcileMetadata(connection, metadataKey,
    { communityId: '88776655@g.us', subject: 'Modelo #1', description: 'Descrição' });
  assert.equal(reconciled.status, 'created');
  const metadataRestart = new PersistentCommunityCreationLedger(path);
  await metadataRestart.restore();
  assert.equal(metadataRestart.get(connection, metadataKey).status, 'created');
  const pictureStillPending = await metadataRestart.reconcileMetadata(connection, pictureKey,
    { communityId: '77889900@g.us', subject: 'Comunidade de teste', description: '' });
  assert.equal(pictureStillPending.status, 'external_created', 'Metadata cannot assert an unverified picture.');
  assert.equal(afterPictureRestart.get(connection, '0'.repeat(32)), null);
  const preflightKey = '2'.repeat(32);
  let preflightTransports = 0;
  const rejected = await metadataRestart.execute(connection, preflightKey, payload,
    async () => { preflightTransports++; }, () => { throw new Error('Invalid managed media path'); });
  assert.equal(rejected.status, 'rejected');
  assert.equal(rejected.phase, 'preflight');
  assert.equal(rejected.steps.external, 'pending');
  const restartedPreflight = new PersistentCommunityCreationLedger(path);
  await restartedPreflight.restore();
  assert.equal((await restartedPreflight.execute(connection, preflightKey, payload,
    async () => { preflightTransports++; })).status, 'rejected');
  assert.equal(preflightTransports, 0);
  const rows = JSON.parse(await readFile(path, 'utf8'));
  rows.find((row) => row.creationKey === preflightKey).status = 'in_flight';
  await writeFile(path, JSON.stringify(rows)); // Simulate a process killed before preflight finished.
  const interruptedPreflight = new PersistentCommunityCreationLedger(path);
  await interruptedPreflight.restore();
  assert.equal(interruptedPreflight.get(connection, preflightKey).status, 'rejected');
  assert.equal(preflightTransports, 0);
  console.log('Community creation ledger: durable identity, restart, uncertainty, conflict and GET-only OK');
} finally {
  await rm(directory, { recursive: true, force: true });
}
