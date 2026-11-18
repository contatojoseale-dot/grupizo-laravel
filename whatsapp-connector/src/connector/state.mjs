// Shared runtime state: logger, Redis runtime, worker tunnels, operation queue, sessions and persistent ledgers (moved verbatim from server.mjs).
import { resolve } from 'node:path';
import { createWorkerTunnels } from '../infrastructure/worker-tunnel.mjs';
import { createWhatsAppRedisRuntime } from '../infrastructure/redis-runtime.mjs';
import { createSafeLogger } from '../infrastructure/safe-logger.mjs';
import { PersistentDirectSendLedger } from '../infrastructure/persistent-direct-send-ledger.mjs';
import { PersistentWelcomeDelivery } from '../infrastructure/persistent-welcome-delivery.mjs';
import { PersistentContactBroadcastLedger } from '../infrastructure/persistent-contact-broadcast-ledger.mjs';
import { PersistentCommunityCreationLedger } from '../infrastructure/persistent-community-creation-ledger.mjs';
import { PersistentCommunityImportLedger } from '../infrastructure/persistent-community-import-ledger.mjs';
import { PersistentPhotoLedger } from '../infrastructure/persistent-photo-ledger.mjs';
import { PersistentPermissionLedger } from '../infrastructure/persistent-permission-ledger.mjs';
import { PersistentBlacklistLedger } from '../infrastructure/persistent-blacklist-ledger.mjs';
import { PersistentGroupProvisionLedger } from '../infrastructure/persistent-group-provision-ledger.mjs';
import { WhatsAppOperationQueue } from '../infrastructure/whatsapp-operation-queue.mjs';
import { WELCOME_DELIVERY_RETENTION_MS, broadcastCallbackToken, broadcastCallbackUrl, broadcastStorageDirectory, communityCreationLedgerPath, communityImportLedgerPath, directSendLedgerPath } from './config.mjs';
import { clearScheduledReconnect } from './sessions.mjs';
import { scheduleConnectionRestart } from './connection.mjs';

export const logger = createSafeLogger({ level: process.env.WHATSAPP_CONNECTOR_LOG_LEVEL ?? 'warn' });
export const whatsappRuntime = createWhatsAppRedisRuntime({ logger });
// WhatsApp through external workers: the worker API lives next to the PHP callbacks.
const workerApiBaseUrl = process.env.WHATSAPP_CONNECTOR_WORKER_API_URL
  ?? (broadcastCallbackUrl !== '' ? `${new URL(broadcastCallbackUrl).origin}/api/worker` : '');
export const workerTunnels = createWorkerTunnels({
  logger,
  apiBaseUrl: workerApiBaseUrl,
  token: broadcastCallbackToken,
  assignmentsPath: resolve(broadcastStorageDirectory, 'worker-assignments.json'),
  // A worker came (back) online: numbers waiting for it reconnect now, and numbers that fell back to a direct
  // connection while it was away move back to it.
  onWorkerOnline: (workerId) => {
    for (const session of sessions.values()) {
      if (session.egress?.workerId !== workerId) continue;
      if (session.egress.mode === 'blocked') {
        clearScheduledReconnect(session.connectionId);
        scheduleConnectionRestart(session.connectionId, session, 200);
      } else if (session.egress.mode === 'direct' && session.status === 'connected') {
        try { session.socket?.end?.(new Error('Worker externo voltou; reconectando por ele.')); } catch {}
      }
    }
  },
});
// Conservative pacing: WhatsApp throttles bursts of Community IQs. Retries (2s, 4s, 8s) stay
// inside the panel's 60s connector timeout; the safety pause only opens after 5 straight limits.
export const whatsappOperationQueue = new WhatsAppOperationQueue({
  logger,
  maxAttempts: 4,
  baseDelayMs: 2_000,
  maximumDelayMs: 10_000,
  circuitThreshold: 5,
  circuitCooldownMs: 60_000,
  minIntervalMs: 1_000,
});
export const sessions = new Map();
export const reconnectTimers = new Map();
export const groupProvisionLedger = new PersistentGroupProvisionLedger(resolve(broadcastStorageDirectory, 'group-provision-ledger.json'));
export const scheduledBroadcasts = new Map();
export const directSendLedger = new PersistentDirectSendLedger(directSendLedgerPath);
export const contactBroadcastLedger = new PersistentContactBroadcastLedger(resolve(broadcastStorageDirectory,'contact-broadcast-ledger.json'), directSendLedger);
export const communityCreationLedger = new PersistentCommunityCreationLedger(communityCreationLedgerPath);
export const communityImportLedger = new PersistentCommunityImportLedger(communityImportLedgerPath);
export const photoLedger = new PersistentPhotoLedger(resolve(broadcastStorageDirectory, 'photo-ledger.json'));
export const permissionLedger = new PersistentPermissionLedger(resolve(broadcastStorageDirectory, 'permission-ledger.json'));
export const scheduledBroadcastTimers = new Map();
export const scheduledBroadcastMutations = new Set();
export const scheduledModelUpdates = new Map();
export const scheduledModelUpdateTimers = new Map();
export const scheduledModelUpdateMutations = new Set();
export const blacklistLedger = new PersistentBlacklistLedger(resolve(broadcastStorageDirectory, 'blacklist-ledger.json'));
export const blacklistEnforcementDeduplication = new Map();
export const welcomeAutomations = new Map();
export const welcomeDeliveryLedger = new Map();
export const sentPollMessages = new Map();
export const communityMemberReconciliations = new Set();
export const persistentWelcomeDelivery = new PersistentWelcomeDelivery(directSendLedger, WELCOME_DELIVERY_RETENTION_MS);
