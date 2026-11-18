// Campaign participants: administrator changes, provisioning and status (moved verbatim from server.mjs).
import { areJidsSameUser } from '@whiskeysockets/baileys';
import { provisionCampaignParticipantTargets } from '../services/whatsapp/campaign-participant-provisioning.mjs';
import { readCampaignParticipantStatus, readCampaignTargetMetadata } from '../services/whatsapp/campaign-participant-status.mjs';
import { findCampaignParticipantSnapshot } from '../services/whatsapp/campaign-participant-identity.mjs';
import { areEquivalentWhatsAppPhones, equivalentBrazilianPhones, resolveRegisteredWhatsAppPhone } from '../services/whatsapp/brazilian-phone-resolver.mjs';
import { logger } from './state.mjs';
import { isValidConnectionId, isValidGroupId } from './util.mjs';
import { connectedSession } from './sessions.mjs';
import { broadcastPause } from './broadcast-validation.mjs';
import { participantPhoneJid } from './welcome.mjs';
import { normalizedJidPhone, resolveParticipantPhoneJid } from './incoming.mjs';
import { resolveCommunityAnnouncementDestination } from './broadcast-send.mjs';

export const ownSessionJids = (session) => [
  session.authState?.creds?.me?.id,
  session.authState?.creds?.me?.lid,
  session.socket?.user?.id,
  session.socket?.user?.lid,
].filter((jid) => typeof jid === 'string' && jid !== '');
export const matchedParticipantJid = async (session, participants, targetIdentity) => {
  const targetJids = [...new Set((Array.isArray(targetIdentity) ? targetIdentity : [targetIdentity])
    .filter((jid) => typeof jid === 'string' && jid !== ''))];
  const targetPhones = [...new Set(targetJids.flatMap((jid) => equivalentBrazilianPhones(normalizedJidPhone(jid))))];
  for (const participant of Array.isArray(participants) ? participants : []) {
    const participantJids = typeof participant === 'string'
      ? [participant]
      : [participant?.id, participant?.lid, participant?.phoneNumber]
        .filter((jid) => typeof jid === 'string' && jid !== '');
    const exactJid = participantJids.find((jid) => targetJids.some((targetJid) => areJidsSameUser(jid, targetJid)));
    if (exactJid) return exactJid;
    const phoneJid = await resolveParticipantPhoneJid(session, participant);
    if (phoneJid && targetPhones.some((targetPhone) => (
      areEquivalentWhatsAppPhones(normalizedJidPhone(phoneJid), targetPhone)
    ))) {
      return typeof participant === 'string'
        ? participant
        : (participant?.id ?? participant?.lid ?? participant?.phoneNumber ?? phoneJid);
    }
  }
  return null;
};
export const assertParticipantRemoval = (providerResult) => {
  if (!Array.isArray(providerResult) || providerResult.length === 0
    || providerResult.some((item) => String(item?.status ?? '') !== '200')) {
    throw new Error('WhatsApp did not confirm participant removal.');
  }
};
const assertParticipantChange = (providerResult, operation) => {
  const acceptedStatuses = operation === 'add' ? new Set(['200', '409']) : new Set(['200']);
  const rejected = Array.isArray(providerResult)
    ? providerResult.find((item) => !acceptedStatuses.has(String(item?.status ?? '')))
    : null;
  if (!Array.isArray(providerResult) || providerResult.length === 0 || rejected) {
    const providerStatus = String(rejected?.status ?? '').toLowerCase();
    const error = new Error(`WhatsApp did not confirm participant ${operation}.`);
    if (providerStatus === '429' || providerStatus.includes('rate-overlimit')) {
      error.message = 'rate-overlimit';
      error.statusCode = 429;
      error.retryable = true;
    } else if (providerStatus === '403' || providerStatus.includes('forbidden')) {
      error.message = 'forbidden';
      error.statusCode = 403;
    } else if (providerStatus === '400' || providerStatus.includes('bad-request')) {
      error.message = 'bad-request';
      error.statusCode = 400;
    } else {
      error.statusCode = 502;
    }
    throw error;
  }
};
const updateCampaignParticipantByAdministrator = async (session, target, participantJid, operation) => {
  const updaters = [];
  if (target.type === 'community' && typeof session.socket.communityParticipantsUpdate === 'function') {
    updaters.push(session.socket.communityParticipantsUpdate.bind(session.socket));
  }
  if (typeof session.socket.groupParticipantsUpdate === 'function') {
    updaters.push(session.socket.groupParticipantsUpdate.bind(session.socket));
  }
  if (updaters.length === 0) {
    const error = new Error('Participant management is unavailable.');
    error.statusCode = 501;
    throw error;
  }

  let lastError = null;
  for (const updater of updaters) {
    try {
      const providerResult = await updater(target.id, [participantJid], operation);
      assertParticipantChange(providerResult, operation);
      return;
    } catch (error) {
      lastError = error;
    }
  }
  throw lastError ?? new Error(`WhatsApp did not confirm participant ${operation}.`);
};
const campaignParticipantMetadataSources = async (session, target) => {
  const sources = [];
  let firstError = null;
  if (target.type === 'community' && typeof session.socket.communityMetadata === 'function') {
    try {
      sources.push(await session.socket.communityMetadata(target.id));
    } catch (error) {
      firstError ??= error;
    }
  }
  if (sources.length === 0 || target.type !== 'community') {
    try {
      sources.push(await session.socket.groupMetadata(target.id));
    } catch (error) {
      firstError ??= error;
    }
  }
  if (target.type === 'community') {
    try {
      const announcement = await resolveCommunityAnnouncementDestination(session, target.id);
      if (!sources.includes(announcement.metadata)) sources.push(announcement.metadata);
    } catch (error) {
      firstError ??= error;
    }
  }
  if (sources.length === 0) throw firstError ?? new Error('Unable to load campaign destination metadata.');
  return sources;
};
const campaignParticipantSnapshot = async (session, target, participantIdentityJids) => {
  const metadataSources = await campaignParticipantMetadataSources(session, target);
  return findCampaignParticipantSnapshot({
    metadataSources,
    identityJids: participantIdentityJids,
    resolvePhoneJid: (participant) => resolveParticipantPhoneJid(session, participant),
    sameUser: areJidsSameUser,
  });
};
const provisionCampaignAnnouncementByAdministrator = async (
  session,
  groupId,
  participantPhoneJid,
  participantIdentityJids,
  allowAdd,
) => {
  if (typeof session.socket.groupMetadata !== 'function'
    || typeof session.socket.groupParticipantsUpdate !== 'function') {
    const error = new Error('Announcement group participant management is unavailable.');
    error.statusCode = 501;
    throw error;
  }

  const snapshotForAnnouncement = async () => findCampaignParticipantSnapshot({
    metadataSources: [await session.socket.groupMetadata(groupId)],
    identityJids: participantIdentityJids,
    resolvePhoneJid: (participant) => resolveParticipantPhoneJid(session, participant),
    sameUser: areJidsSameUser,
  });

  let snapshot = await snapshotForAnnouncement();
  if (!snapshot.participantJid && allowAdd) {
    const added = await session.socket.groupParticipantsUpdate(groupId, [participantPhoneJid], 'add');
    assertParticipantChange(added, 'add');
    await broadcastPause(700);
    snapshot = await snapshotForAnnouncement();
  }
  if (!snapshot.participantJid) {
    const error = new Error('Participant is not visible in the announcement group.');
    error.statusCode = 409;
    throw error;
  }
  if (!snapshot.administrator) {
    const promoted = await session.socket.groupParticipantsUpdate(groupId, [snapshot.participantJid], 'promote');
    assertParticipantChange(promoted, 'promote');
    await broadcastPause(700);
    snapshot = await snapshotForAnnouncement();
  }
  if (!snapshot.administrator) {
    const error = new Error('WhatsApp did not confirm participant promotion in the announcement group.');
    error.statusCode = 502;
    throw error;
  }
};
const provisionCampaignParticipantByAdministrator = async (session, target, participantPhoneJid, participantIdentityJids, allowAdd) => {
  let snapshot = await campaignParticipantSnapshot(session, target, participantIdentityJids);
  if (!snapshot.participantJid && allowAdd) {
    await updateCampaignParticipantByAdministrator(session, target, participantPhoneJid, 'add');
    await broadcastPause(700);
    snapshot = await campaignParticipantSnapshot(session, target, participantIdentityJids);
  }
  if (!snapshot.participantJid) {
    const error = new Error('Participant is not visible in the destination.');
    error.statusCode = 409;
    throw error;
  }
  if (!snapshot.administrator) {
    await updateCampaignParticipantByAdministrator(session, target, snapshot.participantJid, 'promote');
    await broadcastPause(700);
    snapshot = await campaignParticipantSnapshot(session, target, participantIdentityJids);
  }
  if (!snapshot.administrator) {
    const error = new Error('WhatsApp did not confirm participant promotion.');
    error.statusCode = 502;
    throw error;
  }

  if (target.type === 'community') {
    const announcement = await resolveCommunityAnnouncementDestination(session, target.id);
    await provisionCampaignAnnouncementByAdministrator(
      session,
      announcement.groupId,
      participantPhoneJid,
      participantIdentityJids,
      allowAdd,
    );
  }
};
const joinCampaignTargetByInvite = async (participantSession, target, inviteCode) => {
  try {
    if (target.type === 'community') {
      if (typeof participantSession.socket.communityAcceptInvite !== 'function') {
        const error = new Error('Community invite acceptance is unavailable.');
        error.statusCode = 501;
        throw error;
      }
      await participantSession.socket.communityAcceptInvite(inviteCode);
    } else {
      if (typeof participantSession.socket.groupAcceptInvite !== 'function') {
        const error = new Error('Group invite acceptance is unavailable.');
        error.statusCode = 501;
        throw error;
      }
      await participantSession.socket.groupAcceptInvite(inviteCode);
    }
  } catch (error) {
    // Accepting an invite for a destination that is already joined may return
    // a provider error. Metadata access from the participant session is the
    // authoritative, read-only confirmation in that case.
    try {
      await participantSession.socket.groupMetadata(target.id);
      return;
    } catch {
      throw error;
    }
  }
  await broadcastPause(700);
  await participantSession.socket.groupMetadata(target.id);
};
export const provisionCampaignParticipant = async (connectionId, payload) => {
  const administratorSession = connectedSession(connectionId);
  const participantConnectionId = typeof payload?.participantConnectionId === 'string'
    ? payload.participantConnectionId
    : '';
  const participantPhone = typeof payload?.participantPhone === 'string'
    ? payload.participantPhone.replace(/\D+/gu, '')
    : '';
  const rawTargets = Array.isArray(payload?.targets) ? payload.targets : [];
  const targets = [...new Map(rawTargets.map((target) => {
    const type = target?.type === 'community' ? 'community' : target?.type === 'group' ? 'group' : '';
    const id = typeof target?.id === 'string' ? target.id : '';
    const inviteUrl = typeof target?.inviteUrl === 'string' ? target.inviteUrl.trim() : null;
    return [`${type}:${id}`, { type, id, inviteUrl }];
  })).values()];
  if (!isValidConnectionId(participantConnectionId) || participantConnectionId === connectionId
    || !/^[0-9]{8,20}$/u.test(participantPhone) || targets.length > 200
    || targets.some((target) => target.type === '' || !isValidGroupId(target.id))) {
    const error = new Error('Invalid campaign participant provisioning request.');
    error.statusCode = 422;
    throw error;
  }
  const participantSession = connectedSession(participantConnectionId);

  const resolvedParticipant = await resolveRegisteredWhatsAppPhone(administratorSession.socket, participantPhone);
  const participantOwnJids = ownSessionJids(participantSession);
  const participantPhoneJid = resolvedParticipant.jid
    ?? participantOwnJids.find((jid) => jid.endsWith('@s.whatsapp.net')
      && areEquivalentWhatsAppPhones(jid, participantPhone))
    ?? `${participantPhone}@s.whatsapp.net`;
  const orderedPhoneJids = equivalentBrazilianPhones(participantPhone)
    .map((phone) => `${phone}@s.whatsapp.net`);
  const participantIdentityJids = [...new Set([
    ...orderedPhoneJids,
    participantPhoneJid,
    ...participantOwnJids,
  ])];
  if (ownSessionJids(administratorSession).some((jid) => (
    participantIdentityJids.some((participantJid) => areJidsSameUser(jid, participantJid))
  ))) {
    const error = new Error('The administrator connection cannot provision itself.');
    error.statusCode = 422;
    throw error;
  }

  const provisioned = await provisionCampaignParticipantTargets({
    targets,
    provisionByAdministrator: (target) => provisionCampaignParticipantByAdministrator(
      administratorSession,
      target,
      participantPhoneJid,
      participantIdentityJids,
      true,
    ),
    joinByParticipant: (target, inviteCode) => joinCampaignTargetByInvite(participantSession, target, inviteCode),
    promoteByAdministrator: (target) => provisionCampaignParticipantByAdministrator(
      administratorSession,
      target,
      participantPhoneJid,
      participantIdentityJids,
      false,
    ),
    verifyParticipant: async (target) => {
      if (target.type === 'community') {
        await resolveCommunityAnnouncementDestination(participantSession, target.id);
        return;
      }
      await participantSession.socket.groupMetadata(target.id);
    },
  });
  for (const result of provisioned.results.filter((entry) => entry.status === 'failed')) {
    logger.warn({
      connectionId,
      participantConnectionId,
      targetType: result.type,
      targetId: result.id,
      errorCode: result.errorCode,
      administratorErrorCode: result.administratorErrorCode,
    }, 'Unable to provision campaign participant');
  }
  return {
    participantPhone,
    whatsappPhone: resolvedParticipant.whatsappPhone,
    usedBrazilianFallback: resolvedParticipant.usedFallback,
    ...provisioned,
  };
};
/** Fresh provider reads only; this endpoint must never add, join or promote a participant. */
export const campaignParticipantProvisioningStatus = async (connectionId, payload) => {
  const administratorSession = connectedSession(connectionId);
  const participantConnectionId = typeof payload?.participantConnectionId === 'string'
    ? payload.participantConnectionId : '';
  const participantPhone = typeof payload?.participantPhone === 'string'
    ? payload.participantPhone.replace(/\D+/gu, '') : '';
  const target = { type: payload?.targetType, id: payload?.targetId };
  if (!isValidConnectionId(participantConnectionId) || participantConnectionId === connectionId
    || !/^[0-9]{8,20}$/u.test(participantPhone)
    || !['community', 'group'].includes(target.type) || !isValidGroupId(target.id)) {
    const error = new Error('Invalid campaign participant status request.'); error.statusCode = 422; throw error;
  }
  const participantSession = connectedSession(participantConnectionId);
  const identityJids = [...new Set([
    ...equivalentBrazilianPhones(participantPhone).map((phone) => `${phone}@s.whatsapp.net`),
    ...ownSessionJids(participantSession),
  ])];
  if (ownSessionJids(administratorSession).some((jid) => identityJids.some((other) => areJidsSameUser(jid, other)))) {
    const error = new Error('The administrator connection cannot provision itself.'); error.statusCode = 422; throw error;
  }
  return readCampaignParticipantStatus({
    targetType: target.type, targetId: target.id, identityJids,
    readMainMetadata: (id, type) => readCampaignTargetMetadata(administratorSession.socket, id, type),
    readAnnouncementMetadata: async (id) => (await resolveCommunityAnnouncementDestination(administratorSession, id)).metadata,
    resolvePhoneJid: (participant) => resolveParticipantPhoneJid(administratorSession, participant),
    sameUser: areJidsSameUser,
  });
};
