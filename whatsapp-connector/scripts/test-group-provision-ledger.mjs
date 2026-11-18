import assert from 'node:assert/strict';
import { mkdtemp, rm, readFile, appendFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { spawnSync } from 'node:child_process';
import { PersistentGroupProvisionLedger } from '../src/infrastructure/persistent-group-provision-ledger.mjs';
import { ordinaryGroupProvisionSteps } from '../src/services/whatsapp/ordinary-group-provision-steps.mjs';

const payload = { groupName: 'Controlled group', description: 'Description', accessMode: 'private', adminOnly: true, picturePath: null };
const id = '1234567890@g.us';
const key = '1'.repeat(32);
const connection = 'controlled-test';
const keys = ['external', 'subject', 'description', 'locked', 'announce', 'picture', 'metadata'];
const answer = (step) => step === 'external' ? { groupId: id }
  : step === 'metadata' ? { inviteUrl: 'https://chat.whatsapp.com/Abcdefghijklmnop', memberCount: 1 } : undefined;

if (process.argv[2] === '--crash') {
  const ledger = new PersistentGroupProvisionLedger(process.argv[3]);
  await ledger.restore();
  const actions = Object.fromEntries(keys.map((step) => [step, async () => {
    await appendFile(process.argv[4], `${step}\n`);
    if (step === (process.argv[5] ?? 'description')) process.exit(0);
    return answer(step);
  }]));
  const kind = process.argv[6] ?? 'create';
  const crashPayload = kind === 'import' ? { ...payload, groupId: id }
    : kind === 'child' ? { ...payload, communityId: '9876543210@g.us' } : payload;
  await ledger.execute(connection, key, kind, crashPayload, actions);
  throw new Error('Process did not exit at controlled external effect.');
}

const directory = await mkdtemp(join(tmpdir(), 'group-provision-'));
try {
  const ledger = new PersistentGroupProvisionLedger(join(directory, 'concurrent.json'));
  await ledger.restore();
  const counts = {};
  const actions = Object.fromEntries(keys.map((step) => [step, async () => {
    counts[step] = (counts[step] ?? 0) + 1;
    await new Promise((resolve) => setTimeout(resolve, 10));
    return answer(step);
  }]));
  await Promise.all([ledger.execute(connection, key, 'create', payload, actions),
    ledger.execute(connection, key, 'create', payload, actions)]);
  assert.equal(ledger.get(connection, key).status, 'completed');
  assert.equal(counts.external, 1);
  assert.equal(counts.description, 1);
  await ledger.execute(connection, key, 'create', payload, actions);
  assert.equal(counts.external, 1);
  await assert.rejects(ledger.execute(connection, key, 'create', { ...payload, groupName: 'Changed' }, actions));

  const crashPath = join(directory, 'crash.json');
  const effects = join(directory, 'effects.txt');
  const child = spawnSync(process.execPath, [fileURLToPath(import.meta.url), '--crash', crashPath, effects], { encoding: 'utf8' });
  assert.equal(child.status, 0, child.stderr);
  const resumed = new PersistentGroupProvisionLedger(crashPath);
  await resumed.restore();
  assert.equal(resumed.get(connection, key).steps.description, 'uncertain');
  const before = await readFile(effects, 'utf8');
  const noWrite = Object.fromEntries(keys.map((step) => [step, async () => { throw new Error(`Unexpected repeat ${step}`); }]));
  await resumed.execute(connection, key, 'create', payload, noWrite);
  assert.equal(await readFile(effects, 'utf8'), before);
  const evidence = { id, subject: payload.groupName, desc: payload.description, restrict: true, announce: true };
  await resumed.reconcile(connection, key, evidence);
  assert.equal(resumed.get(connection, key).steps.description, 'confirmed');
  assert.equal(resumed.get(connection, key).steps.locked, 'pending');
  await resumed.execute(connection, key, 'create', payload, actions, async () => false);
  assert.equal(resumed.get(connection, key).steps.locked, 'pending');
  await resumed.execute(connection, key, 'create', payload, actions);
  assert.equal(resumed.get(connection, key).status, 'completed');
  assert.equal(counts.external, 1); // Resume did not repeat the child's creation.
  assert.equal(counts.description, 1);

  const pictureLedger = new PersistentGroupProvisionLedger(join(directory, 'picture.json'));
  const photoPayload = { ...payload, groupId: id, picturePath: '/controlled/test.png' };
  let uploads = 0;
  const photoActions = { ...actions, picture: async () => { uploads++; throw new Error('Provider response lost'); } };
  await pictureLedger.execute(connection, key, 'import', photoPayload, photoActions);
  await pictureLedger.reconcile(connection, key, evidence);
  await pictureLedger.execute(connection, key, 'import', photoPayload, photoActions);
  assert.equal(uploads, 1);
  assert.equal(pictureLedger.get(connection, key).steps.picture, 'uncertain');
  assert.equal(pictureLedger.get(connection, key).steps.locked, 'not_required');
  assert.equal(pictureLedger.get(connection, key).steps.announce, 'not_required');

  class ControlledPersistenceFault extends PersistentGroupProvisionLedger {
    writes = 0;
    constructor(path, failAt) { super(path); this.failAt = failAt; }
    persist() {
      this.writes++;
      if (this.writes === this.failAt) return Promise.reject(new Error('Controlled persistence fault'));
      return super.persist();
    }
  }
  const preflight = new ControlledPersistenceFault(join(directory, 'before-provider.json'), 2);
  let creations = 0;
  const counted = { ...actions, external: async () => { creations++; return { groupId: id }; } };
  await assert.rejects(preflight.execute(connection, key, 'create', payload, counted));
  assert.equal(creations, 0);
  const recoverable = new ControlledPersistenceFault(join(directory, 'after-provider.json'), 3);
  await recoverable.execute(connection, key, 'create', payload, counted);
  assert.equal(creations, 1);
  for (const kind of ['create', 'child', 'import']) {
    const path = join(directory, `${kind}-process-crash.json`);
    const effectsPath = join(directory, `${kind}-effects.txt`);
    const step = kind === 'import' ? 'subject' : 'external';
    const processResult = spawnSync(process.execPath, [fileURLToPath(import.meta.url), '--crash', path, effectsPath, step, kind], { encoding: 'utf8' });
    assert.equal(processResult.status, 0, processResult.stderr);
    const recoveredProcessLedger = new PersistentGroupProvisionLedger(path);
    await recoveredProcessLedger.restore();
    const parameters = kind === 'import' ? { ...payload, groupId: id }
      : kind === 'child' ? { ...payload, communityId: '9876543210@g.us' } : payload;
    const effectBefore = await readFile(effectsPath, 'utf8');
    await recoveredProcessLedger.execute(connection, key, kind, parameters, noWrite);
    assert.equal(await readFile(effectsPath, 'utf8'), effectBefore);
    assert.equal(recoveredProcessLedger.get(connection, key).steps[step], 'uncertain');
  }
  const repaired = new PersistentGroupProvisionLedger(recoverable.path);
  await repaired.restore();
  assert.equal(repaired.get(connection, key).steps.external, 'uncertain');
  await repaired.execute(connection, key, 'create', payload, counted);
  assert.equal(creations, 1);
  await repaired.reconcile(connection, key, evidence);
  await repaired.execute(connection, key, 'create', payload, counted);
  assert.equal(repaired.get(connection, key).status, 'completed');
  assert.equal(creations, 1);
  const providerCalls = [];
  const socket = {
    groupCreate: async (name) => { providerCalls.push(['create', name]); return { id }; },
    groupUpdateSubject: async (...args) => providerCalls.push(['subject', ...args]),
    groupUpdateDescription: async (...args) => providerCalls.push(['description', ...args]),
    groupSettingUpdate: async (...args) => providerCalls.push(['setting', ...args]),
    groupInviteCode: async () => 'Abcdefghijklmnop',
    groupMetadata: async () => ({ id, participants: [{}] }),
  };
  const serviceLedger = new PersistentGroupProvisionLedger(join(directory, 'service.json'));
  const importPayload = { groupName: 'Imported', description: '', groupId: id, picturePath: null };
  await serviceLedger.execute(connection, key, 'import', importPayload,
    ordinaryGroupProvisionSteps({ socket }, importPayload, {
      extractGroupId: (reply) => reply.id, applyPicture: async () => { throw new Error('Unexpected photo'); },
    }));
  assert.equal(serviceLedger.get(connection, key).status, 'completed');
  assert.equal(providerCalls.some(([name]) => ['create', 'setting'].includes(name)), false);
  assert.deepEqual(providerCalls, [['subject', id, 'Imported'], ['description', id, undefined]]);
  const childPayload = { ...payload, communityId: '9876543210@g.us' };
  const childLedger = new ControlledPersistenceFault(join(directory, 'child.json'), 3);
  let childCreations = 0;
  const childActions = { ...actions, external: async () => { childCreations++; return { groupId: id }; } };
  await childLedger.execute(connection, key, 'child', childPayload, childActions);
  const childRestored = new PersistentGroupProvisionLedger(childLedger.path);
  await childRestored.restore();
  await childRestored.reconcile(connection, key, { ...evidence, linkedParent: '1111111111@g.us' });
  assert.equal(childRestored.get(connection, key).steps.external, 'uncertain');
  await childRestored.execute(connection, key, 'child', childPayload, childActions);
  assert.equal(childCreations, 1);
  await childRestored.reconcile(connection, key, { ...evidence, linkedParent: childPayload.communityId });
  await childRestored.execute(connection, key, 'child', childPayload, childActions);
  assert.equal(childRestored.get(connection, key).status, 'completed');
  assert.equal(childCreations, 1);
  const corrupted = JSON.parse(await readFile(childLedger.path, 'utf8'));
  corrupted[0].payload.description = 'Changed after approval';
  const { writeFile } = await import('node:fs/promises');
  const corruptedPath = join(directory, 'corrupted.json');
  await writeFile(corruptedPath, JSON.stringify(corrupted));
  await assert.rejects(new PersistentGroupProvisionLedger(corruptedPath).restore(), /Invalid persisted/);
  console.log('Ordinary/child group ledger: concurrent identity, process exit, parent-bound evidence, persisted parameter integrity and no repeated uncertain photo OK');
} finally {
  await rm(directory, { recursive: true, force: true });
}
