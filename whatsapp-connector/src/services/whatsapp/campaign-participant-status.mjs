import { findCampaignParticipantSnapshot } from './campaign-participant-identity.mjs';

/** Both reads address the same parent JID; never substitute announcement membership. */
export const readCampaignTargetMetadata = async (socket, targetId, targetType) => {
  if (targetType === 'community') {
    try {
      return await socket.communityMetadata(targetId);
    } catch {
      // Current Web responses can break Baileys' Community-specific parser.
      // The standard metadata query remains a fresh read of this exact JID.
      return socket.groupMetadata(targetId);
    }
  }
  return socket.groupMetadata(targetId);
};

/** Requires separate fresh metadata for the Community and its announcement group. */
export const readCampaignParticipantStatus = async ({
  targetType, targetId, identityJids, readMainMetadata, readAnnouncementMetadata,
  resolvePhoneJid, sameUser,
}) => {
  if (!['community', 'group'].includes(targetType) || typeof targetId !== 'string'
    || !Array.isArray(identityJids) || typeof readMainMetadata !== 'function'
    || typeof resolvePhoneJid !== 'function' || typeof sameUser !== 'function'
    || (targetType === 'community' && typeof readAnnouncementMetadata !== 'function')) {
    throw new TypeError('Invalid campaign participant status dependencies.');
  }
  const snapshot = async (metadata) => findCampaignParticipantSnapshot({
    metadataSources: [metadata], identityJids, resolvePhoneJid, sameUser,
  });
  const main = await snapshot(await readMainMetadata(targetId, targetType));
  const announcement = targetType === 'community'
    ? await snapshot(await readAnnouncementMetadata(targetId)) : null;
  const announcementAdministrator = announcement?.administrator ?? true;
  return { present: main.participantJid !== null, administrator: main.administrator,
    announcementAdministrator, confirmed: main.administrator && announcementAdministrator };
};
