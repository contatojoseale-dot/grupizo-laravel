// Engagement events: receipts, reactions and audience snapshots (moved verbatim from server.mjs).
import { createHmac } from 'node:crypto';
import { engagementEventCallbackToken, engagementEventCallbackUrl } from './config.mjs';
import { logger } from './state.mjs';
import { isValidGroupId } from './util.mjs';
import { broadcastPause } from './broadcast-validation.mjs';
import { isOwnWelcomeRecipient, participantDirectJid, resolvedParticipantName, usableContactName } from './welcome.mjs';
import { normalizedJidPhone, resolveParticipantPhoneJid } from './incoming.mjs';
import { pollVoteTimestamp } from './polls.mjs';

const postEngagementEvent = async (connectionId, event, { retryNotFound = false } = {}) => {
  if (engagementEventCallbackUrl === '' || engagementEventCallbackToken === '') return false;
  const body = JSON.stringify({ connectionId, event });
  const signature = createHmac('sha256', engagementEventCallbackToken).update(body).digest('hex');
  for (const delayMs of [0, 1_500, 4_000, 8_000]) {
    if (delayMs > 0) await broadcastPause(delayMs);
    try {
      const response = await fetch(engagementEventCallbackUrl, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-Grupizo-Signature': signature },
        body,
        signal: AbortSignal.timeout(10_000),
      });
      if (response.ok) return true;
      if (response.status === 404 && !retryNotFound) return false;
      if (response.status !== 404 && response.status < 500) return false;
    } catch (error) {
      logger.debug({ err: error, connectionId, messageId: event.messageId }, 'Engagement callback unavailable');
    }
  }
  logger.warn({ connectionId, messageId: event.messageId, type: event.type }, 'Unable to synchronize campaign engagement');
  return false;
};
const engagementParticipant = async (session, participant, fallbackName = null) => {
  const directJid = participantDirectJid(participant);
  if (!directJid || isOwnWelcomeRecipient(session, directJid)) return null;
  const phoneJid = await resolveParticipantPhoneJid(session, participant);
  return {
    jid: (phoneJid ?? directJid).replace(/:\d+(?=@s\.whatsapp\.net$)/u, ''),
    phone: phoneJid ? normalizedJidPhone(phoneJid) : null,
    name: resolvedParticipantName(session, participant) ?? usableContactName(fallbackName),
  };
};
const engagementSnapshotParticipants = async (session, metadata) => {
  const participants = Array.isArray(metadata?.participants) ? metadata.participants : [];
  const resolved = await Promise.all(participants.map((participant) => engagementParticipant(session, participant)));
  return [...new Map(resolved.filter(Boolean).map((participant) => [participant.phone ?? participant.jid, participant])).values()];
};
export const queueEngagementSnapshot = (session, result, metadata) => {
  const messageId = typeof result?.messageId === 'string' ? result.messageId : '';
  const destinationJid = typeof result?.destinationId === 'string' ? result.destinationId : '';
  if (messageId === '' || !isValidGroupId(destinationJid)) return;
  const timer = setTimeout(async () => {
    try {
      const participants = await engagementSnapshotParticipants(session, metadata);
      for (let index = 0; index < participants.length; index += 400) {
        await postEngagementEvent(session.connectionId, {
          type: 'snapshot', messageId, destinationJid,
          participants: participants.slice(index, index + 400),
          occurredAt: new Date().toISOString(),
        }, { retryNotFound: true });
      }
    } catch (error) {
      logger.warn({ err: error, connectionId: session.connectionId, messageId }, 'Unable to snapshot campaign audience');
    }
  }, 1_500);
  timer.unref?.();
};
export const processEngagementReceipt = async (session, update) => {
  const key = update?.key;
  const receipt = update?.receipt;
  const destinationJid = typeof key?.remoteJid === 'string' ? key.remoteJid : '';
  const messageId = typeof key?.id === 'string' ? key.id : '';
  const readTimestamp = Number(receipt?.readTimestamp ?? receipt?.playedTimestamp ?? 0);
  if (!isValidGroupId(destinationJid) || messageId === '' || !Number.isFinite(readTimestamp) || readTimestamp <= 0) return;
  const participant = await engagementParticipant(session, {
    id: receipt?.userJid ?? receipt?.participant,
    lid: receipt?.userJidAlt,
    phoneNumber: receipt?.userJid?.endsWith?.('@s.whatsapp.net') ? receipt.userJid : receipt?.userJidAlt,
  });
  if (!participant) return;
  await postEngagementEvent(session.connectionId, {
    type: 'read', messageId, destinationJid, participants: [participant],
    occurredAt: new Date(readTimestamp < 10_000_000_000 ? readTimestamp * 1_000 : readTimestamp).toISOString(),
  }, { retryNotFound: true });
};
export const processEngagementReactionUpdate = async (session, update) => {
  const originalKey = update?.key;
  const reaction = update?.reaction;
  const actorKey = reaction?.key;
  const destinationJid = typeof originalKey?.remoteJid === 'string' ? originalKey.remoteJid : '';
  const messageId = typeof originalKey?.id === 'string' ? originalKey.id : '';
  if (!isValidGroupId(destinationJid) || messageId === '' || actorKey?.fromMe === true) return;
  const participant = await engagementParticipant(session, {
    id: actorKey?.participant ?? actorKey?.remoteJid,
    lid: actorKey?.participant?.endsWith?.('@lid') ? actorKey.participant : actorKey?.participantAlt,
    phoneNumber: actorKey?.participantAlt?.endsWith?.('@s.whatsapp.net') ? actorKey.participantAlt : actorKey?.participant,
  });
  if (!participant) return;
  await postEngagementEvent(session.connectionId, {
    type: 'reaction', messageId, destinationJid, participants: [participant],
    active: typeof reaction?.text === 'string' && reaction.text !== '',
    occurredAt: pollVoteTimestamp(reaction?.senderTimestampMs),
  }, { retryNotFound: true });
};
