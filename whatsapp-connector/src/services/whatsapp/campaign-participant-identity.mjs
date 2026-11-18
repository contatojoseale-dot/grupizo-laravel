const participantJids = (participant) => (typeof participant === 'string'
  ? [participant]
  : [participant?.id, participant?.phoneNumber, participant?.lid]
    .filter((jid) => typeof jid === 'string' && jid !== ''));

const isAdministrator = (participant) => participant && typeof participant === 'object'
  && ['admin', 'superadmin'].includes(String(participant.admin ?? '').toLowerCase());

/**
 * Procura o participante respeitando rigorosamente a ordem das identidades.
 * Para brasileiros, o chamador informa primeiro o JID canônico e depois a
 * alternativa sem o nono dígito. LIDs da sessão ficam por último.
 */
export const findCampaignParticipantSnapshot = async ({
  metadataSources,
  identityJids,
  resolvePhoneJid,
  sameUser,
}) => {
  if (!Array.isArray(metadataSources) || !Array.isArray(identityJids)
    || typeof resolvePhoneJid !== 'function' || typeof sameUser !== 'function') {
    throw new TypeError('Invalid campaign participant identity dependencies.');
  }

  const entries = [];
  for (const source of metadataSources) {
    for (const participant of Array.isArray(source?.participants) ? source.participants : []) {
      const directJids = participantJids(participant);
      const resolvedPhoneJid = await resolvePhoneJid(participant);
      entries.push({
        participant,
        directJids,
        resolvedPhoneJid: typeof resolvedPhoneJid === 'string' ? resolvedPhoneJid : null,
      });
    }
  }

  let firstMatch = null;
  for (const identityJid of identityJids.filter((jid) => typeof jid === 'string' && jid !== '')) {
    for (const entry of entries) {
      const directMatch = entry.directJids.find((jid) => sameUser(jid, identityJid));
      const phoneMatch = !directMatch && entry.resolvedPhoneJid && sameUser(entry.resolvedPhoneJid, identityJid)
        ? entry.resolvedPhoneJid
        : null;
      const matchedJid = directMatch ?? phoneMatch;
      if (!matchedJid) continue;

      const snapshot = {
        participantJid: matchedJid,
        administrator: isAdministrator(entry.participant),
      };
      if (snapshot.administrator) return snapshot;
      firstMatch ??= snapshot;
    }
  }

  return firstMatch ?? { participantJid: null, administrator: false };
};
