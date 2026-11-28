// WhatsApp connection lifecycle: start, restart, removal and QR refresh (moved verbatim from server.mjs).
import { mkdir, readdir, rm } from 'node:fs/promises';
import { resolve, sep } from 'node:path';
import makeWASocket, { fetchLatestBaileysVersion, makeCacheableSignalKeyStore, useMultiFileAuthState, DisconnectReason } from '@whiskeysockets/baileys';
import QRCode from 'qrcode';
import { shouldReconnectWhatsApp } from '../services/whatsapp/connection-lifecycle.mjs';
import { WorkerOfflineError, WorkerPolicyUnavailableError } from '../infrastructure/worker-tunnel.mjs';
import { FIRST_QR_LIFETIME_MS, NEXT_QR_LIFETIME_MS, authDirectory } from './config.mjs';
import { contactBroadcastLedger, logger, reconnectTimers, sessions, whatsappRuntime, workerTunnels } from './state.mjs';
import { isValidConnectionId } from './util.mjs';
import { clearScheduledReconnect, currentProfileName, hasAuthenticatedSession, hydrateProfilePicture, normalizedProfileName, resolveProfilePictureUrl } from './sessions.mjs';
import { postCommunityMemberCallback, rememberContactName, rememberMessageContactName } from './welcome.mjs';
import { processAutomationIncomingMessage, processCommunityParticipantEvent } from './incoming.mjs';
import { processDecryptedPollUpdates, processIncomingPollVote, storedPollMessage } from './polls.mjs';
import { processEngagementReactionUpdate, processEngagementReceipt } from './engagement.mjs';
import { processBlacklistParticipantEvent } from './blacklist.mjs';
import { processWelcomeParticipantUpdate, reconcileCommunityMembersForSession } from './members.mjs';
import { recordBroadcastMessageUpdate, recordBroadcastMessageUpsert, recordBroadcastServerAck, runDirectContactBroadcast } from './broadcast-send.mjs';

export const readJson = async (request) => {
  let body = '';
  for await (const chunk of request) {
    body += chunk;
    // Direct contact broadcasts can contain up to 1,000 normalized phone numbers.
    // The limit remains bounded to protect the local connector from oversized input.
    if (body.length > 262_144) throw new Error('Request body is too large.');
  }
  return body === '' ? {} : JSON.parse(body);
};
// Every (re)connection needs the WhatsApp Web version; ask for it at most once an hour.
let cachedBaileysVersion = null;
const latestBaileysVersion = async () => {
  if (cachedBaileysVersion && Date.now() - cachedBaileysVersion.at < 3_600_000) return cachedBaileysVersion.value;
  const value = await fetchLatestBaileysVersion();
  cachedBaileysVersion = { value, at: Date.now() };
  return value;
};
const startingConnections = new Map();
export const startConnection = (connectionId, options = {}) => {
  const pending = startingConnections.get(connectionId);
  if (pending) return pending;
  const start = openConnection(connectionId, options).finally(() => startingConnections.delete(connectionId));
  startingConnections.set(connectionId, start);
  return start;
};

