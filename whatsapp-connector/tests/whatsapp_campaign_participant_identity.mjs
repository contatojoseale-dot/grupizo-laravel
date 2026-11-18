import assert from 'node:assert/strict';
import { findCampaignParticipantSnapshot } from '../src/services/whatsapp/campaign-participant-identity.mjs';

const sameUser = (left, right) => left.replace(/:\d+(?=@)/u, '') === right.replace(/:\d+(?=@)/u, '');
const resolvePhoneJid = async (participant) => participant?.resolvedPhoneJid ?? null;

{
  const canonical = '5516991234567@s.whatsapp.net';
  const legacy = '551691234567@s.whatsapp.net';
  const snapshot = await findCampaignParticipantSnapshot({
    metadataSources: [{ participants: [
      { id: legacy, admin: null },
      { id: canonical, admin: 'admin' },
    ] }],
    identityJids: [canonical, legacy],
    resolvePhoneJid,
    sameUser,
  });
  assert.equal(snapshot.participantJid, canonical);
  assert.equal(snapshot.administrator, true);
}

{
  const canonical = '5516991234567@s.whatsapp.net';
  const legacy = '551691234567@s.whatsapp.net';
  const snapshot = await findCampaignParticipantSnapshot({
    metadataSources: [
      { participants: [] },
      { participants: [{ id: legacy, admin: null }] },
    ],
    identityJids: [canonical, legacy],
    resolvePhoneJid,
    sameUser,
  });
  assert.equal(snapshot.participantJid, legacy);
  assert.equal(snapshot.administrator, false);
}

{
  const ownLid = '123456789012345@lid';
  const snapshot = await findCampaignParticipantSnapshot({
    metadataSources: [{ participants: [{ id: '551691234567@s.whatsapp.net', lid: ownLid, admin: 'superadmin' }] }],
    identityJids: ['5516991234567@s.whatsapp.net', '551691234567@s.whatsapp.net', ownLid],
    resolvePhoneJid,
    sameUser,
  });
  assert.equal(snapshot.administrator, true);
}

console.log('WHATSAPP_CAMPAIGN_PARTICIPANT_IDENTITY=PASS');
