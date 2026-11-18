// Entry point of the WhatsApp connector: wires the HTTP API (http/request-handler.mjs) to the feature modules in
// connector/ and starts the timers and restores state on boot. Settings live in connector/config.mjs and the shared
// runtime state (sessions, ledgers, queues) in connector/state.mjs; each feature module owns its own files.
import { createServer } from 'node:http';
import { createHash } from 'node:crypto';
import { mkdir } from 'node:fs/promises';
import { areJidsSameUser } from '@whiskeysockets/baileys';
import { sendCommunityAnnouncement } from './services/whatsapp/community/send-community-announcement.mjs';
import { broadcastRequestPayload } from './services/whatsapp/broadcast-routing.mjs';
import { readCommunityPermissionState } from './services/whatsapp/community/community-group-permissions.mjs';
import { normalizeCommunityPermissionState, sameCommunityPermissions } from './services/whatsapp/community/permission-state.mjs';
import { findCampaignParticipantSnapshot } from './services/whatsapp/campaign-participant-identity.mjs';
import { scheduledDispatchAllowed } from './infrastructure/scheduled-dispatch-guard.mjs';
import { whatsappOperationErrorResponse } from './infrastructure/whatsapp-operation-queue.mjs';
import { createRequestHandler } from './http/request-handler.mjs';
import { CONNECTOR_VERSION, MEMBER_RECONCILIATION_INTERVAL_MS, PROFILE_PICTURE_REFRESH_INTERVAL_MS, authDirectory, broadcastCallbackToken, campaignCommunityUploadDirectory, campaignGroupUploadDirectory, dispatchGuardUrl, host, port, profilePictureCacheDirectory } from './connector/config.mjs';
import { blacklistLedger, communityCreationLedger, communityImportLedger, contactBroadcastLedger, directSendLedger, groupProvisionLedger, logger, permissionLedger, photoLedger, scheduledBroadcasts, scheduledModelUpdates, sessions, welcomeAutomations, whatsappOperationQueue, whatsappRuntime, workerTunnels } from './connector/state.mjs';
import { isAuthorized, isValidCommunityId, isValidConnectionId, isValidGroupId, sendJson } from './connector/util.mjs';
import { automationMessageContent, managedUploadPath, normalizeCampaignMessageImagePath } from './connector/media.mjs';
import { clearScheduledReconnect, connectedSession, currentProfileName, hasAuthenticatedSession, hydrateProfilePicture, operationResponse, queueWhatsAppOperation, sessionStatus, updateWhatsAppProfile } from './connector/sessions.mjs';
import { configureWelcomeAutomations, restoreWelcomeAutomations, welcomeAutomationState } from './connector/welcome.mjs';
import { resolveParticipantPhoneJid } from './connector/incoming.mjs';
import { restoreSentPollMessages, sentPollMessagesPersistPromise } from './connector/polls.mjs';
import { campaignParticipantProvisioningStatus, matchedParticipantJid, ownSessionJids, provisionCampaignParticipant } from './connector/participants.mjs';
import { queueBlacklistEnforcement, runBlacklistEnforcement } from './connector/blacklist.mjs';
import { reconcileCommunityMembersForSession } from './connector/members.mjs';
import { broadcastErrorMessage, queueDirectContactBroadcast, resolveCommunityAnnouncementDestination } from './connector/broadcast-send.mjs';
import { broadcastCallbackPayload, cancelCommunityBroadcast, editScheduledBroadcast, queueCommunityBroadcast, rescheduleCommunityBroadcast, restoreScheduledBroadcasts, scheduleCommunityBroadcast } from './connector/broadcast-schedule.mjs';
import { cancelCommunityModelUpdate, modelUpdateCallbackPayload, reconcileScheduledModelUpdate, rescheduleCommunityModelUpdate, restoreScheduledModelUpdates, scheduleCommunityModelUpdate } from './connector/model-updates.mjs';
import { createWhatsAppGroup, executeGroupProvision, getWhatsAppGroupInvite, inspectGroupProvision, leaveWhatsAppGroup, listWhatsAppCommunities, listWhatsAppEntities, listWhatsAppGroups, sendWhatsAppDirectMessage, sendWhatsAppGroupMessage, updateExistingWhatsAppGroup } from './connector/groups.mjs';
import { applyManagedPhoto, createWhatsAppCommunity, createWhatsAppCommunityGroup, getWhatsAppCommunityInvite, getWhatsAppCommunityMembers, getWhatsAppCommunityMetadata, getWhatsAppGroupMetadata, updateWhatsAppCommunity, updateWhatsAppCommunitySettings, validateCommunityConfiguration } from './connector/communities.mjs';
import { readJson, refreshConnectionQr, removeConnection, restoreSavedConnections, scheduleConnectionRestart, startConnection } from './connector/connection.mjs';

