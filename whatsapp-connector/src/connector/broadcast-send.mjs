// Sending community broadcasts and direct contact broadcasts (moved verbatim from server.mjs).
import { createHash } from 'node:crypto';
import { resolve } from 'node:path';
import { WAMessageStatus, areJidsSameUser } from '@whiskeysockets/baileys';
import { sendCommunityAnnouncement } from '../services/whatsapp/community/send-community-announcement.mjs';
import { broadcastFailureStatus, pendingBroadcastTargetIds } from '../services/whatsapp/broadcast-delivery-policy.mjs';
import { broadcastConnectionCandidates, normalizeBroadcastRoutes } from '../services/whatsapp/broadcast-routing.mjs';
import { resolveRegisteredWhatsAppPhone, whatsAppPhoneIdentityKey } from '../services/whatsapp/brazilian-phone-resolver.mjs';
import { isWhatsAppRateLimitError } from '../infrastructure/whatsapp-operation-queue.mjs';
import { BROADCAST_SEND_DELAY_MS, BROADCAST_SERVER_ACK_TIMEOUT_MS } from './config.mjs';
import { contactBroadcastLedger, logger } from './state.mjs';
import { isValidGroupId } from './util.mjs';
import { readCampaignMessageImage, readCampaignVoiceNote, sanitizeCampaignMessage } from './media.mjs';
import { connectedSession } from './sessions.mjs';
import { broadcastPause, validateBroadcast } from './broadcast-validation.mjs';
import { rememberSentPollMessage } from './polls.mjs';
import { queueEngagementSnapshot } from './engagement.mjs';

