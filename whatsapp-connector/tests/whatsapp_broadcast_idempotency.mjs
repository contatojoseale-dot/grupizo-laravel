import assert from 'node:assert/strict';
import {
  broadcastFailureStatus,
  pendingBroadcastTargetIds,
  recoverInterruptedTargetResults,
  settleAmbiguousTargetResults,
} from '../src/services/whatsapp/broadcast-delivery-policy.mjs';
import {
  broadcastOperationIdentity,
  previousBroadcastOperation,
} from '../src/services/whatsapp/broadcast-operation-identity.mjs';

assert.equal(broadcastFailureStatus({ deliveryAttempted: false, retryable: true }), 'retrying');
assert.equal(broadcastFailureStatus({ deliveryAttempted: false, retryable: false }), 'failed');
assert.equal(broadcastFailureStatus({ deliveryAttempted: true, retryable: true }), 'unconfirmed');
assert.equal(broadcastFailureStatus({ deliveryAttempted: true, retryable: false }), 'unconfirmed');

const targets = ['confirmed@g.us', 'timeout@g.us', 'failed-before-send@g.us', 'new@g.us'];
const retryTargets = pendingBroadcastTargetIds(targets, [
  { communityId: 'confirmed@g.us', status: 'confirmed', messageId: 'confirmed-id' },
  { communityId: 'timeout@g.us', status: 'unconfirmed', messageId: null },
  { communityId: 'failed-before-send@g.us', status: 'retrying', messageId: null },
]);

assert.deepEqual(retryTargets, ['failed-before-send@g.us', 'new@g.us']);
assert.equal(retryTargets.includes('confirmed@g.us'), false);
assert.equal(retryTargets.includes('timeout@g.us'), false);
const interrupted = recoverInterruptedTargetResults(['confirmed@g.us', 'attempted@g.us', 'not-started@g.us'], [
  { communityId: 'confirmed@g.us', status: 'confirmed', messageId: 'message-1' },
  { communityId: 'attempted@g.us', status: 'in_flight', messageId: 'message-2' },
], 'Worker restarted');
assert.deepEqual(interrupted.map((entry) => entry.status), ['confirmed', 'unconfirmed', 'unconfirmed']);
assert.equal(interrupted[1].messageId, 'message-2');
assert.deepEqual(pendingBroadcastTargetIds(['confirmed@g.us', 'attempted@g.us', 'not-started@g.us'], interrupted), []);
const ambiguous = settleAmbiguousTargetResults([
  { communityId: 'attempted@g.us', status: 'in_flight', messageId: 'provider-2' },
  { communityId: 'before-send@g.us', status: 'retrying' },
], 'Provider acknowledgement lost');
assert.equal(ambiguous[0].status, 'unconfirmed');
assert.equal(ambiguous[0].messageId, 'provider-2');
assert.deepEqual(pendingBroadcastTargetIds(['attempted@g.us', 'before-send@g.us'], ambiguous), ['before-send@g.us']);

const payload = { operationId: 'campaign-broadcast-500', scheduledAt: '2030-01-01T12:00:00Z' };
const normalized = { communityIds: ['target@g.us'], routes: [{ communityId: 'target@g.us', connectionId: 'account-1' }],
  message: 'Mensagem legítima', imagePath: null, audioPath: null, disableReplies: false, poll: null };
const identity = broadcastOperationIdentity('account-1', 'scheduled', payload, normalized);
assert.match(identity.operationHash, /^[a-f0-9]{64}$/);
const jobs = new Map([['job-1', { id: 'job-1', connectionId: 'account-1', ...identity, status: 'completed',
  results: [{ communityId: 'target@g.us', status: 'confirmed', messageId: 'provider-1' }] }]]);
assert.equal(previousBroadcastOperation(jobs.values(), identity, 'account-1')?.id, 'job-1');
assert.equal(previousBroadcastOperation(jobs.values(), identity, 'account-2'), null);
assert.throws(() => previousBroadcastOperation(jobs.values(), broadcastOperationIdentity('account-1', 'scheduled', payload,
  { ...normalized, message: 'Outro conteúdo' }), 'account-1'), { statusCode: 409 });
assert.throws(() => broadcastOperationIdentity('account-1', 'queue', { operationId: '../invalid' }, normalized), { statusCode: 422 });

console.log('WhatsApp broadcast idempotency checks passed.');
