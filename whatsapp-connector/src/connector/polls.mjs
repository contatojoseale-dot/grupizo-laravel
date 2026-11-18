// Sent polls, vote decryption and poll response callbacks (moved verbatim from server.mjs).
import { createHash, createHmac } from 'node:crypto';
import { mkdir, readFile, rename, writeFile } from 'node:fs/promises';
import { BufferJSON, decryptPollVote, getKeyAuthor, jidNormalizedUser, normalizeMessageContent } from '@whiskeysockets/baileys';
import { broadcastStorageDirectory, pollResponseCallbackToken, pollResponseCallbackUrl, sentPollMessagesPath } from './config.mjs';
import { logger, sentPollMessages } from './state.mjs';
import { isValidConnectionId } from './util.mjs';
import { broadcastPause } from './broadcast-validation.mjs';
import { participantPhoneJid, resolvedParticipantName } from './welcome.mjs';
import { normalizedJidPhone, resolveParticipantPhoneJid } from './incoming.mjs';

export let sentPollMessagesPersistPromise = Promise.resolve(); // serializes writes of this module's file
// O proto do Baileys pode expor messageSecret como Buffer durante a sessão,
// mas o JSON persistido pelo BufferJSON também pode chegar como Base64 simples
// em instalações que já tinham uma enquete salva. A descriptografia precisa
// receber os bytes originais em ambos os casos.
const pollSecretBytes = (value) => {
  if (Buffer.isBuffer(value)) return value;
  if (value instanceof Uint8Array) return Buffer.from(value);
  if (value && typeof value === 'object' && value.type === 'Buffer' && typeof value.data === 'string') {
    return Buffer.from(value.data, 'base64');
  }
  if (typeof value === 'string') {
    const encoded = value.trim();
    if (encoded !== '' && encoded.length % 4 === 0 && /^[A-Za-z0-9+/]+={0,2}$/u.test(encoded)) {
      return Buffer.from(encoded, 'base64');
    }
  }
  return null;
};
const sentPollStorageKey = (connectionId, messageId) => `${connectionId}:${messageId}`;
const persistSentPollMessages = async () => {
  await mkdir(broadcastStorageDirectory, { recursive: true });
  const payload = JSON.stringify([...sentPollMessages.values()], BufferJSON.replacer, 2);
  const temporaryPath = `${sentPollMessagesPath}.${process.pid}.tmp`;
  await writeFile(temporaryPath, payload, { encoding: 'utf8', mode: 0o600 });
  await rename(temporaryPath, sentPollMessagesPath);
};
const queueSentPollMessagesPersistence = () => {
  sentPollMessagesPersistPromise = sentPollMessagesPersistPromise
    .catch(() => undefined)
    .then(persistSentPollMessages);
  return sentPollMessagesPersistPromise;
};
export const rememberSentPollMessage = async (connectionId, communityId, destinationId, announcement, poll) => {
  const messageId = typeof announcement?.key?.id === 'string' ? announcement.key.id : '';
  if (messageId === '' || !announcement?.message) return;
  sentPollMessages.set(sentPollStorageKey(connectionId, messageId), {
    connectionId,
    communityId,
    destinationId,
    messageId,
    key: announcement.key,
    message: announcement.message,
    options: poll.options,
    createdAt: new Date().toISOString(),
  });
  await queueSentPollMessagesPersistence();
};
export const restoreSentPollMessages = async () => {
  try {
    const payload = await readFile(sentPollMessagesPath, 'utf8');
    const records = JSON.parse(payload, BufferJSON.reviver);
    if (!Array.isArray(records)) return;
    for (const record of records) {
      if (!record || !isValidConnectionId(record.connectionId) || typeof record.messageId !== 'string'
        || record.messageId === '' || !record.message || !Array.isArray(record.options)) continue;
      sentPollMessages.set(sentPollStorageKey(record.connectionId, record.messageId), record);
    }
  } catch (error) {
    if (error?.code !== 'ENOENT') logger.warn({ err: error }, 'Unable to restore sent poll messages');
  }
};
export const storedPollMessage = (connectionId, key) => {
  const messageId = typeof key?.id === 'string' ? key.id : '';
  return messageId === '' ? null : (sentPollMessages.get(sentPollStorageKey(connectionId, messageId)) ?? null);
};
const postPollResponseCallback = async (connectionId, responsePayload) => {
  if (pollResponseCallbackUrl === '' || pollResponseCallbackToken === '') return false;
  const body = JSON.stringify({ connectionId, response: responsePayload });
  const signature = createHmac('sha256', pollResponseCallbackToken).update(body).digest('hex');
  for (const delayMs of [0, 1_000, 3_000]) {
    if (delayMs > 0) await broadcastPause(delayMs);
    try {
      const response = await fetch(pollResponseCallbackUrl, {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          'X-Grupizo-Signature': signature,
        },
        body,
        signal: AbortSignal.timeout(8_000),
      });
      if (response.ok) return true;
      if (response.status !== 404 && response.status < 500) {
        logger.warn({ statusCode: response.status, connectionId, messageId: responsePayload.messageId }, 'Poll response callback rejected');
        return false;
      }
    } catch (error) {
      logger.debug({ err: error, connectionId, messageId: responsePayload.messageId }, 'Poll response callback unavailable');
    }
  }
  logger.warn({ connectionId, messageId: responsePayload.messageId }, 'Unable to synchronize poll response');
  return false;
};
export const pollVoteTimestamp = (value) => {
  const numeric = typeof value?.toNumber === 'function' ? value.toNumber() : Number(value);
  if (!Number.isFinite(numeric) || numeric <= 0) return new Date().toISOString();
  return new Date(numeric < 10_000_000_000 ? numeric * 1_000 : numeric).toISOString();
};
const normalizedJidCandidates = (values) => [...new Set(values
  .filter((value) => typeof value === 'string' && value !== '')
  .map((value) => {
    try {
      return jidNormalizedUser(value);
    } catch {
      return '';
    }
  })
  .filter((value) => value !== ''))];
