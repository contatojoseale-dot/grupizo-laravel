import assert from 'node:assert/strict';
import { DisconnectReason } from '../node_modules/@whiskeysockets/baileys/lib/index.js';
import { getCodeFromWSError } from '../node_modules/@whiskeysockets/baileys/lib/Utils/generics.js';
import { shouldReconnectWhatsApp } from '../src/services/whatsapp/connection-lifecycle.mjs';
import { tunnelError } from '../src/infrastructure/worker-tunnel.mjs';

assert.equal(shouldReconnectWhatsApp({ disconnectCode: DisconnectReason.restartRequired, registered: false }), true);
assert.equal(shouldReconnectWhatsApp({ disconnectCode: DisconnectReason.connectionLost, registered: true }), true);
assert.equal(shouldReconnectWhatsApp({ disconnectCode: DisconnectReason.timedOut, registered: true }), true);
assert.equal(shouldReconnectWhatsApp({ disconnectCode: DisconnectReason.unavailableService, registered: true }), true);
assert.equal(shouldReconnectWhatsApp({ disconnectCode: null, registered: true }), true);

assert.equal(shouldReconnectWhatsApp({ disconnectCode: DisconnectReason.loggedOut, registered: true }), false);
assert.equal(shouldReconnectWhatsApp({ disconnectCode: DisconnectReason.connectionReplaced, registered: true }), false);
assert.equal(shouldReconnectWhatsApp({ disconnectCode: DisconnectReason.badSession, registered: true }), false);
assert.equal(shouldReconnectWhatsApp({ disconnectCode: DisconnectReason.multideviceMismatch, registered: true }), false);
assert.equal(shouldReconnectWhatsApp({ disconnectCode: DisconnectReason.forbidden, registered: true }), false);
assert.equal(shouldReconnectWhatsApp({ disconnectCode: DisconnectReason.timedOut, registered: false }), false);

// Worker tunnel failures are transient: through the WhatsApp client they must become a lost connection that
// reconnects, never the 500 "bad session" that leaves the number disconnected (seen when the panel restarted).
for (const [message, code] of [
  ['Worker did not open the connection in time.', 'ETIMEDOUT'],
  ['Worker could not connect.', 'ECONNREFUSED'],
  ['Worker tunnel closed.', 'ECONNRESET'],
]) {
  const disconnectCode = getCodeFromWSError(tunnelError(message, code));
  assert.equal(disconnectCode, DisconnectReason.connectionLost, message);
  assert.equal(shouldReconnectWhatsApp({ disconnectCode, registered: true }), true, message);
}
assert.equal(getCodeFromWSError(new Error('Worker did not open the connection in time.')), DisconnectReason.badSession,
  'Without a network code the client reports a bad session, which is why tunnel errors carry one.');

console.log('WHATSAPP_CONNECTION_LIFECYCLE=PASS');