const openConnection = async (connectionId, { retainedQrDataUrl = null, reassignWorker = false, requireLock = false } = {}) => {
  clearScheduledReconnect(connectionId);
  const existing = sessions.get(connectionId);
  if (existing && existing.status !== 'disconnected') return existing;
  if (existing) sessions.delete(connectionId);

  if (!(await whatsappRuntime.acquireSession(connectionId, { requireLock: requireLock || existing?.leaseLost === true }))) {
    const error = new Error('WhatsApp session is owned by another worker.');
    error.statusCode = 409;
    throw error;
  }

  const sessionDirectory = resolve(authDirectory, connectionId);
  if (!sessionDirectory.startsWith(`${authDirectory}${sep}`) && sessionDirectory !== authDirectory) {
    throw new Error('Invalid connection path.');
  }
  await mkdir(sessionDirectory, { recursive: true });

  const { state, saveCreds } = await useMultiFileAuthState(sessionDirectory);
  const { version } = await latestBaileysVersion();
  const session = {
    connectionId,
    status: 'connecting',
    qrDataUrl: retainedQrDataUrl,
    phoneNumber: null,
    profileName: normalizedProfileName(state.creds.me?.name),
    profilePictureUrl: null,
    profilePictureVersion: null,
    profilePictureRefreshedAt: 0,
    lastDisconnectCode: null,
    lastDisconnectMessage: null,
    lastConnectedAt: null,
    lastDisconnectedAt: null,
    qrExpiresAt: null,
    qrGeneration: 0,
    credentialsSave: Promise.resolve(),
    authState: state,
    updatedAt: new Date().toISOString(),
    socket: null,
    leaseLost: false,
    // Baileys emits names separately from group metadata. Keep the strongest
    // name known for every phone/LID alias so member synchronization can join
    // those two event streams without exposing this directory through the API.
    contactNames: new Map(),
    reportedContactNames: new Map(),
    broadcastAcknowledgements: new Map(),
    broadcastAckWaiters: new Map(),
    statusCallback: Promise.resolve(),
  };
  // Through the number's fixed worker, directly, or not at all while its worker is offline: the number then
  // shows as disconnected and retries; the user's explicit "connect" moves it to an online worker.
  let egress;
  try {
    egress = await workerTunnels.egressFor(connectionId, { reassign: reassignWorker });
  } catch (error) {
    if (!(error instanceof WorkerOfflineError) && !(error instanceof WorkerPolicyUnavailableError)) throw error;
    session.status = error instanceof WorkerOfflineError ? 'disconnected' : 'connecting';
    session.egress = { mode: 'blocked', workerId: error.workerId ?? null };
    session.lastDisconnectMessage = error.message;
    session.lastDisconnectedAt = new Date().toISOString();
    sessions.set(connectionId, session);
    scheduleConnectionRestart(connectionId, session, 15_000);
    return session;
  }
  session.egress = { mode: egress.mode, workerId: egress.workerId ?? null };
  const socket = makeWASocket({
    ...(egress.agent ? { agent: egress.agent, fetchAgent: egress.agent } : {}),
    version,
    logger,
    printQRInTerminal: false,
    markOnlineOnConnect: false,
    syncFullHistory: false,
    getMessage: async (key) => storedPollMessage(connectionId, key)?.message,
    auth: {
      creds: state.creds,
      keys: makeCacheableSignalKeyStore(state.keys, logger),
    },
  });

  session.socket = socket;
  session.fetchProfilePicture = () => resolveProfilePictureUrl(socket, state);
  sessions.set(connectionId, session);
  whatsappRuntime.registerSession(connectionId);
  socket.ws.on('CB:ack,class:message', (node) => recordBroadcastServerAck(session, node));
  socket.ev.on('creds.update', (update) => {
    if (typeof update?.me?.name === 'string') {
      session.profileName = normalizedProfileName(update.me.name);
    }
    session.credentialsSave = saveCreds().catch((error) => {
      logger.warn({ err: error }, 'Unable to save WhatsApp credentials');
    });
  });
  socket.ev.on('messages.update', (updates) => {
    for (const update of updates) {
      recordBroadcastMessageUpdate(session, update?.key, update?.update);
      if (Array.isArray(update?.update?.pollUpdates)) {
        processDecryptedPollUpdates(session, update.key, update.update.pollUpdates).catch((error) => {
          logger.warn({ err: error, connectionId }, 'Unable to synchronize decrypted poll response');
        });
      }
    }
  });
  socket.ev.on('messages.upsert', ({ messages }) => {
    for (const message of messages ?? []) {
      rememberMessageContactName(session, message);
      recordBroadcastMessageUpsert(session, message);
      processIncomingPollVote(session, message).catch((error) => {
        logger.warn({ err: error, connectionId }, 'Unable to process incoming poll response');
      });
      processAutomationIncomingMessage(session, message).catch((error) => {
        logger.warn({ err: error, connectionId }, 'Unable to publish incoming message automation event');
      });
    }
  });
  socket.ev.on('message-receipt.update', (updates) => {
    for (const update of updates ?? []) {
      processEngagementReceipt(session, update).catch((error) => {
        logger.warn({ err: error, connectionId }, 'Unable to process campaign read receipt');
      });
    }
  });
  socket.ev.on('messages.reaction', (updates) => {
    for (const update of updates ?? []) {
      processEngagementReactionUpdate(session, update).catch((error) => {
        logger.warn({ err: error, connectionId }, 'Unable to process campaign reaction');
      });
    }
  });
  socket.ev.on('contacts.upsert', (contacts) => {
    for (const contact of contacts ?? []) rememberContactName(session, contact);
  });
  socket.ev.on('contacts.update', (contacts) => {
    for (const contact of contacts ?? []) rememberContactName(session, contact);
  });
  socket.ev.on('group-participants.update', async (update) => {
    let blocked = false;
    try {
      blocked = await processBlacklistParticipantEvent(session, update);
    } catch (error) {
      logger.warn({ err: error, connectionId, groupId: update?.id }, 'Unable to process blacklist event');
    }
    if (!blocked) {
      processWelcomeParticipantUpdate(session, update).catch((error) => {
        logger.warn({ err: error, connectionId, groupId: update?.id }, 'Unable to process welcome automation event');
      });
      processCommunityParticipantEvent(session, update).catch((error) => {
        logger.warn({ err: error, connectionId, groupId: update?.id }, 'Unable to process Community member event');
      });
    }
  });
  socket.ev.on('connection.update', async (update) => {
    if (session.leaseLost) return;
    try {
      if (update.qr) {
        session.status = 'awaiting_qr';
        session.qrDataUrl = await QRCode.toDataURL(update.qr, { errorCorrectionLevel: 'M', margin: 1, width: 320 });
        const lifetime = session.qrGeneration === 0 ? FIRST_QR_LIFETIME_MS : NEXT_QR_LIFETIME_MS;
        session.qrGeneration += 1;
        session.qrExpiresAt = new Date(Date.now() + lifetime).toISOString();
      }
      if (update.connection === 'open') {
        clearScheduledReconnect(connectionId);
        session.status = 'connected';
        for (const job of contactBroadcastLedger.entries.values()) {
          if (job.connectionId===connectionId && job.status==='queued')
            setImmediate(() => runDirectContactBroadcast(connectionId,job.id)
              .catch(error=>logger.warn({err:error,connectionId,jobId:job.id},'Contact batch recovery pending')));
        }
        session.lastDisconnectCode = null;
        session.lastDisconnectMessage = null;
        session.lastConnectedAt = new Date().toISOString();
        session.qrExpiresAt = null;
        session.phoneNumber = socket.user?.id?.split(':')[0] ?? null;
        session.profileName = currentProfileName(session);
        session.statusCallback = session.statusCallback.then(() => postCommunityMemberCallback(connectionId, {
          type: 'connection_connected',
          phoneNumber: session.phoneNumber,
          occurredAt: new Date().toISOString(),
        }));
        await hydrateProfilePicture(session, { force: true });
        void reconcileCommunityMembersForSession(session);
      }
      if (update.connection === 'close') {
        session.socketClosed = true;
        const disconnectError = update.lastDisconnect?.error;
        const disconnectCode = disconnectError?.output?.statusCode ?? disconnectError?.statusCode ?? null;
        const disconnectMessage = typeof disconnectError?.message === 'string'
          ? disconnectError.message.replace(/[\r\n]+/g, ' ').slice(0, 240)
          : null;
        const registered = hasAuthenticatedSession(session);
        const shouldReconnect = shouldReconnectWhatsApp({ disconnectCode, registered });
        session.status = shouldReconnect ? 'connecting' : 'disconnected';
        session.lastDisconnectCode = Number.isInteger(disconnectCode) ? disconnectCode : null;
        session.lastDisconnectMessage = disconnectMessage;
        session.lastDisconnectedAt = new Date().toISOString();
        logger.warn({ connectionId, disconnectCode, disconnectMessage, registered, shouldReconnect }, 'WhatsApp connection closed');
        if (disconnectCode !== DisconnectReason.restartRequired) {
          session.qrDataUrl = null;
        }
        session.qrExpiresAt = null;
        if (shouldReconnect) {
          scheduleConnectionRestart(connectionId, session);
        } else {
          // Publica a mudança no mesmo callback autenticado usado pelos
          // eventos de Comunidades. O PHP transforma isso em um evento
          // multi-tenant e idempotente para o motor de Automações.
          session.statusCallback = session.statusCallback.then(() => postCommunityMemberCallback(connectionId, {
              type: 'connection_disconnected',
              disconnectCode: Number.isInteger(disconnectCode) ? disconnectCode : null,
              disconnectMessage,
              occurredAt: new Date().toISOString(),
            }));
        }
      }
      session.updatedAt = new Date().toISOString();
    } catch (error) {
      logger.warn({ err: error }, 'Unable to update WhatsApp connection state');
    }
  });

  return session;
};
export const handleSessionLeaseLost = async (connectionId) => {
  const session = sessions.get(connectionId);
  if (!session || session.leaseLost) return;
  session.leaseLost = true;
  // A session without an active socket already follows its existing retry or terminal state.
  if (!session.socket || session.socketClosed) return;

  clearScheduledReconnect(connectionId);
  session.status = 'connecting';
  session.qrDataUrl = null;
  session.qrExpiresAt = null;
  session.lastDisconnectCode = null;
  session.lastDisconnectMessage = 'Redis session lease lost.';
  session.lastDisconnectedAt = session.updatedAt = new Date().toISOString();
  logger.error({ connectionId, workerId: whatsappRuntime.workerId }, 'WhatsApp session lease lost');

  // Keep the old socket unavailable until it ends, even if a manual start arrives meanwhile.
  await session.socket.end(new Error(session.lastDisconnectMessage));
  session.socketClosed = true;
  const registered = hasAuthenticatedSession(session);
  session.statusCallback = session.statusCallback.then(() => postCommunityMemberCallback(connectionId, {
    type: 'connection_disconnected',
    disconnectCode: null,
    disconnectMessage: session.lastDisconnectMessage,
    occurredAt: session.lastDisconnectedAt,
  }));
  await session.statusCallback;
  if (sessions.get(connectionId) !== session) return;
  if (registered) scheduleConnectionRestart(connectionId, session);
  else session.status = 'disconnected';
};

