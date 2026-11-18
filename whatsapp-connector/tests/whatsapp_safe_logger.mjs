import assert from 'node:assert/strict';
import { Writable } from 'node:stream';
import {
  createSafeLogger,
  installSafeConsole,
  sanitizeLogPayload,
  sanitizeLogText,
} from '../src/infrastructure/safe-logger.mjs';

const secret = 'SUPER_SECRET_SIGNAL_VALUE_123456789';
const payload = sanitizeLogPayload({
  connectionId: 'safe-connection',
  session: { currentRatchet: { privateKey: secret } },
  nested: {
    keys: { signedIdentityKey: Buffer.from(secret) },
    binary: Buffer.from(secret),
  },
  err: Object.assign(new Error(`Bearer ${secret}`), { statusCode: 429 }),
});

assert.equal(payload.connectionId, 'safe-connection');
assert.equal(payload.session, '[Redacted]');
assert.equal(payload.nested.keys, '[Redacted]');
assert.deepEqual(payload.nested.binary, { buffer_present: true, buffer_length: Buffer.byteLength(secret) });
assert.equal(payload.err.statusCode, 429);
assert.ok(!JSON.stringify(payload).includes(secret));
assert.ok(!sanitizeLogText(`postgres://user:${secret}@db/grupizo`).includes(secret));

let output = '';
const destination = new Writable({
  write(chunk, _encoding, callback) {
    output += chunk.toString();
    callback();
  },
});
const logger = createSafeLogger({ level: 'trace', destination });
logger.warn({ err: new Error(`Bearer ${secret}`), authState: { creds: secret }, raw: Buffer.from(secret) }, 'controlled failure');

assert.ok(output.includes('controlled failure'));
assert.ok(output.includes('buffer_length'));
assert.ok(!output.includes(secret));

const consoleOutput = [];
const controlledConsole = {
  error: (...args) => consoleOutput.push(args),
  info: (...args) => consoleOutput.push(args),
  warn: (...args) => consoleOutput.push(args),
};
installSafeConsole(controlledConsole);
controlledConsole.info('Closing session:', { session: { currentRatchet: { privateKey: secret } }, raw: Buffer.from(secret) });
assert.ok(JSON.stringify(consoleOutput).includes('buffer_length'));
assert.ok(!JSON.stringify(consoleOutput).includes(secret));
console.log('WhatsApp safe logger checks passed.');
