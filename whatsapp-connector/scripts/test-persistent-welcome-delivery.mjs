import assert from 'node:assert/strict';
import { mkdtemp, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { spawnSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import { PersistentDirectSendLedger } from '../src/infrastructure/persistent-direct-send-ledger.mjs';
import { PersistentWelcomeDelivery } from '../src/infrastructure/persistent-welcome-delivery.mjs';

const retention = 90 * 86400000;
const payload = { destination: '1234567890@g.us', message: 'Controlled welcome' };
if (process.argv[2] === '--crash') {
  const ledger = new PersistentDirectSendLedger(process.argv[3]);
  await ledger.restore();
  await new PersistentWelcomeDelivery(ledger, retention).execute('test', 'crashed-delivery', payload,
    async () => { process.exit(0); });
  throw new Error('Expected controlled process exit');
}
const directory = await mkdtemp(join(tmpdir(), 'welcome-durable-'));
try {
  const ledger = new PersistentDirectSendLedger(join(directory, 'ledger.json'));
  const welcome = new PersistentWelcomeDelivery(ledger, retention);
  let calls = 0;
  const send = async () => { calls++; return { messageId: `message-${calls}` }; };
  const results = await Promise.all([welcome.execute('test', 'delivery', payload, send),
    welcome.execute('test', 'delivery', payload, send)]);
  assert.equal(calls, 1);
  assert.equal(results.filter(row => row.sent).length, 1);
  const restored = new PersistentDirectSendLedger(ledger.path);
  await restored.restore();
  const recovered = new PersistentWelcomeDelivery(restored, retention);
  assert.equal((await recovered.execute('test', 'delivery', payload, send)).sent, false);
  assert.equal(calls, 1);
  for (const row of restored.entries.values()) row.updatedAt = new Date(Date.now() - retention - 10000).toISOString();
  await restored.persist();
  assert.equal((await recovered.execute('test', 'delivery', payload, send)).sent, true);
  assert.equal(calls, 2);
  const crashPath = join(directory, 'crash.json');
  const child = spawnSync(process.execPath, [fileURLToPath(import.meta.url), '--crash', crashPath], { encoding: 'utf8' });
  assert.equal(child.status, 0, child.stderr);
  const crashLedger = new PersistentDirectSendLedger(crashPath);
  await crashLedger.restore();
  assert.equal([...crashLedger.entries.values()][0].status, 'unconfirmed');
  const crashWelcome = new PersistentWelcomeDelivery(crashLedger, retention);
  assert.equal((await crashWelcome.execute('test', 'crashed-delivery', payload, send,
    Date.now() + retention * 2)).sent, false);
  assert.equal(calls, 2);
  console.log('Welcome: durable concurrent delivery, actual process restart, confirmed retention and indefinite uncertain suppression OK');
} finally { await rm(directory, { recursive: true, force: true }); }