const publishDecryptedPollVote = async (session, creationKey, voteUpdate, message = null) => {
  const stored = storedPollMessage(session.connectionId, creationKey);
  if (!stored || !voteUpdate?.vote) return false;
  const ownJid = jidNormalizedUser(session.socket?.user?.id || session.authState?.creds?.me?.id || '');
  const participantJid = (voteUpdate.participantJid || getKeyAuthor(voteUpdate.pollUpdateMessageKey || message?.key, ownJid))
    .replace(/:\d+(?=@s\.whatsapp\.net$)/u, '');
  if (!/^[0-9A-Za-z._:-]{1,128}@(s\.whatsapp\.net|lid)$/.test(participantJid)) return false;
  const selectedHashes = new Set((voteUpdate.vote.selectedOptions || []).map((option) => Buffer.from(option).toString('base64')));
  const selectedOptions = stored.options.filter((option) => selectedHashes.has(createHash('sha256').update(Buffer.from(option)).digest('base64')));
  const identity = {
    id: participantJid,
    lid: participantJid.endsWith('@lid') ? participantJid : message?.key?.participant,
    phoneNumber: participantJid.endsWith('@s.whatsapp.net') ? participantJid : message?.key?.participantAlt,
    pushName: message?.pushName,
  };
  const participantPhoneJid = await resolveParticipantPhoneJid(session, identity);
  return postPollResponseCallback(session.connectionId, {
    messageId: stored.messageId,
    destinationJid: stored.destinationId,
    participantJid,
    participantPhone: participantPhoneJid ? normalizedJidPhone(participantPhoneJid) : null,
    participantName: resolvedParticipantName(session, identity),
    selectedOptions,
    votedAt: pollVoteTimestamp(voteUpdate.senderTimestampMs),
  });
};
export const processDecryptedPollUpdates = async (session, creationKey, pollUpdates) => {
  if (!storedPollMessage(session.connectionId, creationKey) || !Array.isArray(pollUpdates)) return;
  for (const update of pollUpdates) {
    await publishDecryptedPollVote(session, creationKey, update);
  }
};
export const processIncomingPollVote = async (session, message) => {
  const content = normalizeMessageContent(message?.message);
  const pollUpdate = content?.pollUpdateMessage;
  const creationKey = pollUpdate?.pollCreationMessageKey;
  const stored = storedPollMessage(session.connectionId, creationKey);
  if (!stored || !pollUpdate?.vote) return;
  const pollEncKey = pollSecretBytes(stored.message?.messageContextInfo?.messageSecret);
  if (!pollEncKey) return;

  // WhatsApp can encrypt a Community poll with either the phone JID (PN) or
  // the companion LID. Baileys exposes both on the session/message, so try
  // the bounded set of valid pairs until AES-GCM authenticates the payload.
  const ownJids = normalizedJidCandidates([
    session.authState?.creds?.me?.id,
    session.authState?.creds?.me?.lid,
    session.socket?.user?.id,
    session.socket?.user?.lid,
  ]);
  const pollCreatorJids = normalizedJidCandidates([
    ...ownJids,
    creationKey?.participantAlt,
    creationKey?.remoteJidAlt,
    creationKey?.participant,
    creationKey?.remoteJid,
  ]);
  const voterJids = normalizedJidCandidates([
    message?.key?.participantAlt,
    message?.key?.remoteJidAlt,
    message?.key?.participant,
    message?.key?.remoteJid,
    ...ownJids.map((ownJid) => getKeyAuthor(message?.key, ownJid)),
  ]);
  let lastError = null;
  for (const pollCreatorJid of pollCreatorJids) {
    for (const voterJid of voterJids) {
      try {
        const vote = decryptPollVote(pollUpdate.vote, {
          pollCreatorJid,
          pollMsgId: stored.messageId,
          pollEncKey,
          voterJid,
        });
        await publishDecryptedPollVote(session, creationKey, {
          participantJid: voterJid,
          pollUpdateMessageKey: message.key,
          vote,
          senderTimestampMs: pollUpdate.senderTimestampMs,
        }, message);
        return;
      } catch (error) {
        lastError = error;
      }
    }
  }
  logger.warn({
    err: lastError,
    connectionId: session.connectionId,
    messageId: stored.messageId,
    pollSecretLength: pollEncKey.length,
    pollCreatorJids,
    voterJids,
  }, 'Unable to decrypt campaign poll response');
};
