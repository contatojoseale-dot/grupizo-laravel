import assert from 'node:assert/strict';
import { mkdtemp, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { PersistentCommunityImportLedger } from '../src/infrastructure/persistent-community-import-ledger.mjs';

const directory = await mkdtemp(join(tmpdir(), 'grupizo-community-import-ledger-'));
const path = join(directory, 'ledger.json');
const connection = 'test-connection';
const communityId = '12345678@g.us';
const payload = { communityName: 'Modelo #2', communityDescription: 'Descrição', picturePath: null };
let writes = 0;

try {
  const ledger = new PersistentCommunityImportLedger(path);
  await ledger.restore();
  const complete = await ledger.execute(connection, communityId, 'a'.repeat(32), payload, async (markStep) => {
    writes++;
    await markStep('subject', 'in_flight');
    await markStep('subject', 'confirmed');
    await markStep('description', 'in_flight');
    await markStep('description', 'confirmed');
    return { warnings: [] };
  });
  assert.equal(complete.status, 'completed');
  assert.equal((await ledger.execute(connection, communityId, 'a'.repeat(32), payload, async () => { writes++; })).status,
    'completed');
  assert.equal(writes, 1, 'A completed import repeated a WhatsApp mutation.');
  await assert.rejects(() => ledger.execute(connection, communityId, 'a'.repeat(32),
    { ...payload, communityName: 'Different' }, async () => { writes++; }),
  (error) => error.statusCode === 409);

  const lost = await ledger.execute(connection, communityId, 'b'.repeat(32), payload, async (markStep) => {
    writes++;
    await markStep('subject', 'in_flight');
    throw new Error('Lost provider response');
  });
  assert.equal(lost.status, 'uncertain');
  assert.equal(lost.steps.subject, 'uncertain');
  const restarted = new PersistentCommunityImportLedger(path);
  await restarted.restore();
  assert.equal((await restarted.execute(connection, communityId, 'b'.repeat(32), payload,
    async () => { writes++; })).status, 'uncertain');
  assert.equal(writes, 2, 'An uncertain import was repeated after restart.');
  const stale = await restarted.reconcileMetadata(connection, 'b'.repeat(32),
    { communityId, subject: 'Old model', description: 'Descrição' });
  assert.equal(stale.status, 'uncertain');
  const current = await restarted.reconcileMetadata(connection, 'b'.repeat(32),
    { communityId, subject: 'Modelo #2', description: 'Descrição' });
  assert.equal(current.status, 'completed');

  const picture = await restarted.execute(connection, communityId, 'c'.repeat(32),
    { ...payload, picturePath: 'managed-picture.png' }, async (markStep) => {
      writes++;
      await markStep('subject', 'confirmed');
      await markStep('description', 'confirmed');
      await markStep('picture', 'in_flight');
      throw new Error('Picture response lost');
    });
  assert.equal(picture.status, 'uncertain');
  const afterPictureRestart = new PersistentCommunityImportLedger(path);
  await afterPictureRestart.restore();
  assert.equal((await afterPictureRestart.reconcileMetadata(connection, 'c'.repeat(32),
    { communityId, subject: 'Modelo #2', description: 'Descrição' })).status, 'uncertain',
  'Metadata cannot assert an unverified picture.');

  let release;
  const hold = new Promise((resolve) => { release = resolve; });
  let started;
  const startedPromise = new Promise((resolve) => { started = resolve; });
  const concurrent = afterPictureRestart.execute(connection, communityId, 'd'.repeat(32), payload,
    async (markStep) => {
      writes++;
      started();
      await hold;
      await markStep('subject', 'confirmed');
      await markStep('description', 'confirmed');
      return { warnings: [] };
    });
  await startedPromise;
  assert.equal((await afterPictureRestart.execute(connection, communityId, 'd'.repeat(32), payload,
    async () => { writes++; })).status, 'in_flight');
  release();
  assert.equal((await concurrent).status, 'completed');
  assert.equal(writes, 4, 'Concurrent import repeated the external mutation.');
  const restartedDuring = new PersistentCommunityImportLedger(path);
  await restartedDuring.restore();
  assert.equal(restartedDuring.get(connection, 'd'.repeat(32)).status, 'completed');

  const persistenceFailure = new PersistentCommunityImportLedger(join(directory, 'failure.json'));
  await persistenceFailure.restore();
  const originalPersist = persistenceFailure.persist.bind(persistenceFailure);
  let persisted = 0;
  persistenceFailure.persist = async () => {
    persisted++;
    if (persisted === 3) throw new Error('Simulated checkpoint persistence failure');
    return originalPersist();
  };
  const afterFailure = await persistenceFailure.execute(connection, communityId, 'e'.repeat(32), payload,
    async (markStep) => {
      writes++;
      await markStep('subject', 'in_flight');
      await markStep('subject', 'confirmed');
      await markStep('description', 'confirmed');
      return { warnings: [] };
    });
  assert.equal(afterFailure.status, 'uncertain');
  const failedRestart = new PersistentCommunityImportLedger(join(directory, 'failure.json'));
  await failedRestart.restore();
  assert.equal((await failedRestart.execute(connection, communityId, 'e'.repeat(32), payload,
    async () => { writes++; })).status, 'uncertain');
  assert.equal(writes, 5, 'Persistence failure caused a second provider mutation.');
  console.log('Community import ledger: durable steps, restart, concurrency and GET-only reconciliation OK');
} finally {
  await rm(directory, { recursive: true, force: true });
}
