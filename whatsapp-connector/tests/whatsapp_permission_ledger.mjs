import assert from 'node:assert/strict';
import { mkdtemp, rm, readFile } from 'node:fs/promises';
import { createHash } from 'node:crypto';
import { runInNewContext } from 'node:vm';
import { join } from 'node:path';
import { tmpdir } from 'node:os';
import { spawn } from 'node:child_process';
import { PersistentPermissionLedger } from '../src/infrastructure/persistent-permission-ledger.mjs';

const directory = await mkdtemp(join(tmpdir(), 'grupizo-permission-ledger-'));
const path = join(directory, 'ledger.json');
let uploads = 0;
const { communityPermissionsFromNode } = await import('../src/services/whatsapp/community/permission-state.mjs');
const fixture = { attrs: { id: '12345678' }, content: [
  { tag: 'parent' }, { tag: 'announcement' }, { tag: 'locked' },
  { tag: 'membership_approval_mode', attrs: { group_join_mode: 'off' } },
  { tag: 'member_add_mode', content: Buffer.from('all_member_add') },
] };
assert.deepEqual(communityPermissionsFromNode(fixture, '12345678@g.us'), {
  announce: true, locked: true, memberAddMode: 'all_member_add', joinApproval: 'off', groupCreationMode: 'admins'
});
assert.throws(() => communityPermissionsFromNode(fixture, '87654321@g.us'));
assert.equal(communityPermissionsFromNode({...fixture,content:fixture.content.filter(node=>node.tag!=='announcement')},'12345678@g.us').announce,true,
  'A parent without announcement tag must not be interpreted as a writable chat');
assert.throws(() => communityPermissionsFromNode({ ...fixture, content: [{ tag: 'parent' },
  { tag: 'membership_approval_mode', attrs: { group_join_mode: 'unknown' } }] }, '12345678@g.us'));
assert.equal(communityPermissionsFromNode({ ...fixture, content: [{ tag: 'parent' },
  { tag: 'membership_approval_mode', attrs: {} }] }, '12345678@g.us').joinApproval, 'on');
