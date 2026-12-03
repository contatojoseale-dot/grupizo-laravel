import assert from 'node:assert/strict';
import { mkdtemp, readFile, writeFile, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { spawnSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import { WelcomeConfigurationFence, welcomeConfigurationFingerprint as hash } from '../src/infrastructure/welcome-configuration-fence.mjs';

const rules = [{ campaignId: 1, privateMessage: 'Teste', fullMessage: '', privateImagePath: null, fullImagePath: null,
  sendPrivate: true, sendOnFull: false, disableFullReplies: false, capacity: 200, communityIds: ['1111111111@g.us'] }];
assert.equal(
  hash([{ ...rules[0], privateImagePath: '/var/www/grupizo/storage/app/managed-media/campaign-message-uploads/abc.jpg' }]),
  hash([{ ...rules[0], privateImagePath: '/app/storage/app/managed-media/campaign-message-uploads/abc.jpg' }]),
);
if (process.argv[2] === '--child') {
  const file = process.argv[3];
  const saved = JSON.parse(await readFile(file, 'utf8'));
  const map = new Map(saved.rules);
  let writes = 0;
  const fence = new WelcomeConfigurationFence({ read: (id) => map.get(id) ?? [], write: (id, value) => map.set(id, value),
    persist: async () => { writes++; }, allowed: async (_id, version) => version === 2 });
  fence.restore(saved.revisions);
  await fence.apply('test', rules, 2, hash(rules));
  await assert.rejects(fence.apply('test', rules, 1, hash(rules)));
  assert.equal(writes, 0);
  assert.equal(fence.state('test').configurationRevision, 2);
  process.exit(0);
}
const directory = await mkdtemp(join(tmpdir(), 'grupizo-welcome-fence-'));
try {
  const file = join(directory, 'state.json');
  const map = new Map(); let writes = 0; let currentVersion = 2;
  const fence = new WelcomeConfigurationFence({ read: (id) => map.get(id) ?? [], write: (id, value) => map.set(id, value),
    persist: async () => { writes++; await writeFile(file, JSON.stringify({ rules: [...map], revisions: fence.snapshot() })); },
    allowed: async (_id, version) => version === currentVersion });
  await Promise.all([fence.apply('test', rules, 2, hash(rules)), fence.apply('test', rules, 2, hash(rules))]);
  assert.equal(writes, 1);
  fence.state('test'); fence.state('test'); assert.equal(writes, 1);
  await assert.rejects(fence.apply('test', rules, 1, hash(rules)));
  await assert.rejects(fence.apply('test', [{ ...rules[0], privateMessage: 'Changed' }], 2, hash([{ ...rules[0], privateMessage: 'Changed' }])));
  const child = spawnSync(process.execPath, [fileURLToPath(import.meta.url), '--child', file], { encoding: 'utf8' });
  assert.equal(child.status, 0, child.stderr);
  const uncertain = new WelcomeConfigurationFence({ read: () => rules, write: () => {}, persist: async () => { throw Error('failure'); }, allowed: async () => true });
  await assert.rejects(uncertain.apply('test', rules, 3, hash(rules)));
  assert.equal(uncertain.state('test').configurationUncertain, true);
  await assert.rejects(uncertain.apply('test', rules, 3, hash(rules)));
  currentVersion = 4;
  await assert.rejects(fence.apply('test', rules, 2, hash(rules)));
  console.log('Welcome fence: concurrency, stale requests, restart, uncertainty and read-only status OK');
} finally { await rm(directory, { recursive: true, force: true }); }