export const resolveCommunityAnnouncementDestination = async (session, communityId) => {
  if (typeof session.socket?.communityFetchLinkedGroups !== 'function' || typeof session.socket?.groupMetadata !== 'function') {
    const error = new Error('This Baileys version does not provide Community announcement groups.');
    error.statusCode = 501;
    throw error;
  }
  const linked = await session.socket.communityFetchLinkedGroups(communityId);
  const candidates = Array.isArray(linked?.linkedGroups) ? linked.linkedGroups : [];
  let lastCandidateError = null;
  for (const candidate of candidates) {
    const groupId = typeof candidate?.id === 'string' ? candidate.id : '';
    if (!isValidGroupId(groupId)) continue;
    let metadata;
    try {
      metadata = await session.socket.groupMetadata(groupId);
    } catch (error) {
      // Sub-groups this number never joined (e.g. created by another admin) answer
      // "forbidden"; they are not the announcement group, so keep looking.
      lastCandidateError = error;
      continue;
    }
    if (metadata?.isCommunityAnnounce === true) return { groupId, metadata };
  }
  if (lastCandidateError && isWhatsAppRateLimitError(lastCandidateError)) throw lastCandidateError;

  const error = new Error('Unable to find the announcement group for this Community.');
  error.statusCode = 409;
  throw error;
};
export const broadcastErrorMessage = (error, fallback = 'O WhatsApp não confirmou o envio para esta Comunidade.') => {
  if (error instanceof Error && error.message.length > 0 && error.message.length <= 180) return error.message;
  return fallback;
};
const isRetryableBroadcastError = (error, session) => {
  if (session?.status !== 'connected') return true;
  const statusCode = Number(error?.statusCode ?? 0);
  return statusCode === 409 || statusCode === 429 || statusCode >= 500;
};
export const assertAnnouncementAdministration = (session, metadata) => {
  const ownJids = [
    session.authState?.creds?.me?.id,
    session.authState?.creds?.me?.lid,
    session.socket?.user?.id,
    session.socket?.user?.lid,
  ].filter((jid, index, values) => typeof jid === 'string' && jid !== '' && values.indexOf(jid) === index);
  const participants = Array.isArray(metadata?.participants) ? metadata.participants : [];
  const ownParticipant = participants.find((participant) => {
    const participantId = typeof participant?.id === 'string' ? participant.id : '';
    return participantId !== '' && ownJids.some((jid) => areJidsSameUser(participantId, jid));
  });

  if (!ownParticipant || !['admin', 'superadmin'].includes(String(ownParticipant.admin ?? ''))) {
    const error = new Error('O número conectado precisa ser administrador do grupo de avisos da Comunidade.');
    error.statusCode = 403;
    throw error;
  }
};
const resolveBroadcastSender = async (route, coordinatorConnectionId, communityId) => {
  const candidates = broadcastConnectionCandidates(
    route.connectionId,
    route.fallbackConnectionIds ?? [],
    coordinatorConnectionId,
    route.strictSender === true,
  );
  let lastError = null;
  for (const candidateConnectionId of candidates) {
    try {
      const session = connectedSession(candidateConnectionId);
      const destination = await resolveCommunityAnnouncementDestination(session, communityId);
      assertAnnouncementAdministration(session, destination.metadata);
      return { connectionId: candidateConnectionId, session, destination };
    } catch (error) {
      lastError = error;
    }
  }
  throw lastError ?? new Error('Nenhum número conectado consegue acessar esta Comunidade.');
};
const cacheBroadcastAck = (session, messageId, outcome) => {
  if (!messageId) return;
  session.broadcastAcknowledgements.set(messageId, outcome);
  const waiter = session.broadcastAckWaiters.get(messageId);
  if (waiter) {
    session.broadcastAckWaiters.delete(messageId);
    clearTimeout(waiter.timer);
    waiter.resolve(outcome);
  }
  const cleanupTimer = setTimeout(() => session.broadcastAcknowledgements.delete(messageId), 60_000);
  cleanupTimer.unref?.();
};
const waitForBroadcastServerAck = (session, messageId) => {
  const cached = session.broadcastAcknowledgements.get(messageId);
  if (cached) return Promise.resolve(cached);

  return new Promise((resolve) => {
    const timer = setTimeout(() => {
      session.broadcastAckWaiters.delete(messageId);
      resolve({ status: 'unconfirmed' });
    }, BROADCAST_SERVER_ACK_TIMEOUT_MS);
    session.broadcastAckWaiters.set(messageId, { resolve, timer });
  });
};
export const recordBroadcastMessageUpdate = (session, key, update) => {
  if (!key?.fromMe || typeof key.id !== 'string' || key.id === '') return;
  const status = Number(update?.status);
  if (status === WAMessageStatus.ERROR) {
    const parameter = Array.isArray(update?.messageStubParameters) ? String(update.messageStubParameters[0] ?? '') : '';
    cacheBroadcastAck(session, key.id, { status: 'failed', error: parameter === '' ? 'O WhatsApp recusou esta mensagem.' : `O WhatsApp recusou esta mensagem (${parameter}).` });
  } else if (Number.isFinite(status) && status >= WAMessageStatus.SERVER_ACK) {
    cacheBroadcastAck(session, key.id, { status: 'confirmed' });
  }
};
export const recordBroadcastMessageUpsert = (session, message) => {
  if (!message?.key?.fromMe || typeof message.key.id !== 'string' || message.key.id === '') return;
  const status = Number(message.status);
  if (Number.isFinite(status) && status >= WAMessageStatus.SERVER_ACK) {
    cacheBroadcastAck(session, message.key.id, { status: 'confirmed' });
  }
};
// Em grupos o Baileys não transforma o ACK positivo do servidor em
// messages.update; ele expõe diretamente o stanza CB:ack,class:message. O ACK
// sem atributo de erro confirma que o servidor aceitou a mensagem.
export const recordBroadcastServerAck = (session, node) => {
  const messageId = typeof node?.attrs?.id === 'string' ? node.attrs.id : '';
  if (messageId === '' || node?.attrs?.error) return;
  cacheBroadcastAck(session, messageId, { status: 'confirmed' });
};
export const sendCommunityBroadcast = async (connectionId, payload, previousResults = [], checkpoint = null) => {
  const { communityIds, message, imagePath, audioPath, disableReplies, poll, routes: rawRoutes } = validateBroadcast(payload);
  const routes = normalizeBroadcastRoutes(communityIds, rawRoutes, connectionId);
  const routesByCommunity = new Map(routes.map((route) => [route.communityId, route]));
  const image = await readCampaignMessageImage(imagePath);
  const audio = await readCampaignVoiceNote(audioPath);
  if (payload.mediaSha256 != null && (!/^[a-f0-9]{64}$/.test(payload.mediaSha256)
    || (image ?? audio) === null || createHash('sha256').update(image ?? audio).digest('hex') !== payload.mediaSha256)) {
    const error = new Error('Approved broadcast media changed.'); error.statusCode = 409; throw error;
  }
  const resultsByCommunity = new Map(
    previousResults
      .filter((entry) => entry && typeof entry.communityId === 'string')
      .map((entry) => [entry.communityId, entry]),
  );
  const pendingCommunityIds = pendingBroadcastTargetIds(communityIds, previousResults);

  for (let index = 0; index < pendingCommunityIds.length; index += 1) {
    const communityId = pendingCommunityIds[index];
    const route = routesByCommunity.get(communityId);
    let session = null;
    let senderConnectionId = route.connectionId;
    let deliveryAttempted = false;
    try {
      const sender = await resolveBroadcastSender(route, connectionId, communityId);
      session = sender.session;
      senderConnectionId = sender.connectionId;
      const destination = sender.destination;
      let announcement;
      const markInFlight = async (messageId = null) => {
        resultsByCommunity.set(communityId, {
          communityId, connectionId: senderConnectionId, destinationId: destination.groupId,
          messageId, status: 'in_flight',
        });
        if (checkpoint) await checkpoint(communityIds.map((id) => resultsByCommunity.get(id)).filter(Boolean));
        deliveryAttempted = true;
      };
      if (poll) {
        await markInFlight();
        announcement = await session.socket.sendMessage(destination.groupId, {
            poll: {
              name: poll.question,
              values: poll.options,
              selectableCount: poll.selectableCount,
              toAnnouncementGroup: true,
            },
          });
      } else {
        announcement = await sendCommunityAnnouncement({
            sock: session.socket,
            jid: destination.groupId,
            text: message,
            image,
            audio,
            disableReplies,
            logger,
            onBeforeSend: markInFlight,
          });
      }
      const messageId = typeof announcement?.key?.id === 'string'
        ? announcement.key.id
        : (typeof announcement?.messageId === 'string' ? announcement.messageId : null);
      if (!messageId) {
        const error = new Error('O conector não recebeu o identificador da mensagem enviada.');
        error.statusCode = 502;
        throw error;
      }
      // Persist the provider's identifier before waiting for its asynchronous
      // acknowledgement. A timeout must not discard the only reconciliation key.
      resultsByCommunity.set(communityId, {
        communityId, connectionId: senderConnectionId, destinationId: destination.groupId,
        messageId, status: 'in_flight',
      });
      if (checkpoint) await checkpoint(communityIds.map((id) => resultsByCommunity.get(id)).filter(Boolean));
      if (poll) {
        await rememberSentPollMessage(senderConnectionId, communityId, destination.groupId, announcement, poll);
      }
      const acknowledgement = await waitForBroadcastServerAck(session, messageId);
      resultsByCommunity.set(communityId, {
        communityId,
        connectionId: senderConnectionId,
        destinationId: destination.groupId,
        status: acknowledgement.status,
        messageId,
        ...(poll ? {
          poll: { optionCount: poll.options.length, selectableCount: poll.selectableCount },
        } : {
          interactionProtection: {
            requested: disableReplies,
            mode: announcement.mode,
            messageSecretPresent: announcement.hasMessageSecret,
            repliesProbablyDisabled: announcement.repliesProbablyDisabled,
          },
        }),
        ...(acknowledgement.error ? { error: acknowledgement.error } : {}),
      });
      queueEngagementSnapshot(session, resultsByCommunity.get(communityId), destination.metadata);
    } catch (error) {
      logger.warn({ err: error, connectionId: senderConnectionId, communityId }, 'Unable to deliver campaign broadcast');
      const priorResult = resultsByCommunity.get(communityId);
      resultsByCommunity.set(communityId, {
        communityId,
        connectionId: senderConnectionId,
        destinationId: priorResult?.destinationId ?? null,
        messageId: priorResult?.messageId ?? null,
        status: broadcastFailureStatus({
          deliveryAttempted,
          retryable: isRetryableBroadcastError(error, session),
        }),
        error: broadcastErrorMessage(error),
      });
    }
    if (checkpoint) await checkpoint(communityIds.map((id) => resultsByCommunity.get(id)).filter(Boolean));
    if (index < pendingCommunityIds.length - 1) await broadcastPause(BROADCAST_SEND_DELAY_MS);
  }
  return { results: communityIds.map((communityId) => resultsByCommunity.get(communityId)).filter(Boolean) };
};
const validateDirectContactBroadcast = (payload) => {
  const message = sanitizeCampaignMessage(payload?.message, null, 'Escreva uma mensagem válida para o disparo.');
  const recipients = [...new Map((Array.isArray(payload?.recipients) ? payload.recipients : [])
    .filter((phone) => typeof phone === 'string' && /^[0-9]{10,15}$/.test(phone))
    .map((phone) => [whatsAppPhoneIdentityKey(phone), phone])).values()];
  if (recipients.length === 0 || recipients.length > 1_000) {
    const error = new Error('Selecione entre 1 e 1.000 contatos por disparo.');
    error.statusCode = 422;
    throw error;
  }
  return { message, recipients };
};
export const runDirectContactBroadcast = async (connectionId, id) => {
  const session = connectedSession(connectionId);
  return contactBroadcastLedger.run(connectionId,id,
    async phone => {
      const resolved=await resolveRegisteredWhatsAppPhone(session.socket,phone);
      return resolved.registered===false ? null : {jid:resolved.jid};
    },async (jid,message) => {
      const answer=await session.socket.sendMessage(jid,{text:message});
      return {messageId:answer?.key?.id??null};
    });
};
export const queueDirectContactBroadcast = async (connectionId, payload) => {
  connectedSession(connectionId);
  const validated = validateDirectContactBroadcast(payload);
  const job=await contactBroadcastLedger.enqueue(connectionId,payload.operationId,validated.recipients,validated.message);
  if(job.status==='queued')setImmediate(() => runDirectContactBroadcast(connectionId,job.id)
    .catch(error=>logger.warn({err:error,connectionId,jobId:job.id},'Contact batch recovery pending')));
  return job;
};
