// WhatsApp session status, queued operations and profile (name and picture) (moved verbatim from server.mjs).
import { readFile, rm } from 'node:fs/promises';
import { removeProfilePicture, storeProfilePicture } from '../services/whatsapp/profile-picture-cache.mjs';
import { MAX_PROFILE_PICTURE_BYTES, PROFILE_PICTURE_REFRESH_INTERVAL_MS, profilePictureCacheDirectory, profileUploadDirectory } from './config.mjs';
import { logger, reconnectTimers, sessions, whatsappOperationQueue } from './state.mjs';
import { fetchBoundedPublicHttps, managedUploadPath } from './media.mjs';

export const clearScheduledReconnect = (connectionId) => {
  const timer = reconnectTimers.get(connectionId);
  if (timer) clearTimeout(timer);
  reconnectTimers.delete(connectionId);
};
export const hasAuthenticatedSession = (session) => (
  session.authState?.creds?.registered === true
  || (typeof session.authState?.creds?.me?.id === 'string' && session.authState.creds.me.id !== '')
);
export const normalizedProfileName = (value) => {
  if (typeof value !== 'string') return null;
  const normalized = value.replace(/[\p{C}]/gu, '').trim();
  return normalized === '' ? null : Array.from(normalized).slice(0, 25).join('');
};
export const currentProfileName = (session) => {
  const candidates = [
    session.profileName,
    session.authState?.creds?.me?.name,
    session.socket?.user?.name,
    session.socket?.user?.notify,
    session.socket?.user?.verifiedName,
  ];
  for (const candidate of candidates) {
    const profileName = normalizedProfileName(candidate);
    if (profileName !== null) return profileName;
  }
  return null;
};
export const sessionStatus = (session) => ({
  connectionId: session.connectionId,
  status: session.status,
  authenticated: hasAuthenticatedSession(session),
  recovering: session.status === 'connecting' && hasAuthenticatedSession(session),
  qrDataUrl: session.qrDataUrl,
  phoneNumber: session.phoneNumber,
  profileName: currentProfileName(session),
  profilePictureVersion: session.profilePictureVersion,
  lastDisconnectCode: session.lastDisconnectCode ?? null,
  lastDisconnectMessage: session.lastDisconnectMessage ?? null,
  egress: session.egress ? { mode: session.egress.mode, workerId: session.egress.workerId ?? null } : null,
  lastConnectedAt: session.lastConnectedAt ?? null,
  lastDisconnectedAt: session.lastDisconnectedAt ?? null,
  qrExpiresAt: session.qrExpiresAt,
  updatedAt: session.updatedAt,
});
export const operationResponse = ({ value, operation }) => {
  if (value && typeof value === 'object' && !Array.isArray(value)) {
    return { ...value, operation };
  }
  return { result: value, operation };
};
export const queueWhatsAppOperation = (connectionId, options, execute) => whatsappOperationQueue.enqueue(connectionId, {
  ...options,
  execute,
});
export const resolveProfilePictureUrl = async (socket, state) => {
  const candidateJids = [
    state.creds.me?.id,
    state.creds.me?.lid,
    socket.user?.id,
    socket.user?.lid,
  ].filter((jid, index, values) => typeof jid === 'string' && jid !== '' && values.indexOf(jid) === index);

  for (const jid of candidateJids) {
    for (const type of ['image', 'preview']) {
      try {
        const url = await socket.profilePictureUrl(jid, type, 8_000);
        if (typeof url === 'string' && url !== '') return url;
      } catch {
        // Tentar o próximo identificador ou tamanho de imagem.
      }
    }
  }

  return null;
};
const fetchProfilePictureBytes = async (value) => {
  const { buffer } = await fetchBoundedPublicHttps(value, MAX_PROFILE_PICTURE_BYTES, {
    allowedHostSuffixes: ['.whatsapp.net', '.whatsapp.com', '.fbcdn.net', '.fbsbx.com'],
  });
  if (buffer.length < 1 || buffer.length > MAX_PROFILE_PICTURE_BYTES) {
    throw new Error('WhatsApp profile picture has an invalid size.');
  }
  return buffer;
};
export const hydrateProfilePicture = async (session, { force = false } = {}) => {
  if (session.status !== 'connected' || !session.fetchProfilePicture) return;
  if (!force && session.profilePictureRefreshedAt > 0
    && Date.now() - session.profilePictureRefreshedAt < PROFILE_PICTURE_REFRESH_INTERVAL_MS) return;
  if (session.profilePictureLoading) {
    await session.profilePictureLoading;
    return;
  }

  session.profilePictureLoading = (async () => {
    const url = await session.fetchProfilePicture();
    session.profilePictureRefreshedAt = Date.now();
    if (url) {
      const cached = await storeProfilePicture({
        directory: profilePictureCacheDirectory,
        connectionId: session.connectionId,
        bytes: await fetchProfilePictureBytes(url),
      });
      session.profilePictureUrl = url;
      session.profilePictureVersion = cached.version;
      session.updatedAt = new Date().toISOString();
    }
  })()
    .catch((error) => {
      logger.debug({ err: error }, 'Unable to fetch WhatsApp profile picture');
    })
    .finally(() => {
      session.profilePictureLoading = null;
    });

  await session.profilePictureLoading;
};
const scheduleProfilePictureRefresh = (session, delayMs) => {
  const timer = setTimeout(() => {
    if (sessions.get(session.connectionId) !== session || session.status !== 'connected') return;
    session.profilePictureRefreshedAt = 0;
    void hydrateProfilePicture(session, { force: true });
  }, delayMs);
  timer.unref();
};
export const updateWhatsAppProfile = async (connectionId, { name, picturePath, removePicture }) => {
  const session = sessions.get(connectionId);
  if (!session) {
    const error = new Error('Connection not found.');
    error.statusCode = 404;
    throw error;
  }
  if (session.status !== 'connected' || !session.socket || !session.authState?.creds?.me?.id) {
    const error = new Error('WhatsApp connection is not ready.');
    error.statusCode = 409;
    throw error;
  }
  if (name !== '' && (name.length > 25 || /[\p{C}]/u.test(name))) {
    const error = new Error('Invalid WhatsApp profile name.');
    error.statusCode = 422;
    throw error;
  }
  if (picturePath && removePicture) {
    const error = new Error('A profile picture cannot be replaced and removed at the same time.');
    error.statusCode = 422;
    throw error;
  }
  if (name === '' && !picturePath && !removePicture) {
    const error = new Error('No profile changes were provided.');
    error.statusCode = 422;
    throw error;
  }

  if (name !== '') {
    await session.socket.updateProfileName(name);
    session.profileName = normalizedProfileName(name);
  }

  if (removePicture) {
    await session.socket.removeProfilePicture(session.authState.creds.me.id);
    session.profilePictureUrl = null;
    session.profilePictureVersion = null;
    session.profilePictureRefreshedAt = Date.now();
    await removeProfilePicture({ directory: profilePictureCacheDirectory, connectionId });
  } else if (picturePath) {
    const managedPicturePath = managedUploadPath(profileUploadDirectory, picturePath, 'Invalid profile picture path.');

    try {
      const picture = await readFile(managedPicturePath);
      if (picture.length === 0 || picture.length > MAX_PROFILE_PICTURE_BYTES) {
        const error = new Error('Invalid profile picture size.');
        error.statusCode = 422;
        throw error;
      }
      await session.socket.updateProfilePicture(session.authState.creds.me.id, picture);
      session.profilePictureUrl = null;
      session.profilePictureRefreshedAt = 0;
    } finally {
      await rm(managedPicturePath, { force: true }).catch(() => undefined);
    }
  }

  if (picturePath) {
    await hydrateProfilePicture(session, { force: true });
    // A foto pode levar alguns segundos para se propagar nos servidores do
    // WhatsApp. Estes retries atualizam o cache assim que a nova URL aparecer.
    scheduleProfilePictureRefresh(session, 5_000);
    scheduleProfilePictureRefresh(session, 20_000);
  }
  session.updatedAt = new Date().toISOString();
  return session;
};
export const connectedSession = (connectionId) => {
  const session = sessions.get(connectionId);
  if (!session) {
    const error = new Error('Connection not found.');
    error.statusCode = 404;
    throw error;
  }
  if (session.status !== 'connected' || !session.socket) {
    const error = new Error('WhatsApp connection is not ready.');
    error.statusCode = 409;
    throw error;
  }
  return session;
};
