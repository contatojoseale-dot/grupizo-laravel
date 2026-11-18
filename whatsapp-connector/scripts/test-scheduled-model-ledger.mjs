import assert from 'node:assert/strict';
import { mkdtemp, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { spawnSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import { PersistentGroupProvisionLedger } from '../src/infrastructure/persistent-group-provision-ledger.mjs';
import { modelOperationKey, scheduledModelSteps, restoredModelState } from '../src/services/whatsapp/scheduled-model-steps.mjs';

if (process.argv[2] === '--crash') {
  const ledger = new PersistentGroupProvisionLedger(process.argv[3]);
  const payload = JSON.parse(process.argv[4]);
  await ledger.execute('test', modelOperationKey('controlled-job', payload.groupId), 'model', payload,
    scheduledModelSteps({ communityUpdateSubject: async () => {}, groupUpdateDescription: async () => {} },
      payload, async () => { process.exit(0); }));
  throw new Error('Expected controlled process exit during picture effect');
}

const directory = await mkdtemp(join(tmpdir(), 'model-durable-'));
try {
  const path = join(directory, 'ledger.json');
  const ledger = new PersistentGroupProvisionLedger(path);
  const id = '1234567890@g.us';
  const key = modelOperationKey('controlled-job', id);
  const payload = { groupId: id, groupName: 'Controlled model', description: 'Controlled description',
    picturePath: 'controlled.jpg', pictureSha256: 'a'.repeat(64) };
  let subject = 0, description = 0, picture = 0;
  const socket = { communityUpdateSubject: async () => { subject++; },
    groupUpdateDescription: async () => { description++; } };
  const actions = scheduledModelSteps(socket, payload, async () => { picture++; throw new Error('Lost picture response'); });
  const receipt = await ledger.execute('test', key, 'model', payload, actions);
  assert.equal(receipt.status, 'uncertain');
  assert.deepEqual([subject, description, picture], [1, 1, 1]);
  const restored = new PersistentGroupProvisionLedger(path);
  await restored.restore();
  await restored.reconcile('test', key, { id, subject: payload.groupName, desc: payload.description });
  await restored.execute('test', key, 'model', payload, actions);
  assert.deepEqual([subject, description, picture], [1, 1, 1]);
  assert.equal(restored.get('test', key).steps.picture, 'uncertain');
  await assert.rejects(restored.execute('test', key, 'model', { ...payload, description: 'Changed' }, actions), /different parameters/);
  assert.equal(restoredModelState({ status: 'sending', attempts: 1 }).status, 'unconfirmed');
  assert.equal(restoredModelState({ status: 'retrying', attempts: 1 }).status, 'unconfirmed');
  assert.equal(restoredModelState({ status: 'scheduled', attempts: 0 }).status, 'scheduled');
  assert.equal(restoredModelState({ status: 'scheduled', attempts: 0, picturePath: 'legacy.jpg' }).status, 'unconfirmed');
  assert.equal(restoredModelState({ status: 'scheduled', attempts: 0, picturePath: 'managed.jpg', pictureSha256: 'a'.repeat(64) }).status, 'scheduled');
  const processPath = join(directory, 'process-restart.json');
  const child = spawnSync(process.execPath, [fileURLToPath(import.meta.url), '--crash', processPath,
    JSON.stringify(payload)], { encoding: 'utf8' });
  assert.equal(child.status, 0, child.stderr);
  const newProcess = new PersistentGroupProvisionLedger(processPath);
  await newProcess.restore();
  assert.equal(newProcess.get('test', key).steps.picture, 'uncertain');
  await newProcess.execute('test', key, 'model', payload, actions);
  assert.deepEqual([subject, description, picture], [1, 1, 1]);
  console.log('Scheduled models: durable per-step evidence, unknown picture never retried, immutable parameters and restart quarantine OK');
} finally { await rm(directory, { recursive: true, force: true }); }
