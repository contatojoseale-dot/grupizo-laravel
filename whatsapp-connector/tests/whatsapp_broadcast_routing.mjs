import assert from 'node:assert/strict';
import {
  broadcastConnectionCandidates,
  broadcastRequestPayload,
  normalizeBroadcastRoutes,
} from '../src/services/whatsapp/broadcast-routing.mjs';

const communities = ['120000000001@g.us', '120000000002@g.us', '120000000003@g.us'];
const requestRoutes = [{
  communityId: communities[0],
  connectionId: 'conn-secondary',
  fallbackConnectionIds: ['conn-primary'],
}];

assert.deepEqual(broadcastRequestPayload({
  communityIds: [communities[0]],
  message: 'Teste',
  routes: requestRoutes,
}), {
  communityIds: [communities[0]],
  message: 'Teste',
  imagePath: undefined,
  audioPath: undefined,
  scheduledAt: undefined,
  disableReplies: undefined,
  poll: undefined,
  routes: requestRoutes,
  operationId: undefined,
});

assert.deepEqual(normalizeBroadcastRoutes(communities, undefined, 'conn-primary'), [
  { communityId: communities[0], connectionId: 'conn-primary' },
  { communityId: communities[1], connectionId: 'conn-primary' },
  { communityId: communities[2], connectionId: 'conn-primary' },
]);

assert.deepEqual(normalizeBroadcastRoutes(communities, [
  { communityId: communities[1], connectionId: 'conn-secondary' },
  { communityId: communities[0], connectionId: 'conn-primary' },
  { communityId: communities[2], connectionId: 'conn-primary' },
], 'conn-primary'), [
  { communityId: communities[0], connectionId: 'conn-primary' },
  { communityId: communities[1], connectionId: 'conn-secondary' },
  { communityId: communities[2], connectionId: 'conn-primary' },
]);

assert.deepEqual(broadcastConnectionCandidates('conn-secondary', ['conn-third'], 'conn-primary'), [
  'conn-secondary',
  'conn-third',
  'conn-primary',
]);
assert.deepEqual(broadcastConnectionCandidates('conn-primary', [], 'conn-primary'), ['conn-primary']);
assert.deepEqual(broadcastConnectionCandidates('conn-secondary', [], 'conn-primary', true), ['conn-secondary']);
assert.throws(() => broadcastConnectionCandidates('../invalid', [], 'conn-primary'));

assert.deepEqual(normalizeBroadcastRoutes([communities[0]], [{
  communityId: communities[0], connectionId: 'conn-secondary', strictSender: true,
}], 'conn-primary'), [{ communityId: communities[0], connectionId: 'conn-secondary', strictSender: true }]);
assert.throws(() => normalizeBroadcastRoutes([communities[0]], [{
  communityId: communities[0], connectionId: 'conn-secondary', strictSender: true,
  fallbackConnectionIds: ['conn-primary'],
}], 'conn-primary'));

assert.deepEqual(normalizeBroadcastRoutes([communities[0]], [{
  communityId: communities[0],
  connectionId: 'conn-secondary',
  fallbackConnectionIds: ['conn-primary', 'conn-secondary', 'conn-primary'],
}], 'conn-primary'), [{
  communityId: communities[0],
  connectionId: 'conn-secondary',
  fallbackConnectionIds: ['conn-primary'],
}]);

for (const invalidRoutes of [
  [{ communityId: communities[0], connectionId: 'conn-primary' }],
  communities.map(() => ({ communityId: communities[0], connectionId: 'conn-primary' })),
  communities.map((communityId, index) => ({ communityId: index === 2 ? '999@g.us' : communityId, connectionId: 'conn-primary' })),
  communities.map((communityId) => ({ communityId, connectionId: '../invalid' })),
]) {
  assert.throws(() => normalizeBroadcastRoutes(communities, invalidRoutes, 'conn-primary'));
}

console.log('WHATSAPP_BROADCAST_ROUTING=PASS');
