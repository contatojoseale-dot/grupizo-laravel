// Community member reconciliation and welcome participant updates (moved verbatim from server.mjs).
import { WELCOME_MESSAGE_DELAY_MS, memberEventCallbackToken, memberEventCallbackUrl } from './config.mjs';
import { communityMemberReconciliations, logger, welcomeAutomations } from './state.mjs';
import { isValidCommunityId, isValidGroupId } from './util.mjs';
import { queueWhatsAppOperation } from './sessions.mjs';
import { broadcastPause } from './broadcast-validation.mjs';
import { isOwnWelcomeRecipient, participantDirectJid, persistWelcomeAutomations, postCommunityMemberCallback, resolveCommunityParticipantContext, sendWelcomeOnce, welcomeDeliveryKey } from './welcome.mjs';
import { assertAnnouncementAdministration, resolveCommunityAnnouncementDestination } from './broadcast-send.mjs';
import { getWhatsAppCommunityMetadata } from './communities.mjs';

export const reconcileCommunityMembersForSession = async (session) => {
  if (memberEventCallbackUrl === '' || memberEventCallbackToken === '' || session.status !== 'connected') return;
  if (communityMemberReconciliations.has(session.connectionId)) return;
  communityMemberReconciliations.add(session.connectionId);
  try {
    const response = await postCommunityMemberCallback(session.connectionId, { type: 'reconcile_request' });
    if (!response) return;
    const payload = await response.json();
    const communityIds = Array.isArray(payload?.communities)
      ? [...new Set(payload.communities.filter((communityId) => typeof communityId === 'string' && isValidCommunityId(communityId)))]
      : [];
    for (const communityId of communityIds) {
      try {
        const queued = await queueWhatsAppOperation(session.connectionId, {
          operation: 'reconcile_community_members',
          priority: 'low',
          idempotent: true,
          cacheKey: `community-metadata:${communityId}`,
          allowStale: false,
        }, () => getWhatsAppCommunityMetadata(session.connectionId, communityId));
        const metadata = queued.value;
        const memberCount = Number(metadata?.participants);
        if (!Number.isInteger(memberCount) || memberCount < 0) continue;
        await postCommunityMemberCallback(session.connectionId, {
          type: 'reconcile',
          communityId,
          groupId: communityId,
          memberCount,
          occurredAt: new Date().toISOString(),
        });
      } catch (error) {
        logger.debug({ err: error, connectionId: session.connectionId, communityId }, 'Unable to reconcile Community member count');
      }
    }
  } catch (error) {
    logger.warn({ err: error, connectionId: session.connectionId }, 'Unable to request Community member reconciliation');
  } finally {
    communityMemberReconciliations.delete(session.connectionId);
  }
};
export const processWelcomeParticipantUpdate = async (session, update) => {
  if (update?.action !== 'add' || !isValidGroupId(update?.id)) return;
  const automations = welcomeAutomations.get(session.connectionId) ?? [];
  if (automations.length === 0 || !session.socket) return;

  const context = await resolveCommunityParticipantContext(session, update);
  if (!context) return;
  const { metadata, communityId } = context;

  const matchingAutomations = automations.filter((automation) => automation.communityIds.includes(communityId));
  if (matchingAutomations.length === 0) return;

  const participants = [...new Set((Array.isArray(update.participants) ? update.participants : [])
    .map(participantDirectJid)
    .filter((participant) => participant !== null))]
    .filter((participant) => !isOwnWelcomeRecipient(session, participant));
  let ledgerChanged = false;

  for (const automation of matchingAutomations) {
    if (automation.sendPrivate) {
      for (const participant of participants) {
        const key = welcomeDeliveryKey('private', session.connectionId, automation.campaignId, communityId, participant);
        const sent = await sendWelcomeOnce(session, key, participant, automation.privateMessage, automation.privateImagePath);
        ledgerChanged = ledgerChanged || sent;
        if (sent) await broadcastPause(WELCOME_MESSAGE_DELAY_MS);
      }
    }

    const memberCount = Array.isArray(metadata?.participants) ? metadata.participants.length : 0;
    if (automation.sendOnFull && memberCount >= automation.capacity) {
      const destination = metadata?.isCommunityAnnounce === true
        ? { groupId: update.id, metadata }
        : await resolveCommunityAnnouncementDestination(session, communityId);
      // The native announcement channel already accepts posts from admins only.
      // Trying groupSettingUpdate here is rejected by WhatsApp as bad-request.
      assertAnnouncementAdministration(session, destination.metadata);
      const key = welcomeDeliveryKey('full', session.connectionId, automation.campaignId, communityId);
      const sent = await sendWelcomeOnce(
        session,
        key,
        destination.groupId,
        automation.fullMessage,
        automation.fullImagePath,
        { communityAnnouncement: true, disableReplies: automation.disableFullReplies === true },
      );
      ledgerChanged = ledgerChanged || sent;
    }
  }

  if (ledgerChanged) await persistWelcomeAutomations();
};
