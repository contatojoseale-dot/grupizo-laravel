// Incoming messages for automations and community participant events.
import { logger } from './state.mjs';
import { isValidGroupId } from './util.mjs';
import { isOwnWelcomeRecipient, participantDirectJid, participantPhoneJid, postCommunityMemberCallback, resolveCommunityParticipantContext, resolvedParticipantName } from './welcome.mjs';
import { resolveCommunityAnnouncementDestination } from './broadcast-send.mjs';

export const processAutomationIncomingMessage = async (session, message) => {
  const key = message?.key;
  const remoteJid = typeof key?.remoteJid === 'string' ? key.remoteJid : '';
  const isGroup = remoteJid.endsWith('@g.us');
  const isLid = /^[0-9]+(?::[0-9]+)?@lid$/.test(remoteJid);
  if (!isGroup && !isLid && !remoteJid.endsWith('@s.whatsapp.net')) return;
  const targetJid = isLid
    ? await resolveParticipantPhoneJid(session, { lid: remoteJid, phoneNumber: key.remoteJidAlt }) ?? remoteJid
    : remoteJid;
  const content = message?.message || {};
  const text = content.conversation
    || content.extendedTextMessage?.text
    || content.imageMessage?.caption
    || content.videoMessage?.caption
    || content.documentMessage?.caption
    || '';
  let origin = isGroup ? 'groups' : 'private';
  let communityId = null;
  if (origin === 'groups') {
    try {
      const metadata = await session.socket.groupMetadata(remoteJid);
      if (metadata?.isCommunity === true || metadata?.isCommunityAnnounce === true || typeof metadata?.linkedParent === 'string') {
        origin = 'communities';
        communityId = metadata?.isCommunity === true ? remoteJid : (metadata?.linkedParent || remoteJid);
      }
    } catch {
      // The message is still useful as a regular group event when metadata is unavailable.
    }
  }
  const participantJid = isGroup ? (typeof key?.participant === 'string' ? key.participant : '') : targetJid;
  await postCommunityMemberCallback(session.connectionId, {
    type: 'message_received',
    messageId: typeof key?.id === 'string' ? key.id : '',
    targetJid,
    communityId,
    participantJid,
    participantName: typeof message?.pushName === 'string' ? message.pushName.slice(0, 120) : null,
    origin,
    fromMe: key?.fromMe === true,
    text: typeof text === 'string' ? text.slice(0, 32_000) : '',
    messageType: Object.keys(content)[0] || 'unknown',
    occurredAt: new Date(Number(message?.messageTimestamp || 0) * 1000 || Date.now()).toISOString(),
  });
};
const currentCommunityMemberCount = async (session, context) => {
  if (context.metadata?.isCommunityAnnounce === true && Array.isArray(context.metadata.participants)) {
    return context.metadata.participants.length;
  }
  try {
    const announcement = await resolveCommunityAnnouncementDestination(session, context.communityId);
    if (Array.isArray(announcement.metadata?.participants)) return announcement.metadata.participants.length;
  } catch (error) {
    logger.debug({ err: error, connectionId: session.connectionId, communityId: context.communityId }, 'Unable to resolve announcement group for Community member event');
  }
  return Array.isArray(context.metadata?.participants) ? context.metadata.participants.length : 0;
};
export const processCommunityParticipantEvent = async (session, update) => {
  if (!['add', 'remove'].includes(update?.action) || !isValidGroupId(update?.id)) return;
  const context = await resolveCommunityParticipantContext(session, update);
  if (!context) return;
  const resolvedParticipants = await Promise.all((Array.isArray(update.participants) ? update.participants : [])
    // Prefer the stable telephone JID, including the LID mapping exposed by
    // recent WhatsApp versions. LID remains only as a metric fallback.
    .map(async (participant) => ({
      jid: await resolveParticipantPhoneJid(session, participant) ?? participantDirectJid(participant),
      name: resolvedParticipantName(session, participant),
    })));
  const participants = [...new Map(resolvedParticipants
    .filter((participant) => participant.jid !== null)
    .map((participant) => [participant.jid, participant])).values()]
    .filter((participant) => !isOwnWelcomeRecipient(session, participant.jid));
  if (participants.length === 0) return;

  const memberCount = await currentCommunityMemberCount(session, context);
  const occurredAt = new Date().toISOString();
  await Promise.all(participants.map((participant) => postCommunityMemberCallback(session.connectionId, {
    type: update.action,
    communityId: context.communityId,
    groupId: context.groupId,
    groupName: context.groupName,
    participantJid: participant.jid,
    participantName: participant.name,
    memberCount,
    occurredAt,
  })));
};
const participantLid = (participant) => {
  const candidates = typeof participant === 'string' ? [participant] : [participant?.lid, participant?.id];
  return candidates.find((candidate) => typeof candidate === 'string' && candidate.endsWith('@lid')) ?? null;
};
// Resolve LIDs using WhatsApp's alternate address or the session mapping.
export const resolveParticipantPhoneJid = async (session, participant) => {
  const direct = participantPhoneJid(participant);
  if (direct) return direct.replace(/:\d+(?=@s\.whatsapp\.net$)/, '');
  const lid = participantLid(participant);
  const lidMapping = session.socket?.signalRepository?.lidMapping;
  if (!lid || typeof lidMapping?.getPNForLID !== 'function') return null;
  try {
    const phone = await lidMapping.getPNForLID(lid);
    return typeof phone === 'string' && /^[0-9]+(?::[0-9]+)?@s\.whatsapp\.net$/.test(phone)
      ? phone.replace(/:\d+(?=@s\.whatsapp\.net$)/, '')
      : null;
  } catch (error) {
    logger.debug({ err: error, connectionId: session.connectionId }, 'Unable to resolve participant LID');
    return null;
  }
};
export const normalizedJidPhone = (jid) => typeof jid === 'string'
  ? jid.replace(/@.*$/u, '').replace(/:\d+$/u, '').replace(/\D+/gu, '')
  : '';
