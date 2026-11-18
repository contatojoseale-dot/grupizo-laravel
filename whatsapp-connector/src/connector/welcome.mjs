// Welcome automations, contact names and community member callbacks (moved verbatim from server.mjs).
import { createHash, createHmac, randomUUID } from 'node:crypto';
import { mkdir, open, readFile, rename } from 'node:fs/promises';
import { areJidsSameUser } from '@whiskeysockets/baileys';
import { sendCommunityAnnouncement } from '../services/whatsapp/community/send-community-announcement.mjs';
import { scheduledDispatchAllowed } from '../infrastructure/scheduled-dispatch-guard.mjs';
import { WelcomeConfigurationFence } from '../infrastructure/welcome-configuration-fence.mjs';
import { MAX_WELCOME_AUTOMATIONS_PER_CONNECTION, WELCOME_DELIVERY_RETENTION_MS, broadcastCallbackToken, broadcastStorageDirectory, dispatchGuardUrl, memberEventCallbackToken, memberEventCallbackUrl, welcomeAutomationsPath } from './config.mjs';
import { logger, persistentWelcomeDelivery, welcomeAutomations, welcomeDeliveryLedger } from './state.mjs';
import { isValidCommunityId, isValidConnectionId, isValidDirectJid, isValidGroupId } from './util.mjs';
import { normalizeCampaignMessageImagePath, readCampaignMessageImage, sanitizeCampaignMessage } from './media.mjs';

