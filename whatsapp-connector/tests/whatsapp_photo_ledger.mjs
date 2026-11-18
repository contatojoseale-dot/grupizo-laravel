import assert from 'node:assert/strict';
import { mkdtemp, rm } from 'node:fs/promises';
import { join } from 'node:path';
import { tmpdir } from 'node:os';
import { spawn } from 'node:child_process';
import { PersistentPhotoLedger } from '../src/infrastructure/persistent-photo-ledger.mjs';

const directory = await mkdtemp(join(tmpdir(), 'grupizo-photo-ledger-'));
const path = join(directory, 'ledger.json');
let uploads = 0;
try {
  const ledger = new PersistentPhotoLedger(path);
  await ledger.restore();
  const rejected = await ledger.execute('test','12345678@g.us','group','2'.repeat(48),'f'.repeat(64),async () => {
    throw new Error('Invalid PNG before transport');
  },true);
  assert.equal(rejected.status,'rejected');
  assert.equal(rejected.phase,'preflight');
  const restoredPreflight = new PersistentPhotoLedger(path);
  await restoredPreflight.restore();
  assert.equal((await restoredPreflight.execute('test','12345678@g.us','group','2'.repeat(48),'f'.repeat(64),async()=>{throw new Error('Rejected operation retried');},true)).status,'rejected');
  const afterStart = await ledger.execute('test','12345678@g.us','group','1'.repeat(48),'a'.repeat(64),async mark => {
    await mark(); throw new Error('Lost transport response');
  },true);
  assert.equal(afterStart.status,'uncertain');
  assert.equal(afterStart.phase,'external_started');
  let release;
  const barrier = new Promise((resolve) => { release = resolve; });
  const first = ledger.execute('test', '12345678@g.us', 'group', 'a'.repeat(48), 'b'.repeat(64), async () => {
    uploads++;
    await barrier;
  });
  const duplicate = await ledger.execute('test', '12345678@g.us', 'group', 'a'.repeat(48), 'b'.repeat(64), async () => { uploads++; });
  assert.equal(duplicate.status, 'dispatching');
  assert.equal(ledger.get('test', 'a'.repeat(48)).status, 'dispatching');
  release();
  assert.equal((await first).status, 'completed');
  assert.equal(uploads, 1);
  const restarted = new PersistentPhotoLedger(path);
  await restarted.restore();
  assert.equal((await restarted.execute('test', '12345678@g.us', 'group', 'a'.repeat(48), 'b'.repeat(64), async () => { uploads++; })).status, 'completed');
  await assert.rejects(() => restarted.execute('test', '12345678@g.us', 'group', 'a'.repeat(48), 'c'.repeat(64), async () => { uploads++; }));
  assert.equal(uploads, 1);
  const lost = await restarted.execute('test', '12345678@g.us', 'community', 'c'.repeat(48), 'd'.repeat(64), async () => {
    uploads++;
    throw new Error('Provider acknowledgement lost');
  });
  assert.equal(lost.status, 'uncertain');
  const restartedAgain = new PersistentPhotoLedger(path);
  await restartedAgain.restore();
  assert.equal((await restartedAgain.execute('test', '12345678@g.us', 'community', 'c'.repeat(48), 'd'.repeat(64), async () => { uploads++; })).status, 'uncertain');
  assert.equal(uploads, 2);
  for (let i = 0; i < 5; i++) restartedAgain.get('test', 'c'.repeat(48));
  assert.equal(uploads, 2);
  // Kill a real process after its external effect, before acknowledgement persistence.
  const moduleUrl = new URL('../src/infrastructure/persistent-photo-ledger.mjs', import.meta.url).href;
  const child = spawn(process.execPath, ['--input-type=module', '-e', `
    import { PersistentPhotoLedger } from ${JSON.stringify(moduleUrl)};
    const ledger = new PersistentPhotoLedger(${JSON.stringify(path)});
    await ledger.restore();
    await ledger.execute('test', '12345678@g.us', 'group', 'e'.repeat(48), 'f'.repeat(64), async () => {
      process.stdout.write('external-effect\\n');
      await new Promise(() => { setInterval(() => {}, 1000); });
    });
  `], { stdio: ['ignore', 'pipe', 'pipe'] });
  await new Promise((resolve, reject) => {
    const timeout = setTimeout(() => { child.kill(); reject(new Error('Restart barrier timeout')); }, 10000);
    child.once('error', reject);
    child.stdout.once('data', () => { clearTimeout(timeout); resolve(); });
    child.once('exit', () => { clearTimeout(timeout); reject(new Error('Child exited before external effect')); });
  });
  const stopped = new Promise((resolve) => child.once('exit', resolve));
  child.kill('SIGKILL');
  await stopped;
  const afterKill = new PersistentPhotoLedger(path);
  await afterKill.restore();
  assert.equal(afterKill.get('test', 'e'.repeat(48)).status, 'uncertain');
  assert.equal((await afterKill.execute('test', '12345678@g.us', 'group', 'e'.repeat(48), 'f'.repeat(64), async () => {
    throw new Error('Restart must never repeat an upload');
  })).status, 'uncertain');
  console.log('Photo ledger: concurrent replay, restart, uncertain result and read-only status OK');
} finally { await rm(directory, { recursive: true, force: true }); }
