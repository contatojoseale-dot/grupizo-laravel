// Blacklist enforcement on connected sessions (moved verbatim from server.mjs).
import { createHash, randomUUID } from 'node:crypto';
import { areJidsSameUser } from '@whiskeysockets/baileys';
import { scheduledDispatchAllowed } from '../infrastructure/scheduled-dispatch-guard.mjs';
import { BLACKLIST_ACTION_DELAY_MS, BLACKLIST_DEDUPLICATION_MS, MAX_BLACKLIST_CONNECTIONS, broadcastCallbackToken, dispatchGuardUrl } from './config.mjs';
import { blacklistEnforcementDeduplication, blacklistLedger, logger, sessions } from './state.mjs';
import { isValidCommunityId, isValidConnectionId, isValidGroupId } from './util.mjs';
import { connectedSession } from './sessions.mjs';
import { broadcastPause } from './broadcast-validation.mjs';
import { isOwnWelcomeRecipient, postCommunityMemberCallback } from './welcome.mjs';
import { resolveParticipantPhoneJid } from './incoming.mjs';
import { assertParticipantRemoval, matchedParticipantJid, ownSessionJids } from './participants.mjs';

const blacklistTargetsForConnection = async (connectionId, targetPhoneJid) => {
  const session = sessions.get(connectionId);
  if (!session || session.status !== 'connected' || !session.socket
    || typeof session.socket.groupFetchAllParticipating !== 'function') {
    throw new Error('Blacklist connection unavailable; discovery remains pending.');
  }
  if (ownSessionJids(session).some((jid) => areJidsSameUser(jid, targetPhoneJid))) {
    return [];
  }

  const participating = await session.socket.groupFetchAllParticipating();
  const entries = participating && typeof participating === 'object' ? Object.entries(participating) : [];
  const targets = [];
  const memberships = [];
  for (const [fallbackId, metadata] of entries) {
    const groupId = typeof metadata?.id === 'string' ? metadata.id : fallbackId;
    if (!isValidGroupId(groupId)) continue;
    const participantJid = await matchedParticipantJid(session, metadata?.participants, targetPhoneJid);
    if (participantJid) memberships.push({ groupId, metadata, participantJid });
  }

  // Removing from a Community with linked_groups=true is the preferred path:
  // WhatsApp propagates the removal to every linked group in one operation.
  for (const [fallbackId, metadata] of entries) {
    const groupId = typeof metadata?.id === 'string' ? metadata.id : fallbackId;
    if (!isValidCommunityId(groupId) || metadata?.isCommunity !== true) continue;
    const participantJid = memberships.find((membership) => membership.groupId === groupId)?.participantJid
      ?? memberships.find((membership) => membership.metadata?.linkedParent === groupId)?.participantJid
      ?? null;
    if (!participantJid) continue;
    targets.push({ connectionId, groupId, participantJid, type: 'community' });
  }

  // Normal groups are protected too. Linked groups are skipped only when the
  // parent Community already confirmed the propagated removal.
  for (const { groupId, metadata, participantJid } of memberships) {
    if (metadata?.isCommunity === true) continue;
    targets.push({ connectionId, groupId, participantJid, type: 'group', parentId: metadata?.linkedParent ?? null });
  }
  return targets;
};
const validateBlacklistEnforcement = ({ connectionIds, participantJid }) => {
  const uniqueConnectionIds = Array.isArray(connectionIds)
    ? [...new Set(connectionIds.filter((id) => typeof id === 'string' && isValidConnectionId(id)))]
    : [];
  if (uniqueConnectionIds.length === 0 || uniqueConnectionIds.length > MAX_BLACKLIST_CONNECTIONS
    || uniqueConnectionIds.length !== connectionIds?.length
    || typeof participantJid !== 'string' || !/^[0-9]{10,15}@s\.whatsapp\.net$/.test(participantJid)) {
    const error = new Error('Invalid blacklist enforcement.');
    error.statusCode = 422;
    throw error;
  }
  return { connectionIds: uniqueConnectionIds, participantJid };
};
export const runBlacklistEnforcement = async (id) => {
    try {
      await blacklistLedger.execute(id, async (connections, participant) => {
        const targets = [];
        for (const connection of connections) targets.push(...await blacklistTargetsForConnection(connection, participant));
        return targets;
      }, async (target) => {
        const session = connectedSession(target.connectionId);
        const method = target.type === 'community' ? 'communityParticipantsUpdate' : 'groupParticipantsUpdate';
        if (typeof session.socket[method] !== 'function') throw new Error('Participant removal unavailable');
        assertParticipantRemoval(await session.socket[method](target.groupId, [target.participantJid], 'remove'));
        await broadcastPause(BLACKLIST_ACTION_DELAY_MS);
      }, async (operation) => {
        if (!operation.id.startsWith('mcp-blocklist-')) {
          for (const connectionId of operation.connectionIds) {
            const response = await postCommunityMemberCallback(connectionId, { type: 'blacklist_enforcement_check',
              participantJid: operation.participantJid, occurredAt: new Date().toISOString() });
            if (response?.status !== 200) return false;
            const decision = await response.json();
            if (decision?.blocked !== true || !Array.isArray(decision.connectionIds) || !decision.connectionIds.includes(connectionId)) return false;
          }
          return true;
        }
        if (!dispatchGuardUrl || !broadcastCallbackToken) return false;
        for (const connectionId of operation.connectionIds) {
          if (!await scheduledDispatchAllowed({ url: dispatchGuardUrl, token: broadcastCallbackToken,
            kind: 'mcp_blocklist', connectionId, jobId: operation.id.slice('mcp-blocklist-'.length) })) return false;
        }
        return true;
      });
    } catch (error) {
      logger.warn({ err: error, jobId: id }, 'Unable to enforce global blacklist');
    }
};
export const queueBlacklistEnforcement = async (payload) => {
  const validated = validateBlacklistEnforcement(payload);
  const fingerprint = createHash('sha256').update(`${validated.participantJid}|${[...validated.connectionIds].sort().join(',')}`).digest('hex');
  const duplicate = blacklistEnforcementDeduplication.get(fingerprint);
  if (!payload.operationId && duplicate && duplicate.expiresAt > Date.now()) return blacklistLedger.get(duplicate.jobId);
  const id = payload.operationId ?? randomUUID();
  const job = await blacklistLedger.reserve(id, validated.connectionIds, validated.participantJid);
  blacklistEnforcementDeduplication.set(fingerprint, { jobId: job.id, expiresAt: Date.now() + BLACKLIST_DEDUPLICATION_MS });
  setImmediate(() => { void runBlacklistEnforcement(id); });
  return job;
};
export const processBlacklistParticipantEvent = async (session, update) => {
  if (update?.action !== 'add' || !isValidGroupId(update?.id)) return false;
  const participants = Array.isArray(update.participants) ? update.participants : [];
  let blocked = false;
  for (const participant of participants) {
    const participantJid = await resolveParticipantPhoneJid(session, participant);
    if (!participantJid || isOwnWelcomeRecipient(session, participantJid)) continue;
    const response = await postCommunityMemberCallback(session.connectionId, {
      type: 'blacklist_check',
      groupId: update.id,
      participantJid,
      occurredAt: new Date().toISOString(),
    });
    if (!response || response.status !== 200) continue;
    try {
      const decision = await response.json();
      if (decision?.blocked === true && Array.isArray(decision.connectionIds)) {
        await queueBlacklistEnforcement({ connectionIds: decision.connectionIds, participantJid });
        blocked = true;
      }
    } catch (error) {
      logger.warn({ err: error, connectionId: session.connectionId, groupId: update.id }, 'Invalid blacklist decision response');
    }
  }
  return blocked;
};
