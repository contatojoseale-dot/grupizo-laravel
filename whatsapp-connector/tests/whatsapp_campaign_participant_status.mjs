import assert from 'node:assert/strict';
import { readCampaignParticipantStatus, readCampaignTargetMetadata } from '../src/services/whatsapp/campaign-participant-status.mjs';

const participant = '5511999999999@s.whatsapp.net';
const settings = { targetType: 'community', targetId: '12345678@g.us',
  identityJids: [participant], resolvePhoneJid: async () => null,
  sameUser: (left, right) => left === right };
let mainReads = 0;
let announcementReads = 0;
const mainAdmin = { participants: [{ id: participant, admin: 'admin' }] };
const absent = { participants: [] };
const announcementAdmin = { participants: [{ id: participant, admin: 'superadmin' }] };
const status = async (main, announcement) => readCampaignParticipantStatus({ ...settings,
  readMainMetadata: async () => { mainReads++; return main; },
  readAnnouncementMetadata: async () => { announcementReads++; return announcement; },
});
assert.deepEqual(await status(mainAdmin, announcementAdmin), {
  present: true, administrator: true, announcementAdministrator: true, confirmed: true,
});
assert.equal((await status(absent, announcementAdmin)).confirmed, false,
  'Announcement administration alone must not prove Community membership.');
assert.equal((await status(mainAdmin, absent)).confirmed, false,
  'Community administration alone must not prove announcement access.');
assert.equal(mainReads, 3);
assert.equal(announcementReads, 3);
assert.deepEqual(await readCampaignParticipantStatus({ ...settings, targetType: 'group',
  readMainMetadata: async () => mainAdmin }), {
  present: true, administrator: true, announcementAdministrator: true, confirmed: true,
});
await assert.rejects(() => readCampaignParticipantStatus({ ...settings,
  readMainMetadata: async () => { throw new Error('Provider unavailable'); },
  readAnnouncementMetadata: async () => announcementAdmin,
}), /Provider unavailable/);
const queries = [];
const socket = {
  communityMetadata: async (id) => { queries.push(['community', id]); throw new TypeError("Cannot read properties of undefined (reading 'attrs')"); },
  groupMetadata: async (id) => { queries.push(['group', id]); return mainAdmin; },
};
assert.equal(await readCampaignTargetMetadata(socket, settings.targetId, 'community'), mainAdmin);
assert.deepEqual(queries, [['community', settings.targetId], ['group', settings.targetId]]);
assert.equal((await readCampaignParticipantStatus({ ...settings,
  readMainMetadata: (id, type) => readCampaignTargetMetadata(socket, id, type),
  readAnnouncementMetadata: async () => absent,
})).confirmed, false, 'Parent fallback must not bypass independent announcement verification.');
await assert.rejects(() => readCampaignTargetMetadata({ ...socket,
  groupMetadata: async () => { throw new Error('Both parent reads unavailable'); },
}, settings.targetId, 'community'), /Both parent reads unavailable/);
let communityCalls = 0;
assert.equal(await readCampaignTargetMetadata({ ...socket,
  communityMetadata: async () => { communityCalls++; return mainAdmin; },
  groupMetadata: async () => { throw new Error('Unnecessary fallback'); },
}, settings.targetId, 'community'), mainAdmin);
assert.equal(communityCalls, 1);
console.log('Campaign participant status: same-parent read fallback and separate admin roles OK');