const server = createServer(createRequestHandler({
  CONNECTOR_VERSION,
  applyManagedPhoto,
  areJidsSameUser,
  automationMessageContent,
  blacklistLedger,
  broadcastCallbackPayload,
  broadcastCallbackToken,
  broadcastErrorMessage,
  broadcastRequestPayload,
  campaignCommunityUploadDirectory,
  campaignGroupUploadDirectory,
  campaignParticipantProvisioningStatus,
  cancelCommunityBroadcast,
  cancelCommunityModelUpdate,
  clearScheduledReconnect,
  communityCreationLedger,
  communityImportLedger,
  configureWelcomeAutomations,
  connectedSession,
  contactBroadcastLedger,
  createHash,
  createWhatsAppCommunity,
  createWhatsAppCommunityGroup,
  createWhatsAppGroup,
  currentProfileName,
  directSendLedger,
  dispatchGuardUrl,
  editScheduledBroadcast,
  executeGroupProvision,
  findCampaignParticipantSnapshot,
  getWhatsAppCommunityInvite,
  getWhatsAppCommunityMembers,
  getWhatsAppCommunityMetadata,
  getWhatsAppGroupInvite,
  getWhatsAppGroupMetadata,
  hasAuthenticatedSession,
  hydrateProfilePicture,
  inspectGroupProvision,
  isAuthorized,
  isValidCommunityId,
  isValidConnectionId,
  isValidGroupId,
  leaveWhatsAppGroup,
  listWhatsAppCommunities,
  listWhatsAppEntities,
  listWhatsAppGroups,
  logger,
  managedUploadPath,
  matchedParticipantJid,
  modelUpdateCallbackPayload,
  normalizeCampaignMessageImagePath,
  normalizeCommunityPermissionState,
  operationResponse,
  ownSessionJids,
  permissionLedger,
  photoLedger,
  provisionCampaignParticipant,
  queueBlacklistEnforcement,
  queueCommunityBroadcast,
  queueDirectContactBroadcast,
  queueWhatsAppOperation,
  readCommunityPermissionState,
  readJson,
  reconcileScheduledModelUpdate,
  refreshConnectionQr,
  removeConnection,
  rescheduleCommunityBroadcast,
  rescheduleCommunityModelUpdate,
  resolveCommunityAnnouncementDestination,
  resolveParticipantPhoneJid,
  sameCommunityPermissions,
  scheduleCommunityBroadcast,
  scheduleCommunityModelUpdate,
  scheduleConnectionRestart,
  scheduledBroadcasts,
  scheduledDispatchAllowed,
  scheduledModelUpdates,
  sendCommunityAnnouncement,
  sendJson,
  sendWhatsAppDirectMessage,
  sendWhatsAppGroupMessage,
  sessionStatus,
  sessions,
  startConnection,
  updateExistingWhatsAppGroup,
  updateWhatsAppCommunity,
  updateWhatsAppCommunitySettings,
  updateWhatsAppProfile,
  validateCommunityConfiguration,
  welcomeAutomationState,
  welcomeAutomations,
  whatsappOperationErrorResponse,
  whatsappOperationQueue,
  whatsappRuntime,
  workerTunnels,
}));
await mkdir(authDirectory, { recursive: true });
await mkdir(profilePictureCacheDirectory, { recursive: true });
await restoreSentPollMessages();
await directSendLedger.restore();
await contactBroadcastLedger.restore();
await communityCreationLedger.restore();
await communityImportLedger.restore();
await photoLedger.restore();
await permissionLedger.restore();
await blacklistLedger.restore();
await groupProvisionLedger.restore();
whatsappRuntime.start(
  () => sessions.size,
  (connectionId) => {
    const session = sessions.get(connectionId);
    if (!session) return;
    session.leaseLost = true;
    clearScheduledReconnect(connectionId);
    sessions.delete(connectionId);
    try { session.socket?.end?.(new Error('Redis session lease lost.')); } catch {}
    logger.error({ connectionId, workerId: whatsappRuntime.workerId }, 'WhatsApp session lease lost');
  },
);
await workerTunnels.load();
workerTunnels.attach(server);
await restoreSavedConnections();
await restoreScheduledBroadcasts();
await restoreScheduledModelUpdates();
await restoreWelcomeAutomations();
// Resume only unattempted targets, with fresh rule/OAuth/flag checks. Uncertain
// targets are never retried. Status requests do not call this worker.
const blacklistRecoveryTimer = setInterval(() => {
  for (const row of blacklistLedger.entries.values()) {
    if (row.status !== 'completed' && (!row.planned || row.targets.some(t => t.state === 'pending'))) {
      void runBlacklistEnforcement(row.id);
    }
  }
}, 30_000);
blacklistRecoveryTimer.unref?.();
server.listen(port, host, () => {
  setInterval(() => {
    for (const session of sessions.values()) {
      void reconcileCommunityMembersForSession(session);
    }
  }, MEMBER_RECONCILIATION_INTERVAL_MS);
  logger.info({ host, port, workerId: whatsappRuntime.workerId, redis: whatsappRuntime.configured }, 'WhatsApp connector listening');
});
const profilePictureRefreshTimer = setInterval(() => {
  for (const session of sessions.values()) {
    if (session.status !== 'connected') continue;
    void hydrateProfilePicture(session, { force: true });
  }
}, PROFILE_PICTURE_REFRESH_INTERVAL_MS);
profilePictureRefreshTimer.unref();
const shutdown = async () => {
  clearInterval(profilePictureRefreshTimer);
  await sentPollMessagesPersistPromise.catch(() => undefined);
  await whatsappRuntime.stop();
  server.close(() => process.exit(0));
};
process.once('SIGTERM', () => { void shutdown(); });
process.once('SIGINT', () => { void shutdown(); });
