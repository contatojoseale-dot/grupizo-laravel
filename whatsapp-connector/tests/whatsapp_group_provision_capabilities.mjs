import assert from 'node:assert/strict';
import { mkdtemp, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { PersistentGroupProvisionLedger } from '../src/infrastructure/persistent-group-provision-ledger.mjs';
import { ordinaryGroupProvisionSteps } from '../src/services/whatsapp/ordinary-group-provision-steps.mjs';

let calls = 0;
const dependencies = { extractGroupId: (value) => value.id, applyPicture() {} };
assert.throws(() => ordinaryGroupProvisionSteps({ socket: { groupCreate() { calls++; } } },
  { communityId: '123456789@g.us' }, dependencies), (error) => error.statusCode === 501);
assert.throws(() => ordinaryGroupProvisionSteps({ socket: {} }, {}, dependencies),
  (error) => error.statusCode === 501);
assert.equal(calls, 0);
const actions = ordinaryGroupProvisionSteps({ socket: { groupCreate: async () => {
  calls++; return { id: '123456789@g.us' };
} } }, { groupName: 'Controlled group' }, dependencies);
assert.equal(calls, 0, 'constructing steps cannot create a group');
assert.deepEqual(await actions.external(), { groupId: '123456789@g.us' });
assert.equal(calls, 1);
const payload = { communityId: '123456789@g.us', groupName: 'Controlled child', creationKey: 'a'.repeat(32) };
let wire;
const child = ordinaryGroupProvisionSteps({ socket: { query: async (node) => {
  calls++; wire = node; return { tag: 'iq', attrs: {}, content: [{ tag: 'group', attrs: { id: '987654321' } }] };
} } }, payload, dependencies);
assert.equal(calls, 1);
assert.deepEqual(await child.external(), { groupId: '987654321@g.us' });
assert.equal(wire.content[0].attrs.key, payload.creationKey);
assert.equal(wire.content[0].content[0].attrs.jid, payload.communityId);
const lost = ordinaryGroupProvisionSteps({ socket: { query: async () => { calls++; throw new Error('response lost'); } } }, payload, dependencies);
const before = calls;
await assert.rejects(lost.external(), /response lost/);
assert.equal(calls, before + 1, 'uncertain transport must not retry');
await assert.rejects(ordinaryGroupProvisionSteps({ socket: { query() { calls++; } } },
  { ...payload, communityId: 'invalid' }, dependencies).external(), /Invalid durable/);
assert.equal(calls, before + 1, 'invalid parent must not reach transport');
const directory = await mkdtemp(join(tmpdir(), 'grupizo-child-capabilities-'));
try {
  const path = join(directory, 'ledger.json');
  const ledger = new PersistentGroupProvisionLedger(path);
  const persistentPayload = { ...payload, description: '', accessMode: 'private', adminOnly: true };
  let transports = 0;
  const controlled = ordinaryGroupProvisionSteps({ socket: {
    query: async () => { transports++; throw new Error('response lost after transport'); },
  } }, persistentPayload, dependencies);
  const first = await ledger.execute('controlled', payload.creationKey, 'child', persistentPayload, controlled);
  assert.equal(first.status, 'uncertain');
  const restored = new PersistentGroupProvisionLedger(path);
  await restored.restore();
  assert.equal(restored.get('controlled', payload.creationKey).steps.external, 'uncertain');
  await restored.execute('controlled', payload.creationKey, 'child', persistentPayload, controlled);
  assert.equal(transports, 1, 'restart and explicit replay cannot repeat uncertain child creation');
  const prior = transports;
  await restored.reconcile('controlled', payload.creationKey, { id: '987654321@g.us', linkedParent: payload.communityId });
  assert.equal(transports, prior, 'status reconciliation cannot create a child');
  assert.equal(restored.get('controlled', payload.creationKey).groupId, null,
    'an unrelated observed ID cannot fabricate a lost creation receipt');
  const confirmedKey = 'b'.repeat(32);
  const confirmedPayload = { ...persistentPayload, creationKey: confirmedKey };
  const confirmedActions = ordinaryGroupProvisionSteps({ socket: {
    query: async () => { transports++; return { tag: 'iq', attrs: {},
      content: [{ tag: 'group', attrs: { id: '987654321' } }] }; },
    groupUpdateDescription: async () => { throw new Error('description response lost'); },
  } }, confirmedPayload, dependencies);
  const partial = await restored.execute('controlled', confirmedKey, 'child', confirmedPayload, confirmedActions);
  assert.equal(partial.groupId, '987654321@g.us');
  assert.equal(partial.steps.external, 'confirmed');
  const secondProcess = new PersistentGroupProvisionLedger(path);
  await secondProcess.restore();
  const confirmedTransports = transports;
  await secondProcess.execute('controlled', confirmedKey, 'child', confirmedPayload, confirmedActions);
  assert.equal(transports, confirmedTransports, 'provisioning failure and restart preserve the created child identity');
  assert.equal(secondProcess.get('controlled', confirmedKey).groupId, partial.groupId);
  await assert.rejects(secondProcess.execute('controlled', confirmedKey, 'child',
    { ...confirmedPayload, groupName: 'Changed' }, confirmedActions), /different parameters/);
  assert.equal(transports, confirmedTransports);
} finally { await rm(directory, { recursive: true, force: true }); }
console.log('Group provisioning capabilities: missing SDK methods rejected before transport; ordinary creation preserved');
