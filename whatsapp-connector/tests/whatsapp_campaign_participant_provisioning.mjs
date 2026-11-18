import assert from 'node:assert/strict';
import {
  campaignInviteCode,
  provisionCampaignParticipantTargets,
} from '../src/services/whatsapp/campaign-participant-provisioning.mjs';

const target = (sequence = 1) => ({
  type: 'community',
  id: `12000000000${sequence}@g.us`,
  inviteUrl: `https://chat.whatsapp.com/InviteCode${sequence}ABC`,
});

assert.equal(campaignInviteCode('https://chat.whatsapp.com/InviteCode1ABC'), 'InviteCode1ABC');
assert.equal(campaignInviteCode('https://example.test/InviteCode1ABC'), null);

{
  const waits = [];
  const result = await provisionCampaignParticipantTargets({
    targets: [target(1), target(2)],
    provisionByAdministrator: async () => {},
    joinByParticipant: async () => assert.fail('fallback não deveria executar'),
    promoteByAdministrator: async () => assert.fail('fallback não deveria executar'),
    wait: async (milliseconds) => waits.push(milliseconds),
  });
  assert.equal(result.confirmed, 2);
  assert.equal(result.failed, 0);
  assert.deepEqual(result.results.map((entry) => entry.method), ['administrator', 'administrator']);
  assert.deepEqual(waits, [4_000]);
}

{
  let attempts = 0;
  const waits = [];
  const result = await provisionCampaignParticipantTargets({
    targets: [target(1)],
    provisionByAdministrator: async () => {
      attempts += 1;
      if (attempts === 1) throw new Error('rate-overlimit');
    },
    joinByParticipant: async () => assert.fail('fallback não deveria executar após retry bem-sucedido'),
    promoteByAdministrator: async () => assert.fail('fallback não deveria executar após retry bem-sucedido'),
    wait: async (milliseconds) => waits.push(milliseconds),
  });
  assert.equal(attempts, 2);
  assert.equal(result.confirmed, 1);
  assert.deepEqual(waits, [8_000]);
}

{
  const calls = [];
  const result = await provisionCampaignParticipantTargets({
    targets: [target(1)],
    provisionByAdministrator: async () => {
      calls.push('administrator');
      throw new Error('bad-request');
    },
    joinByParticipant: async (_target, inviteCode) => calls.push(`join:${inviteCode}`),
    promoteByAdministrator: async () => calls.push('promote'),
    wait: async (milliseconds) => calls.push(`wait:${milliseconds}`),
  });
  assert.equal(result.confirmed, 1);
  assert.equal(result.results[0].method, 'participant_invite');
  assert.deepEqual(calls, ['administrator', 'join:InviteCode1ABC', 'wait:2000', 'promote']);
}

{
  const calls = [];
  let participantCanAccess = false;
  const result = await provisionCampaignParticipantTargets({
    targets: [target(1)],
    provisionByAdministrator: async () => calls.push('administrator'),
    joinByParticipant: async (_target, inviteCode) => {
      calls.push(`join:${inviteCode}`);
      participantCanAccess = true;
    },
    promoteByAdministrator: async () => calls.push('promote'),
    verifyParticipant: async () => {
      calls.push('verify');
      if (!participantCanAccess) throw new Error('forbidden');
    },
    wait: async (milliseconds) => calls.push(`wait:${milliseconds}`),
  });
  assert.equal(result.confirmed, 1);
  assert.equal(result.failed, 0);
  assert.equal(result.results[0].method, 'participant_invite');
  assert.deepEqual(calls, [
    'administrator',
    'verify',
    'join:InviteCode1ABC',
    'wait:2000',
    'promote',
    'verify',
  ]);
}

{
  const result = await provisionCampaignParticipantTargets({
    targets: [{ ...target(1), inviteUrl: null }],
    provisionByAdministrator: async () => { throw new Error('forbidden'); },
    joinByParticipant: async () => assert.fail('convite ausente não pode iniciar fallback'),
    promoteByAdministrator: async () => assert.fail('convite ausente não pode promover'),
    wait: async () => {},
  });
  assert.equal(result.failed, 1);
  assert.equal(result.results[0].errorCode, 'invite_unavailable');
  assert.equal(result.results[0].administratorErrorCode, 'destination_inaccessible');
}

{
  const result = await provisionCampaignParticipantTargets({
    targets: [target(1)],
    provisionByAdministrator: async () => { throw new Error('bad-request'); },
    joinByParticipant: async () => { throw new Error('community capacity full'); },
    promoteByAdministrator: async () => assert.fail('não deve promover quando o WhatsApp recusa a entrada'),
    wait: async () => {},
  });
  assert.equal(result.failed, 1);
  assert.equal(result.results[0].errorCode, 'capacity_reached');
}

console.log('WHATSAPP_CAMPAIGN_PARTICIPANT_PROVISIONING=PASS');
