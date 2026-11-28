import assert from 'node:assert/strict';
import { once } from 'node:events';
import { createServer } from 'node:net';
import { createWhatsAppRedisRuntime } from '../src/infrastructure/redis-runtime.mjs';

let mode = 'close';
const sockets = new Set();
const server = createServer((socket) => {
  sockets.add(socket);
  socket.once('close', () => sockets.delete(socket));
  socket.once('error', () => socket.destroy());
  socket.once('data', () => {
    if (mode === 'close') return socket.end();
    if (mode === 'ready') return socket.end('+OK\r\n');
    const drip = setInterval(() => socket.write('+'), 20);
    socket.once('close', () => clearInterval(drip));
  });
});

server.listen(0, '127.0.0.1');
await once(server, 'listening');
process.env.REDIS_URL = `redis://127.0.0.1:${server.address().port}`;
process.env.REDIS_CONNECT_TIMEOUT_MS = '100';
process.env.WHATSAPP_REQUIRE_REDIS_LOCKS = 'true';
const runtime = createWhatsAppRedisRuntime({ logger: { warn() {} } });

const acquire = async () => {
  let watchdog;
  try {
    return await Promise.race([
      runtime.acquireSession('synthetic-connection'),
      new Promise((_, reject) => {
        watchdog = setTimeout(() => reject(new Error('Redis acquisition did not settle')), 1_500);
      }),
    ]);
  } finally {
    clearTimeout(watchdog);
  }
};

try {
  assert.equal(await acquire(), false, 'an early close fails closed');
  mode = 'partial';
  assert.equal(await acquire(), false, 'partial data cannot reset the command deadline');
  mode = 'ready';
  assert.equal(await acquire(), true, 'a later request can acquire a lease');
} finally {
  for (const socket of sockets) socket.destroy();
  server.close();
}