let welcomeAutomationsPersistPromise = Promise.resolve(); // serializes writes of this module's file
const sanitizeWelcomeMessage = (message, imagePath) => sanitizeCampaignMessage(message, imagePath, 'Invalid welcome message.');
const validateWelcomeAutomations = ({ automations }) => {
  if (!Array.isArray(automations) || automations.length > MAX_WELCOME_AUTOMATIONS_PER_CONNECTION) {
    const error = new Error('Invalid welcome automations.');
    error.statusCode = 422;
    throw error;
  }

  const campaignIds = new Set();
  return automations.map((automation) => {
    const campaignId = Number(automation?.campaignId);
    const sendPrivate = automation?.sendPrivate === true;
    const sendOnFull = automation?.sendOnFull === true;
    const disableFullReplies = automation?.disableFullReplies === true;
    const capacity = Number(automation?.capacity);
    const communityIds = Array.isArray(automation?.communityIds) ? automation.communityIds : [];
    const uniqueCommunityIds = [...new Set(communityIds.filter((communityId) => typeof communityId === 'string' && isValidCommunityId(communityId)))];
    const privateMessage = typeof automation?.privateMessage === 'string' ? automation.privateMessage : automation?.message;
    const fullMessage = typeof automation?.fullMessage === 'string' ? automation.fullMessage : automation?.message;
    const privateImagePath = normalizeCampaignMessageImagePath(automation?.privateImagePath);
    const fullImagePath = normalizeCampaignMessageImagePath(automation?.fullImagePath);
    if (!Number.isSafeInteger(campaignId) || campaignId < 1 || campaignIds.has(campaignId)
      || (!sendPrivate && !sendOnFull)
      || !Number.isSafeInteger(capacity) || capacity < 10 || capacity > 10_000
      || uniqueCommunityIds.length === 0 || uniqueCommunityIds.length !== communityIds.length
      || (sendPrivate && (typeof privateMessage !== 'string' || (privateMessage.trim() === '' && privateImagePath === null)))
      || (sendOnFull && (typeof fullMessage !== 'string' || (fullMessage.trim() === '' && fullImagePath === null)))) {
      const error = new Error('Invalid welcome automation.');
      error.statusCode = 422;
      throw error;
    }
    campaignIds.add(campaignId);
    return {
      campaignId,
      privateMessage: sendPrivate ? sanitizeWelcomeMessage(privateMessage, privateImagePath) : '',
      fullMessage: sendOnFull ? sanitizeWelcomeMessage(fullMessage, fullImagePath) : '',
      privateImagePath: sendPrivate ? privateImagePath : null,
      fullImagePath: sendOnFull ? fullImagePath : null,
      sendPrivate,
      sendOnFull,
      disableFullReplies: sendOnFull && disableFullReplies,
      capacity,
      communityIds: uniqueCommunityIds,
    };
  });
};
const cleanupWelcomeDeliveryLedger = () => {
  const cutoff = Date.now() - WELCOME_DELIVERY_RETENTION_MS;
  for (const [key, deliveredAt] of welcomeDeliveryLedger) {
    if (!Number.isFinite(deliveredAt) || deliveredAt < cutoff) welcomeDeliveryLedger.delete(key);
  }
};
export const persistWelcomeAutomations = async () => {
  welcomeAutomationsPersistPromise = welcomeAutomationsPersistPromise.catch(() => {}).then(async () => {
    cleanupWelcomeDeliveryLedger();
    await mkdir(broadcastStorageDirectory, { recursive: true });
    const payload = JSON.stringify({
      automations: [...welcomeAutomations.entries()],
      configurationRevisions: welcomeConfigurationFence.snapshot(),
      deliveryLedger: [...welcomeDeliveryLedger.entries()],
    }, null, 2);
    const temporaryPath = `${welcomeAutomationsPath}.${process.pid}.${randomUUID()}.tmp`;
    const handle = await open(temporaryPath, 'w', 0o600);
    try { await handle.writeFile(payload, 'utf8'); await handle.sync(); }
    finally { await handle.close(); }
    await rename(temporaryPath, welcomeAutomationsPath);
    const directory = await open(broadcastStorageDirectory, 'r');
    try { await directory.sync(); } finally { await directory.close(); }
  });
  return welcomeAutomationsPersistPromise;
};
export const welcomeAutomationState = (connectionId) => {
  const automations = welcomeAutomations.get(connectionId) ?? [];
  return { ...welcomeConfigurationFence.state(connectionId), fingerprint: createHash('sha256').update(JSON.stringify(automations)).digest('hex'),
    automationCount: automations.length,
    communityCount: automations.reduce((total, automation) => total + automation.communityIds.length, 0) };
};
const welcomeConfigurationFence = new WelcomeConfigurationFence({
  read: (connectionId) => welcomeAutomations.get(connectionId) ?? [],
  write: (connectionId, rules) => welcomeAutomations.set(connectionId, rules),
  persist: persistWelcomeAutomations,
  allowed: (connectionId, revision, hash) => scheduledDispatchAllowed({
    url: dispatchGuardUrl, token: broadcastCallbackToken, kind: 'welcome_configuration',
    connectionId, jobId: String(revision), operationId: hash,
  }),
});
export const restoreWelcomeAutomations = async () => {
  try {
    const raw = await readFile(welcomeAutomationsPath, 'utf8');
    const stored = JSON.parse(raw);
    welcomeConfigurationFence.restore(Array.isArray(stored?.configurationRevisions) ? stored.configurationRevisions : []);
    const entries = Array.isArray(stored?.automations) ? stored.automations : [];
    for (const entry of entries) {
      const [connectionId, automations] = Array.isArray(entry) ? entry : [];
      if (typeof connectionId !== 'string' || !isValidConnectionId(connectionId)) continue;
      try {
        welcomeAutomations.set(connectionId, validateWelcomeAutomations({ automations }));
      } catch (error) {
        logger.warn({ err: error, connectionId }, 'Ignoring invalid saved welcome automation');
      }
    }
    const ledger = Array.isArray(stored?.deliveryLedger) ? stored.deliveryLedger : [];
    for (const entry of ledger) {
      const [key, deliveredAt] = Array.isArray(entry) ? entry : [];
      if (typeof key === 'string' && key.length <= 512 && Number.isFinite(deliveredAt)) {
        welcomeDeliveryLedger.set(key, deliveredAt);
      }
    }
    cleanupWelcomeDeliveryLedger();
  } catch (error) {
    if (error?.code !== 'ENOENT') logger.warn({ err: error }, 'Unable to restore welcome automations');
  }
};
export const configureWelcomeAutomations = async (connectionId, payload) => {
  if (!isValidConnectionId(connectionId)) {
    const error = new Error('Invalid connectionId.');
    error.statusCode = 422;
    throw error;
  }
  const automations = validateWelcomeAutomations(payload);
  await welcomeConfigurationFence.apply(connectionId, automations, payload.configurationRevision, payload.configurationHash);
  return welcomeAutomationState(connectionId);
};
export const welcomeDeliveryKey = (...parts) => createHash('sha256').update(parts.join('|')).digest('hex');
export const participantDirectJid = (participant) => {
  const candidates = typeof participant === 'string'
    ? [participant]
    : [participant?.phoneNumber, participant?.id, participant?.lid];
  return candidates.find((candidate) => typeof candidate === 'string' && isValidDirectJid(candidate)) ?? null;
};
// Contact capture requires a real phone JID. LID identifiers are valid for
// messaging but cannot be normalized into a stable telephone number.
export const participantPhoneJid = (participant) => {
  const candidates = typeof participant === 'string'
    ? [participant]
    : [participant?.phoneNumber, participant?.id];
  return candidates.find((candidate) => typeof candidate === 'string' && /^[0-9]+(?::[0-9]+)?@s\.whatsapp\.net$/.test(candidate)) ?? null;
};
const contactIdentityKeys = (contact) => [...new Set([
  contact?.id,
  contact?.lid,
  contact?.phoneNumber,
].filter((value) => typeof value === 'string' && value !== ''))];
export const usableContactName = (value) => {
  if (typeof value !== 'string') return null;
  const name = value.replace(/\s+/gu, ' ').trim().slice(0, 120);
  if (name === '' || /\p{C}/u.test(name) || /^\+?\d[\d\s().-]+$/u.test(name)) return null;
  return name;
};
const contactNameCandidate = (contact) => {
  // Prefer a name saved by the connected account, then the verified/profile
  // names announced by WhatsApp. The rank prevents a later push name from
  // replacing a stronger address-book name already received for the contact.
  const candidates = [
    [contact?.name, 4],
    [contact?.verifiedName, 3],
    [contact?.notify ?? contact?.pushName, 2],
    [contact?.username, 1],
  ];
  for (const [value, rank] of candidates) {
    const name = usableContactName(value);
    if (name !== null) return { name, rank };
  }
  return null;
};
export const rememberContactName = (session, contact) => {
  const keys = contactIdentityKeys(contact);
  if (keys.length === 0) return;
  const incoming = contactNameCandidate(contact);
  const existing = keys
    .map((key) => session.contactNames.get(key))
    .filter(Boolean)
    .sort((left, right) => right.rank - left.rank)[0] ?? null;
  const preferred = incoming && (!existing || incoming.rank >= existing.rank) ? incoming : existing;
  if (!preferred) return;
  for (const key of keys) session.contactNames.set(key, preferred);
  const phoneJid = keys.find((key) => /^[0-9]{1,20}(?::[0-9]{1,5})?@s\.whatsapp\.net$/.test(key));
  if (phoneJid && session.reportedContactNames.get(phoneJid) !== preferred.name) {
    session.reportedContactNames.set(phoneJid, preferred.name);
    void postCommunityMemberCallback(session.connectionId, {
      type: 'contact_name',
      participantJid: phoneJid,
      name: preferred.name,
      occurredAt: new Date().toISOString(),
    });
  }
};
export const rememberMessageContactName = (session, message) => {
  const key = message?.key;
  if (!key || key.fromMe === true) return;
  const identities = [key.participant, key.participantAlt, key.remoteJid, key.remoteJidAlt]
    .filter((value) => typeof value === 'string' && (isValidDirectJid(value) || value.endsWith('@lid')));
  if (identities.length === 0) return;
  const contact = {
    id: identities[0],
    lid: identities.find((value) => value.endsWith('@lid')),
    phoneNumber: identities.find((value) => value.endsWith('@s.whatsapp.net')),
    pushName: message?.pushName,
    verifiedName: message?.verifiedBizName,
  };
  rememberContactName(session, contact);
};
export const resolvedParticipantName = (session, participant) => {
  const direct = contactNameCandidate(participant);
  if (direct) return direct.name;
  const cached = contactIdentityKeys(participant)
    .map((key) => session.contactNames.get(key))
    .filter(Boolean)
    .sort((left, right) => right.rank - left.rank)[0];
  return cached?.name ?? null;
};
export const isOwnWelcomeRecipient = (session, recipient) => {
  const ownJids = [
    session.authState?.creds?.me?.id,
    session.authState?.creds?.me?.lid,
    session.socket?.user?.id,
    session.socket?.user?.lid,
  ].filter((jid) => typeof jid === 'string' && jid !== '');
  return ownJids.some((jid) => areJidsSameUser(recipient, jid));
};
export const sendWelcomeOnce = async (session, deliveryKey, destination, message, imagePath, { communityAnnouncement = false, disableReplies = false } = {}) => {
  if (welcomeDeliveryLedger.has(deliveryKey)) return false;
  try {
    const image = await readCampaignMessageImage(imagePath);
    const receipt = await persistentWelcomeDelivery.execute(session.connectionId, deliveryKey,
      { destination, message, imageHash: image ? createHash('sha256').update(image).digest('hex') : null,
        communityAnnouncement, disableReplies }, async () => {
      if (communityAnnouncement) return sendCommunityAnnouncement({
        sock: session.socket,
        jid: destination,
        text: message,
        image,
        disableReplies,
        logger,
      });
      const answer = await session.socket.sendMessage(destination, image
        ? { image, caption: message === '' ? undefined : message } : { text: message });
      return { messageId: answer?.key?.id ?? null };
    });
    if (receipt.sent) welcomeDeliveryLedger.set(deliveryKey, Date.now());
    return receipt.sent;
  } catch (error) {
    logger.warn({ err: error, connectionId: session.connectionId }, 'Unable to send welcome automation message');
    return false;
  }
};
export const resolveCommunityParticipantContext = async (session, update) => {
  if (!session.socket || !isValidGroupId(update?.id)) return null;
  const metadata = await session.socket.groupMetadata(update.id);
  const communityId = metadata?.isCommunity === true
    ? update.id
    : (typeof metadata?.linkedParent === 'string' ? metadata.linkedParent : '');
  if (!isValidCommunityId(communityId)) return null;
  return {
    communityId,
    groupId: update.id,
    groupName: typeof metadata?.subject === 'string' && metadata.subject.trim() !== ''
      ? metadata.subject.trim().slice(0, 120)
      : null,
    metadata,
  };
};
export const postCommunityMemberCallback = async (connectionId, event) => {
  if (memberEventCallbackUrl === '' || memberEventCallbackToken === '') return null;
  try {
    const body = JSON.stringify({ connectionId, event });
    const signature = createHmac('sha256', memberEventCallbackToken).update(body).digest('hex');
    const response = await fetch(memberEventCallbackUrl, {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        'X-Grupizo-Signature': signature,
      },
      body,
      signal: AbortSignal.timeout(8_000),
    });
    if (!response.ok) {
      const responseBody = (await response.text().catch(() => '')).slice(0, 500);
      logger.warn({ statusCode: response.status, responseBody, connectionId, communityId: event.communityId, groupId: event.groupId, type: event.type }, 'Unable to synchronize Community member metrics');
      return null;
    }
    return response;
  } catch (error) {
    logger.warn({ err: error, connectionId, communityId: event.communityId, groupId: event.groupId, type: event.type }, 'Unable to synchronize Community member metrics');
    return null;
  }
};
