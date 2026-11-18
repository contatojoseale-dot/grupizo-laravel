import assert from 'node:assert/strict';
import { mkdtemp, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { PersistentDirectSendLedger } from '../src/infrastructure/persistent-direct-send-ledger.mjs';

const directory = await mkdtemp(join(tmpdir(), 'grupizo-direct-send-test-'));
try {
  const file = join(directory, 'ledger.json');
  const ledger = new PersistentDirectSendLedger(file);
  await ledger.restore();
  let sends = 0;
  let release;
  const pending = new Promise((resolve) => { release = resolve; });
  const send = async () => { sends += 1; await pending; return { messageId: 'wa-message-1' }; };
  const first = ledger.execute('connection-1', 'group', 'operation-0001', { target: 'a@g.us', text: 'Hello' }, send);
  const concurrent = await ledger.execute('connection-1', 'group', 'operation-0001', { target: 'a@g.us', text: 'Hello' }, send);
  assert.equal(concurrent.status, 'in_flight');
  release();
  assert.equal((await first).status, 'sent');
  assert.equal(sends, 1, 'concurrent requests must not send twice');
  assert.equal((await ledger.execute('connection-1', 'group', 'operation-0001', { target: 'a@g.us', text: 'Hello' }, send)).messageId, 'wa-message-1');
  assert.equal(sends, 1, 'a repeated request must replay the receipt');
  await assert.rejects(() => ledger.execute('connection-1', 'group', 'operation-0001', { target: 'a@g.us', text: 'Changed' }, send), /different parameters/);
  assert.equal((await ledger.execute('connection-1', 'group', 'operation-0002', { target: 'a@g.us', text: 'Hello' }, async () => {
    sends += 1;
    return { messageId: 'wa-message-2' };
  })).status, 'sent');
  assert.equal(sends, 2, 'same content with another operation id is a legitimate send');
  assert.equal((await ledger.execute('connection-2', 'group', 'operation-0001', { target: 'a@g.us', text: 'Hello' }, async () => {
    sends += 1;
    return { messageId: 'wa-message-3' };
  })).status, 'sent');
  assert.equal(sends, 3, 'operation ids are isolated per connection');

  const uncertain = await ledger.execute('connection-1', 'direct', 'operation-0003', { recipient: '5511999999999' }, async () => {
    sends += 1;
    throw new Error('transport timeout');
  });
  assert.equal(uncertain.status, 'unconfirmed');
  const restored = new PersistentDirectSendLedger(file);
  await restored.restore();
  assert.equal((await restored.execute('connection-1', 'direct', 'operation-0003', { recipient: '5511999999999' }, async () => {
    sends += 1;
  })).status, 'unconfirmed');
  assert.equal(sends, 4, 'unknown delivery must never retry after a restart');

  const noStorage = new PersistentDirectSendLedger(join(directory, 'unwritable.json'));
  noStorage.persist = async () => { throw new Error('disk unavailable'); };
  await assert.rejects(() => noStorage.execute('connection-1', 'group', 'operation-0005', { target: 'a@g.us' }, async () => {
    sends += 1;
    return { messageId: 'should-not-send' };
  }), /disk unavailable/);
  assert.equal(sends, 4, 'a reservation that cannot be persisted must never send');

  const interrupted = new PersistentDirectSendLedger(file);
  await interrupted.restore();
  void interrupted.execute('connection-1', 'community', 'operation-0004', { target: 'b@g.us' }, () => new Promise(() => {}));
  await interrupted.persist();
  const afterCrash = new PersistentDirectSendLedger(file);
  await afterCrash.restore();
  assert.equal(afterCrash.get('connection-1', 'operation-0004')?.status, 'unconfirmed');
  console.log('Persistent direct send ledger: concurrent replay, legitimate second send, uncertainty, restart OK');
} finally {
  await rm(directory, { recursive: true, force: true });
}