export const scheduleConnectionRestart = (connectionId, staleSession, delayMs = 350) => {
  if (reconnectTimers.has(connectionId)) return;

  const timer = setTimeout(async () => {
    reconnectTimers.delete(connectionId);
    try {
      await staleSession.credentialsSave;
      if (sessions.get(connectionId) !== staleSession) return;
      sessions.delete(connectionId);
      await startConnection(connectionId, {
        retainedQrDataUrl: staleSession.authState?.creds?.registered === true ? null : staleSession.qrDataUrl,
        requireLock: staleSession.leaseLost === true,
      });
    } catch (error) {
      const current = sessions.get(connectionId);
      if (!current || current === staleSession) {
        staleSession.status = 'connecting';
        staleSession.updatedAt = new Date().toISOString();
        sessions.set(connectionId, staleSession);
        scheduleConnectionRestart(connectionId, staleSession, Math.min(30_000, Math.max(1_000, delayMs * 2)));
      }
      logger.warn({ err: error, connectionId, retryInMs: Math.min(30_000, Math.max(1_000, delayMs * 2)) }, 'Unable to restart WhatsApp session');
    }
  }, delayMs);
  reconnectTimers.set(connectionId, timer);
};
export const removeConnection = async (connectionId) => {
  clearScheduledReconnect(connectionId);
  await workerTunnels.forget(connectionId);
  const session = sessions.get(connectionId);
  try {
    if (session?.socket?.logout) await session.socket.logout();
  } catch (error) {
    logger.warn({ err: error }, 'Unable to log out WhatsApp before removing local credentials');
  }
  sessions.delete(connectionId);
  await whatsappRuntime.releaseSession(connectionId);

  const sessionDirectory = resolve(authDirectory, connectionId);
  if (!sessionDirectory.startsWith(`${authDirectory}${sep}`) && sessionDirectory !== authDirectory) {
    throw new Error('Invalid connection path.');
  }
  await rm(sessionDirectory, { recursive: true, force: true });
};
export const refreshConnectionQr = async (connectionId) => {
  clearScheduledReconnect(connectionId);
  const session = sessions.get(connectionId);
  if (session?.status === 'connected') {
    const error = new Error('A connected session does not need a new QR code.');
    error.statusCode = 409;
    throw error;
  }

  try {
    if (session?.socket?.end) await session.socket.end(new Error('QR code refreshed by user.'));
  } catch (error) {
    logger.warn({ err: error }, 'Unable to close pending QR connection');
  }
  sessions.delete(connectionId);

  const sessionDirectory = resolve(authDirectory, connectionId);
  if (!sessionDirectory.startsWith(`${authDirectory}${sep}`) && sessionDirectory !== authDirectory) {
    throw new Error('Invalid connection path.');
  }
  await rm(sessionDirectory, { recursive: true, force: true });
  return startConnection(connectionId);
};
export const restoreSavedConnections = async () => {
  const entries = await readdir(authDirectory, { withFileTypes: true });
  await Promise.all(entries
    .filter((entry) => entry.isDirectory() && isValidConnectionId(entry.name))
    .map((entry) => startConnection(entry.name).catch((error) => {
      logger.warn({ err: error, connectionId: entry.name }, 'Unable to restore WhatsApp session');
    })));
};
