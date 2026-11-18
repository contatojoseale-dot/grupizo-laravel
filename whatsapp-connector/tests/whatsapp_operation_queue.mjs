import assert from 'node:assert/strict';
import {
  WhatsAppOperationQueue,
  isWhatsAppRateLimitError,
  whatsappOperationErrorResponse,
} from '../src/infrastructure/whatsapp-operation-queue.mjs';

let clock = Date.parse('2026-09-13T00:00:00Z');
const delays = [];
const queue = new WhatsAppOperationQueue({
  maxAttempts: 3,
  baseDelayMs: 100,
  circuitThreshold: 3,
  circuitCooldownMs: 1_000,
  now: () => clock,
  random: () => 0.5,
  sleep: async (milliseconds) => { delays.push(milliseconds); clock += milliseconds; },
});

assert.equal(isWhatsAppRateLimitError(Object.assign(new Error('rate-overlimit'), { statusCode: 503 })), true);
const normalized429 = whatsappOperationErrorResponse(Object.assign(new Error('Too Many Requests'), { statusCode: 429 }));
assert.equal(normalized429.statusCode, 429);
assert.equal(normalized429.body.code, 'WHATSAPP_RATE_LIMIT');
assert.equal(normalized429.body.retryable, true);
assert.doesNotMatch(normalized429.body.error, /500|internal server/i);

const disguised429 = whatsappOperationErrorResponse(Object.assign(new Error('rate-overlimit'), { statusCode: 503 }));
assert.equal(disguised429.statusCode, 429);
assert.equal(disguised429.body.code, 'WHATSAPP_RATE_LIMIT');

let attempts = 0;
const recovered = await queue.enqueue('connection-a', {
  operation: 'group_metadata',
  priority: 'high',
  idempotent: true,
  execute: async () => {
    attempts += 1;
    if (attempts < 3) throw Object.assign(new Error('Too Many Requests'), { statusCode: 429 });
    return { groupId: 'safe@g.us' };
  },
});
assert.equal(recovered.value.groupId, 'safe@g.us');
assert.equal(recovered.operation.attempts, 3);
assert.deepEqual(delays, [100, 200]);
assert.equal(queue.diagnostics('connection-a').retryCount, 2);

const order = [];
let releaseFirst;
const first = queue.enqueue('connection-b', {
  operation: 'running',
  priority: 'low',
  execute: () => new Promise((resolve) => { releaseFirst = () => { order.push('running'); resolve('first'); }; }),
});
const low = queue.enqueue('connection-b', { operation: 'low', priority: 'low', execute: async () => { order.push('low'); return 'low'; } });
const high = queue.enqueue('connection-b', { operation: 'high', priority: 'high', execute: async () => { order.push('high'); return 'high'; } });
await Promise.resolve();
releaseFirst();
await Promise.all([first, low, high]);
assert.deepEqual(order, ['running', 'high', 'low']);

let cachedCalls = 0;
await queue.enqueue('connection-c', {
  operation: 'entities', priority: 'low', idempotent: true, cacheKey: 'entities', allowStale: true,
  execute: async () => { cachedCalls += 1; return { groups: [1] }; },
});
const stale = await queue.enqueue('connection-c', {
  operation: 'entities', priority: 'low', idempotent: true, cacheKey: 'entities', allowStale: true,
  execute: async () => { throw Object.assign(new Error('429'), { statusCode: 429 }); },
});
assert.equal(stale.operation.stale, true);
assert.deepEqual(stale.value.groups, [1]);
assert.equal(cachedCalls, 1);

let parallel = 0;
let maximumParallel = 0;
const parallelQueue = new WhatsAppOperationQueue();
await Promise.all(['one', 'two', 'three'].map((operation) => parallelQueue.enqueue('same-connection', {
  operation,
  execute: async () => {
    parallel += 1;
    maximumParallel = Math.max(maximumParallel, parallel);
    await new Promise((resolve) => setTimeout(resolve, 5));
    parallel -= 1;
    return operation;
  },
})));
assert.equal(maximumParallel, 1);

let temporaryAttempts = 0;
const temporary = await parallelQueue.enqueue('temporary-connection', {
  operation: 'metadata',
  idempotent: true,
  execute: async () => {
    temporaryAttempts += 1;
    if (temporaryAttempts === 1) throw Object.assign(new Error('Service unavailable'), { statusCode: 503 });
    return 'available';
  },
});
assert.equal(temporary.value, 'available');
assert.equal(temporaryAttempts, 2);

let dangerousAttempts = 0;
await assert.rejects(parallelQueue.enqueue('dangerous-connection', {
  operation: 'send_message',
  idempotent: false,
  execute: async () => {
    dangerousAttempts += 1;
    throw Object.assign(new Error('Too Many Requests'), { statusCode: 429 });
  },
}));
assert.equal(dangerousAttempts, 1);

let circuitClock = 0;
const circuitQueue = new WhatsAppOperationQueue({
  maxAttempts: 1,
  circuitThreshold: 2,
  circuitCooldownMs: 100,
  now: () => circuitClock,
});
const rateFailure = () => Promise.reject(Object.assign(new Error('429'), { statusCode: 429 }));
await assert.rejects(circuitQueue.enqueue('circuit-connection', { operation: 'first', idempotent: true, execute: rateFailure }));
await assert.rejects(circuitQueue.enqueue('circuit-connection', { operation: 'second', idempotent: true, execute: rateFailure }));
assert.equal(circuitQueue.diagnostics('circuit-connection').circuitBreaker, 'open');
let halfOpenCalls = 0;
await assert.rejects(circuitQueue.enqueue('circuit-connection', {
  operation: 'blocked', idempotent: true, execute: async () => { halfOpenCalls += 1; },
}));
assert.equal(halfOpenCalls, 0);
circuitClock = 101;
assert.equal(circuitQueue.diagnostics('circuit-connection').circuitBreaker, 'half_open');
const halfOpen = await circuitQueue.enqueue('circuit-connection', {
  operation: 'probe', idempotent: true, execute: async () => { halfOpenCalls += 1; return 'recovered'; },
});
assert.equal(halfOpen.value, 'recovered');
assert.equal(halfOpenCalls, 1);
assert.equal(circuitQueue.diagnostics('circuit-connection').circuitBreaker, 'closed');

let pacedClock = 0;
const pacedSleeps = [];
const pacedQueue = new WhatsAppOperationQueue({
  minIntervalMs: 1_000,
  now: () => pacedClock,
  sleep: async (milliseconds) => { pacedSleeps.push(milliseconds); pacedClock += milliseconds; },
});
await Promise.all(['a', 'b', 'c'].map((operation) => pacedQueue.enqueue('paced-connection', {
  operation, execute: async () => { pacedClock += 200; return operation; },
})));
assert.deepEqual(pacedSleeps, [1_000, 1_000], 'each call starts at least the minimum interval after the previous one finished');

console.log('WhatsApp operation queue checks passed.');
