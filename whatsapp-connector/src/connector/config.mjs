// Connector settings: storage paths, environment configuration, limits and timings (moved verbatim from server.mjs).
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { installSafeConsole } from '../infrastructure/safe-logger.mjs';

// Paths below are relative to src/ (this file lives one level deeper, in src/connector/).
const currentDirectory = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const connectorDirectory = resolve(currentDirectory, '..');
const projectDirectory = resolve(connectorDirectory, '..');
export const authDirectory = resolve(connectorDirectory, process.env.WHATSAPP_AUTH_DIR ?? '../storage/whatsapp-auth');
export const connectorStorageDirectory = resolve(projectDirectory, 'storage');
export const applicationStorageDirectory = resolve(process.env.WHATSAPP_APP_STORAGE_ROOT ?? connectorStorageDirectory);
export const profileUploadDirectory = resolve(projectDirectory, 'storage', 'whatsapp-profile-uploads');
export const profilePictureCacheDirectory = resolve(projectDirectory, 'storage', 'whatsapp-profile-cache');
export const campaignGroupUploadDirectory = resolve(projectDirectory, 'storage', 'campaign-group-uploads');
export const campaignCommunityUploadDirectory = resolve(projectDirectory, 'storage', 'campaign-community-uploads');
export const campaignMessageUploadDirectory = resolve(projectDirectory, 'storage', 'campaign-message-uploads');
export const campaignVoiceNoteUploadDirectory = resolve(projectDirectory, 'storage', 'campaign-voice-note-uploads');
export const broadcastStorageDirectory = resolve(projectDirectory, 'storage', 'whatsapp-broadcasts');
export const scheduledBroadcastsPath = resolve(broadcastStorageDirectory, 'scheduled.json');
export const directSendLedgerPath = resolve(broadcastStorageDirectory, 'direct-send-ledger.json');
export const communityCreationLedgerPath = resolve(broadcastStorageDirectory, 'community-creation-ledger.json');
export const communityImportLedgerPath = resolve(broadcastStorageDirectory, 'community-import-ledger.json');
export const scheduledModelUpdatesPath = resolve(broadcastStorageDirectory, 'community-model-updates.json');
export const welcomeAutomationsPath = resolve(broadcastStorageDirectory, 'welcome-automations.json');
export const sentPollMessagesPath = resolve(broadcastStorageDirectory, 'poll-messages.json');
export const port = Number.parseInt(process.env.WHATSAPP_CONNECTOR_PORT ?? '3333', 10);
export const host = process.env.WHATSAPP_CONNECTOR_HOST ?? '127.0.0.1';
export const CONNECTOR_VERSION = '0.1.0';
const nonEmptyEnv = (value) => (typeof value === 'string' && value.trim() !== '' ? value.trim() : null);
export const apiToken = (process.env.WHATSAPP_CONNECTOR_API_TOKEN ?? '').trim();
export const broadcastCallbackUrl = (process.env.WHATSAPP_CONNECTOR_CALLBACK_URL ?? '').trim();
export const broadcastCallbackToken = nonEmptyEnv(process.env.WHATSAPP_CONNECTOR_CALLBACK_TOKEN) ?? apiToken;
export const dispatchGuardUrl = (process.env.WHATSAPP_CONNECTOR_DISPATCH_GUARD_URL ?? '').trim();
export const memberEventCallbackUrl = (process.env.WHATSAPP_CONNECTOR_MEMBER_EVENT_CALLBACK_URL ?? '').trim();
export const memberEventCallbackToken = nonEmptyEnv(process.env.WHATSAPP_CONNECTOR_CALLBACK_TOKEN) ?? apiToken;
export const pollResponseCallbackUrl = (process.env.WHATSAPP_CONNECTOR_POLL_RESPONSE_CALLBACK_URL ?? '').trim();
export const pollResponseCallbackToken = nonEmptyEnv(process.env.WHATSAPP_CONNECTOR_CALLBACK_TOKEN) ?? apiToken;
export const engagementEventCallbackUrl = (process.env.WHATSAPP_CONNECTOR_ENGAGEMENT_EVENT_CALLBACK_URL ?? '').trim();
export const engagementEventCallbackToken = nonEmptyEnv(process.env.WHATSAPP_CONNECTOR_CALLBACK_TOKEN) ?? apiToken;
const configuredMemberReconciliationInterval = Number.parseInt(process.env.WHATSAPP_MEMBER_RECONCILIATION_INTERVAL_MS ?? '900000', 10);
export const MEMBER_RECONCILIATION_INTERVAL_MS = Number.isInteger(configuredMemberReconciliationInterval) && configuredMemberReconciliationInterval >= 60_000
  ? configuredMemberReconciliationInterval
  : 900_000;
const configuredProfilePictureRefreshInterval = Number.parseInt(process.env.WHATSAPP_PROFILE_PICTURE_REFRESH_INTERVAL_MS ?? '300000', 10);
export const PROFILE_PICTURE_REFRESH_INTERVAL_MS = Number.isInteger(configuredProfilePictureRefreshInterval) && configuredProfilePictureRefreshInterval >= 60_000
  ? configuredProfilePictureRefreshInterval
  : 300_000;
if (!Number.isInteger(port) || port < 1024 || port > 65535) {
  throw new Error('WHATSAPP_CONNECTOR_PORT must be a valid non-privileged port.');
}
if (!['127.0.0.1', '0.0.0.0', '::1', '::'].includes(host)) {
  throw new Error('WHATSAPP_CONNECTOR_HOST must be a valid local bind address.');
}
if (apiToken.length < 32) {
  throw new Error('WHATSAPP_CONNECTOR_API_TOKEN must contain at least 32 characters.');
}
if (broadcastCallbackToken.length < 32) {
  throw new Error('WHATSAPP_CONNECTOR_CALLBACK_TOKEN must contain at least 32 characters when set.');
}
installSafeConsole();
export const FIRST_QR_LIFETIME_MS = 60_000;
export const NEXT_QR_LIFETIME_MS = 20_000;
export const MAX_PROFILE_PICTURE_BYTES = 5 * 1024 * 1024;
export const MAX_GROUP_PICTURE_BYTES = 5 * 1024 * 1024;
const MAX_COMMUNITY_PICTURE_BYTES = 5 * 1024 * 1024;
export const MAX_MESSAGE_IMAGE_BYTES = 5 * 1024 * 1024;
export const MAX_VOICE_NOTE_BYTES = 20 * 1024 * 1024;
export const MAX_AUTOMATION_MEDIA_BYTES = 16 * 1024 * 1024;
export const MAX_BROADCAST_RECIPIENTS = 100;
export const MAX_BLACKLIST_CONNECTIONS = 100;
export const BLACKLIST_ACTION_DELAY_MS = 350;
export const BLACKLIST_DEDUPLICATION_MS = 15_000;
export const MAX_BROADCAST_MESSAGE_LENGTH = 4_000;
export const BROADCAST_SEND_DELAY_MS = 5_000;
export const BROADCAST_SERVER_ACK_TIMEOUT_MS = 20_000;
export const BROADCAST_MAX_ATTEMPTS = 3;
export const BROADCAST_RETRY_DELAYS_MS = [30_000, 120_000, 300_000];
export const MAX_TIMER_DELAY_MS = 2_147_000_000;
export const MAX_WELCOME_AUTOMATIONS_PER_CONNECTION = 100;
export const WELCOME_MESSAGE_DELAY_MS = 350;
export const WELCOME_DELIVERY_RETENTION_MS = 90 * 24 * 60 * 60 * 1_000;