try {
  const unavailable = new PersistentPermissionLedger(join(directory, 'unavailable.json'));
  unavailable.persist = async () => { throw new Error('Controlled persistence failure'); };
  await assert.rejects(() => unavailable.execute('test', '12345678@g.us', 'community',
    '1'.repeat(48), '2'.repeat(64), async () => { uploads++; }));
  assert.equal(uploads, 0, 'Persistence failure must prevent the external effect');
  const ledger = new PersistentPermissionLedger(path);
  await ledger.restore();
  const rejected = await ledger.execute('test', '12345678@g.us', 'community',
    '9'.repeat(48), '8'.repeat(64), async () => { throw new Error('Preflight denied'); }, true);
  assert.equal(rejected.status, 'rejected');
  assert.equal(rejected.phase, 'preflight');
  const preflightRestart = new PersistentPermissionLedger(path);
  await preflightRestart.restore();
  await preflightRestart.execute('test', '12345678@g.us', 'community', '9'.repeat(48), '8'.repeat(64), async () => { uploads++; }, true);
  assert.equal(uploads, 0, 'Rejected preflight must not execute after restart');
  const uncertainPhase = await ledger.execute('test', '12345678@g.us', 'community',
    '7'.repeat(48), '6'.repeat(64), async (mark) => { await mark(); throw new Error('Lost reply after transport'); }, true);
  assert.equal(uncertainPhase.status, 'uncertain');
  assert.equal(uncertainPhase.phase, 'external_started');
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
  const restarted = new PersistentPermissionLedger(path);
  await restarted.restore();
  assert.equal((await restarted.execute('test', '12345678@g.us', 'group', 'a'.repeat(48), 'b'.repeat(64), async () => { uploads++; })).status, 'completed');
  await assert.rejects(() => restarted.execute('test', '12345678@g.us', 'group', 'a'.repeat(48), 'c'.repeat(64), async () => { uploads++; }));
  assert.equal(uploads, 1);
  const lost = await restarted.execute('test', '12345678@g.us', 'community', 'c'.repeat(48), 'd'.repeat(64), async () => {
    uploads++;
    throw new Error('Provider acknowledgement lost');
  });
  assert.equal(lost.status, 'uncertain');
  const restartedAgain = new PersistentPermissionLedger(path);
  await restartedAgain.restore();
  assert.equal((await restartedAgain.execute('test', '12345678@g.us', 'community', 'c'.repeat(48), 'd'.repeat(64), async () => { uploads++; })).status, 'uncertain');
  assert.equal(uploads, 2);
  for (let i = 0; i < 5; i++) restartedAgain.get('test', 'c'.repeat(48));
  assert.equal(uploads, 2);
  // Kill a real process after its external effect, before acknowledgement persistence.
  const moduleUrl = new URL('../src/infrastructure/persistent-permission-ledger.mjs', import.meta.url).href;
  const child = spawn(process.execPath, ['--input-type=module', '-e', `
    import { PersistentPermissionLedger } from ${JSON.stringify(moduleUrl)};
    const ledger = new PersistentPermissionLedger(${JSON.stringify(path)});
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
  const afterKill = new PersistentPermissionLedger(path);
  await afterKill.restore();
  assert.equal(afterKill.get('test', 'e'.repeat(48)).status, 'uncertain');
  assert.equal((await afterKill.execute('test', '12345678@g.us', 'group', 'e'.repeat(48), 'f'.repeat(64), async () => {
    throw new Error('Restart must never repeat an upload');
  })).status, 'uncertain');
  console.log('Permission ledger: concurrent replay, restart, uncertain result and read-only status OK');
  // The HTTP routes live in src/http/request-handler.mjs (moved out of server.mjs).
  const source=await readFile(new URL('../src/http/request-handler.mjs',import.meta.url),'utf8');
  const begin=source.indexOf("if (request.method === 'POST' && permissionMatch)");
  const end=source.indexOf('const photoMatch =',begin);
  assert.ok(begin>0&&end>begin);
  const queueLedger=new PersistentPermissionLedger(join(directory,'queue-receipts.json'));
  let queueCalls=0;
  const body={entityId:'12345678@g.us',expected:{announce:true},desired:{announce:true}};
  const call=()=>runInNewContext('(async()=>{'+source.slice(begin,end)+'})()',{
    request:{method:'POST'},permissionMatch:[null,'controlled','1'.repeat(48)],response:{},
    readJson:async()=>body,isValidCommunityId:()=>true,normalizeCommunityPermissionState:v=>v,
    createHash,permissionLedger:queueLedger,
    queueWhatsAppOperation:async()=>{queueCalls++;throw new Error('Rate limit before queue acceptance');},
    sendJson:(_response,status,result)=>{assert.equal(status,200);assert.ok(['dispatching','rejected'].includes(result.status));},
  });
  await Promise.all([call(),call()]);
  assert.equal(queueCalls,1);
  const restoredQueue=new PersistentPermissionLedger(join(directory,'queue-receipts.json'));await restoredQueue.restore();
  assert.equal(restoredQueue.get('controlled','1'.repeat(48)).status,'rejected');
  assert.equal(restoredQueue.get('controlled','1'.repeat(48)).phase,'preflight');
  await call();assert.equal(queueCalls,1,'A rejected queue receipt must not retry the operation');
  const fenced=new PersistentPermissionLedger(join(directory,'negative-fences.json'));
  await fenced.fenceAbsent('controlled','12345678@g.us','2'.repeat(48),'3'.repeat(64));
  const freshFence=new PersistentPermissionLedger(join(directory,'negative-fences.json'));await freshFence.restore();
  assert.equal(freshFence.get('controlled','2'.repeat(48)).phase,'fenced');
  let lateEffects=0;
  await freshFence.execute('controlled','12345678@g.us','community','2'.repeat(48),'3'.repeat(64),async()=>{lateEffects++;});
  assert.equal(lateEffects,0,'Late original request must be blocked by the persistent fence');
  await freshFence.execute('controlled','12345678@g.us','community','4'.repeat(48),'5'.repeat(64),async()=>{throw new Error('Effect uncertain');});
  assert.equal((await freshFence.fenceAbsent('controlled','12345678@g.us','4'.repeat(48),'5'.repeat(64))).status,'uncertain',
    'An existing uncertain effect cannot be replaced with a negative fence');
} finally { await rm(directory, { recursive: true, force: true }); }
