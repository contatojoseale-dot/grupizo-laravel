import { createChildGroup } from './community/create-child-group.mjs';

/** Provider steps shared by ordinary-group creation and template import. */
export function ordinaryGroupProvisionSteps(session, payload, { extractGroupId, applyPicture }) {
  const socket = session.socket;
  // Validate the provider contract before the ledger can claim external transport.
  // Missing SDK methods are a local capability failure, not an uncertain creation.
  const creationMethod = payload.communityId ? 'query' : 'groupCreate';
  if (typeof socket?.[creationMethod] !== 'function') {
    const error = new Error(`Group provisioning requires ${creationMethod} support.`);
    error.statusCode = 501;
    throw error;
  }
  return {
    external: async () => ({ groupId: extractGroupId(await (payload.communityId
      ? createChildGroup(socket, payload)
      : socket.groupCreate(payload.groupName, []))) }),
    subject: async (id) => socket.groupUpdateSubject(id, payload.groupName),
    description: async (id) => socket.groupUpdateDescription(id, payload.description || undefined),
    locked: async (id) => socket.groupSettingUpdate(id, payload.accessMode === 'private' ? 'locked' : 'unlocked'),
    announce: async (id) => socket.groupSettingUpdate(id, payload.adminOnly ? 'announcement' : 'not_announcement'),
    picture: async (id) => applyPicture(session, id, payload.picturePath),
    metadata: async (id) => {
      const code = await socket.groupInviteCode(id);
      if (typeof code !== 'string' || !/^[A-Za-z0-9_-]{8,64}$/.test(code))
        throw new Error('WhatsApp did not confirm an ordinary-group invitation.');
      const metadata = await socket.groupMetadata(id);
      if (metadata?.id !== id || !Array.isArray(metadata.participants)
        || (payload.communityId && metadata.linkedParent !== payload.communityId))
        throw new Error('WhatsApp did not confirm ordinary-group participants.');
      return { inviteUrl: `https://chat.whatsapp.com/${code}`, memberCount: metadata.participants.length };
    },
  };
}
