import assert from 'node:assert/strict';
import { createServer } from 'node:http';
import { createServer as createRedisFixture } from 'node:net';
import { once } from 'node:events';
import { createHmac } from 'node:crypto';

const connectionId = 'synthetic-lease-recovery';
const token = 'synthetic-lease-recovery-test-token';
const events = [];
const receiver = createServer(async (request, response) => {
  let body = '';
  for await (const chunk of request) body += chunk;
  const expectedSignature = createHmac('sha256', token).update(body).digest('hex');
  assert.equal(request.headers['x-grupizo-signature'], expectedSignature);
  events.push(JSON.parse(body));
  response.writeHead(204).end();
});
receiver.listen(0, '127.0.0.1');
await once(receiver, 'listening');
process.env.WHATSAPP_CONNECTOR_MEMBER_EVENT_CALLBACK_URL = `http://127.0.0.1:${receiver.address().port}/callback`;
process.env.WHATSAPP_CONNECTOR_API_TOKEN = token;
process.env.WHATSAPP_CONNECTOR_CALLBACK_TOKEN = token;
let owner = 'another-worker';
let acquisitionAttempts = 0;
const redis = createRedisFixture((socket) => {
  let input = '';
  socket.on('data', (chunk) => {
    input += chunk.toString();
    const parts = input.split('\r\n');
    const count = Number(parts[0].slice(1));
    if (parts.length < count * 2 + 2) return;
    const command = parts[2];
    if (command === 'SET') {
      acquisitionAttempts += 1;
      if (owner !== null) return socket.end('$-1\r\n');
      owner = parts[6];
      return socket.end('+OK\r\n');
    }
    assert.equal(command, 'EVAL');
    return socket.end(parts[10] === owner ? ':1\r\n' : ':0\r\n');
  });
});
redis.listen(0, '127.0.0.1');
await once(redis, 'listening');
process.env.REDIS_URL = `redis://127.0.0.1:${redis.address().port}`;
process.env.WHATSAPP_REQUIRE_REDIS_LOCKS = 'false';

try {
  const { handleSessionLeaseLost, startConnection } = await import('../src/connector/connection.mjs');
  const { sessions, reconnectTimers, whatsappRuntime } = await import('../src/connector/state.mjs');
  const { clearScheduledReconnect, connectedSession } = await import('../src/connector/sessions.mjs');

  let completeClose;
  let closeCalls = 0;
  const closing = new Promise((resolve) => { completeClose = resolve; });
  const session = {
    connectionId,
    status: 'connected',
    socket: { end: async () => { closeCalls += 1; await closing; } },
    authState: { creds: { registered: true } },
    credentialsSave: Promise.resolve(),
    statusCallback: Promise.resolve(),
  };
  sessions.set(connectionId, session);
  const recovery = handleSessionLeaseLost(connectionId);
  await handleSessionLeaseLost(connectionId);
  assert.equal(closeCalls, 1);
  assert.equal(session.status, 'connecting');
  assert.equal(reconnectTimers.has(connectionId), false);
  assert.throws(() => connectedSession(connectionId));
  completeClose();
  await recovery;
  assert.equal(events.length, 1);
  assert.equal(events[0].connectionId, connectionId);
  assert.equal(events[0].event.type, 'connection_disconnected');
  assert.equal(events[0].event.disconnectMessage, 'Redis session lease lost.');
  try {
    assert.equal(reconnectTimers.has(connectionId), true);
    assert.equal(await startConnection(connectionId, { reassignWorker: true }), session);
    assert.equal(reconnectTimers.has(connectionId), true);
    const deadline = Date.now() + 3_000;
    while ((acquisitionAttempts === 0 || !reconnectTimers.has(connectionId)) && Date.now() < deadline) {
      await new Promise((resolve) => setTimeout(resolve, 20));
    }
    assert.equal(acquisitionAttempts, 1);
    assert.equal(owner, 'another-worker');
    assert.equal(sessions.get(connectionId), session);
    assert.equal(reconnectTimers.has(connectionId), true);
  } finally {
    clearScheduledReconnect(connectionId);
  }

  owner = null;
  assert.equal(await whatsappRuntime.acquireSession(connectionId, { requireLock: true }), true);
  assert.equal(await whatsappRuntime.acquireSession(connectionId, { requireLock: true }), true);
  await new Promise((resolve, reject) => redis.close((error) => error ? reject(error) : resolve()));
  assert.equal(await whatsappRuntime.acquireSession(connectionId, { requireLock: true }), false);

  const unregistered = { ...session, leaseLost: false, socketClosed: false, authState: { creds: {} }, socket: { end: async () => {} } };
  sessions.set(connectionId, unregistered);
  await handleSessionLeaseLost(connectionId);
  assert.equal(unregistered.status, 'disconnected');
  assert.equal(reconnectTimers.has(connectionId), false);

  const waitingForWorker = { ...session, leaseLost: false, socketClosed: false, socket: null };
  sessions.set(connectionId, waitingForWorker);
  await handleSessionLeaseLost(connectionId);
  assert.equal(waitingForWorker.leaseLost, true);
  assert.equal(reconnectTimers.has(connectionId), false);
  assert.equal(events.length, 2);
} finally {
  receiver.close();
  if (redis.listening) redis.close();
}

console.log('WHATSAPP_LEASE_RECOVERY=PASS');
