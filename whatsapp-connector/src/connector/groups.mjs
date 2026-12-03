// WhatsApp groups: provisioning, listing, updates, invites and messages (moved verbatim from server.mjs).
import { createHash } from 'node:crypto';
import { readFile } from 'node:fs/promises';
import { resolveRegisteredWhatsAppPhone } from '../services/whatsapp/brazilian-phone-resolver.mjs';
import { ordinaryGroupProvisionSteps } from '../services/whatsapp/ordinary-group-provision-steps.mjs';
import { scheduledDispatchAllowed } from '../infrastructure/scheduled-dispatch-guard.mjs';
import { MAX_GROUP_PICTURE_BYTES, broadcastCallbackToken, campaignGroupUploadDirectory, dispatchGuardUrl } from './config.mjs';
import { groupProvisionLedger, logger } from './state.mjs';
import { isValidCreationKey, isValidGroupId } from './util.mjs';
import { automationMessageContent, managedUploadPath, normalizeCampaignMessageImagePath } from './media.mjs';
import { connectedSession } from './sessions.mjs';
import { assertAnnouncementAdministration } from './broadcast-send.mjs';
import { applyManagedPhoto, assertCommunitySupport } from './communities.mjs';

const validateGroupConfiguration = ({ groupName, description, accessMode, adminOnly, picturePath, creationKey }) => {
  if (typeof groupName !== 'string' || groupName.length < 2 || groupName.length > 120 || /[\p{C}]/u.test(groupName)) {
    const error = new Error('Invalid group name.');
    error.statusCode = 422;
    throw error;
  }
  if (typeof description !== 'string' || description.length > 1_000 || /[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u.test(description)) {
    const error = new Error('Invalid group description.');
    error.statusCode = 422;
    throw error;
  }
  if (!['private', 'open'].includes(accessMode) || typeof adminOnly !== 'boolean' || !isValidCreationKey(creationKey)) {
    const error = new Error('Invalid group configuration.');
    error.statusCode = 422;
    throw error;
  }
  if (picturePath) managedUploadPath(campaignGroupUploadDirectory, picturePath, 'Invalid group picture path.');
};
export const extractGroupId = (created) => {
  const groupId = typeof created?.id === 'string' ? created.id : typeof created?.gid === 'string' ? created.gid : '';
  if (!isValidGroupId(groupId)) {
    const error = new Error('WhatsApp did not return a valid group id.');
    error.statusCode = 502;
    throw error;
  }
  return groupId;
};
export const createWhatsAppGroup = async (connectionId, group) => {
  return executeGroupProvision(connectionId, 'create', group);
};
export const executeGroupProvision = async (connectionId, kind, group) => {
  const session = connectedSession(connectionId);
  validateGroupConfiguration(group);
  if (kind === 'child') assertCommunitySupport(session);
  if (kind === 'import' || kind === 'child') {
    const resource = kind === 'child' ? group.communityId : group.groupId;
    const metadata = await session.socket.groupMetadata(resource);
    if (metadata?.id !== resource || (kind === 'import' && metadata.isCommunity === true))
      throw new Error('Group provisioning resource does not match the requested type.');
    assertAnnouncementAdministration(session, metadata);
  }
  const payload = { ...group };
  if (payload.picturePath) {
    const path = managedUploadPath(campaignGroupUploadDirectory, payload.picturePath, 'Invalid group picture path.');
    const bytes = await readFile(path);
    if (!bytes.length || bytes.length > MAX_GROUP_PICTURE_BYTES) throw new Error('Invalid group picture size.');
    payload.pictureSha256 = createHash('sha256').update(bytes).digest('hex');
  }
  const actions = ordinaryGroupProvisionSteps(session, payload, { extractGroupId,
    applyPicture: (current, id, path) => applyManagedPhoto(current, id, path, campaignGroupUploadDirectory, payload.pictureSha256) });
  return groupProvisionLedger.execute(connectionId, payload.creationKey, kind, payload, actions,
    () => scheduledDispatchAllowed({ url: dispatchGuardUrl, token: broadcastCallbackToken,
      kind: 'group_provision', connectionId, jobId: payload.creationKey }));
};
// Observation only. Neither a missing receipt nor a pending step starts a provider write.
export const inspectGroupProvision = async (connectionId, operationKey) => {
  const receipt = groupProvisionLedger.get(connectionId, operationKey);
  if (!receipt?.groupId || receipt.status === 'completed') return receipt;
  const session = connectedSession(connectionId);
  const metadata = await session.socket.groupMetadata(receipt.groupId);
  let inviteUrl;
  if (['in_flight', 'uncertain'].includes(receipt.steps.metadata)) {
    const code = await session.socket.groupInviteCode(receipt.groupId);
    if (typeof code === 'string') inviteUrl = `https://chat.whatsapp.com/${code}`;
  }
  return groupProvisionLedger.reconcile(connectionId, operationKey, { ...metadata, inviteUrl });
};
// Uma única leitura do protocolo alimenta Grupos e Comunidades. Isso evita
// duplicar groupFetchAllParticipating e as consultas de foto a cada tela.
export const listWhatsAppEntities = async (connectionId, { includeGroups = true, includeCommunities = true } = {}) => {
  const session = connectedSession(connectionId);
  if (typeof session.socket.groupFetchAllParticipating !== 'function') {
    const error = new Error('This Baileys version does not provide group and Community listing.');
    error.statusCode = 501;
    throw error;
  }

  const participating = await session.socket.groupFetchAllParticipating();
  const entries = participating && typeof participating === 'object' ? Object.entries(participating) : [];
  // Foto e convite também passam pelo mesmo socket. Consultá-los com
  // Promise.all recriava concorrência dentro de uma operação já enfileirada e
  // era a principal origem dos 429 durante sincronizações com muitos grupos.
  const entities = [];
  for (const [fallbackId, metadata] of entries) {
    const jid = typeof metadata?.id === 'string' ? metadata.id : fallbackId;
    const isCommunity = metadata?.isCommunity === true;
    if (!isValidGroupId(jid) || metadata?.isCommunityAnnounce === true
      || (isCommunity && !includeCommunities) || (!isCommunity && !includeGroups)) continue;
    let pictureUrl = null;
    try {
      pictureUrl = await session.socket.profilePictureUrl(jid, 'preview', 3_500);
    } catch {
      // Itens sem foto ou sem permissão usam o avatar textual no painel.
    }
    let inviteUrl = null;
    try {
      const inviteCode = isCommunity
        ? await session.socket.communityInviteCode(jid)
        : await session.socket.groupInviteCode(jid);
      if (typeof inviteCode === 'string' && /^[A-Za-z0-9_-]{8,64}$/.test(inviteCode)) {
        inviteUrl = `https://chat.whatsapp.com/${inviteCode}`;
      }
    } catch {
      // Sem permissão de administrador, preservamos o último convite salvo.
    }
    const common = {
      name: typeof metadata?.subject === 'string' && metadata.subject.trim() !== '' ? metadata.subject.trim() : (isCommunity ? 'Comunidade sem nome' : 'Grupo sem nome'),
      description: typeof metadata?.desc === 'string' ? metadata.desc : '',
      memberCount: Array.isArray(metadata?.participants) ? metadata.participants.length : 0,
      pictureUrl: typeof pictureUrl === 'string' && pictureUrl.startsWith('https://') ? pictureUrl : null,
      inviteUrl,
    };
    entities.push(isCommunity
      ? { entityType: 'community', value: { communityId: jid, ...common } }
      : { entityType: 'group', value: { groupId: jid, ...common } });
  }
  const sortByName = (first, second) => first.name.localeCompare(second.name, 'pt-BR', { sensitivity: 'base' });
  const groups = entities.filter((entity) => entity.entityType === 'group').map((entity) => entity.value).sort(sortByName);
  const communities = entities.filter((entity) => entity.entityType === 'community').map((entity) => entity.value).sort(sortByName);

  return { groups, communities };
};
export const listWhatsAppGroups = async (connectionId) => ({ groups: (await listWhatsAppEntities(connectionId, { includeCommunities: false })).groups });
export const listWhatsAppCommunities = async (connectionId) => ({ communities: (await listWhatsAppEntities(connectionId, { includeGroups: false })).communities });
export const updateExistingWhatsAppGroup = async (connectionId, groupId, { groupName, description, picturePath, includeInvite = true }) => {
  const session = connectedSession(connectionId);
  if (!isValidGroupId(groupId)) {
    const error = new Error('Invalid group id.');
    error.statusCode = 422;
    throw error;
  }
  if (typeof groupName !== 'string' || groupName.length < 2 || groupName.length > 120 || /[\p{C}]/u.test(groupName)
    || typeof description !== 'string' || description.length > 1_000 || /[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u.test(description)) {
    const error = new Error('Invalid group template.');
    error.statusCode = 422;
    throw error;
  }
  const managedPicturePath = picturePath
    ? managedUploadPath(campaignGroupUploadDirectory, picturePath, 'Invalid group picture path.')
    : null;
  if (typeof session.socket.groupUpdateSubject !== 'function' || typeof session.socket.groupUpdateDescription !== 'function'
    || (picturePath && typeof session.socket.updateProfilePicture !== 'function')) {
    const error = new Error('This Baileys version does not provide the required group update methods.');
    error.statusCode = 501;
    throw error;
  }

  await session.socket.groupUpdateSubject(groupId, groupName);
  await session.socket.groupUpdateDescription(groupId, description || undefined);
  if (managedPicturePath) {
    await applyManagedPhoto(session, groupId, managedPicturePath, campaignGroupUploadDirectory);
  }

  let inviteUrl = null;
  if (includeInvite !== false) {
    const inviteCode = await session.socket.groupInviteCode(groupId);
    if (typeof inviteCode !== 'string' || !/^[A-Za-z0-9_-]{8,64}$/.test(inviteCode)) {
      const error = new Error('WhatsApp did not return a valid group invite code.');
      error.statusCode = 502;
      throw error;
    }
    inviteUrl = `https://chat.whatsapp.com/${inviteCode}`;
  }

  let memberCount = 0;
  try {
    const metadata = await session.socket.groupMetadata(groupId);
    if (Array.isArray(metadata?.participants)) memberCount = metadata.participants.length;
  } catch (error) {
    logger.warn({ err: error, groupId }, 'Unable to confirm group metadata after template update');
  }

  let pictureUrl = null;
  try {
    pictureUrl = await session.socket.profilePictureUrl(groupId, 'preview', 8_000);
  } catch {
    // A atualização já foi aplicada; a próxima sincronização tenta a foto.
  }
  return { groupId, inviteUrl, memberCount, pictureUrl };
};
export const leaveWhatsAppGroup = async (connectionId, groupId) => {
  const session = connectedSession(connectionId);
  if (!isValidGroupId(groupId) || typeof session.socket.groupLeave !== 'function') {
    const error = new Error('Invalid group leave request.');
    error.statusCode = 422;
    throw error;
  }
  await session.socket.groupLeave(groupId);
  return { groupId, status: 'left' };
};
export const getWhatsAppGroupInvite = async (connectionId, groupId) => {
  const session = connectedSession(connectionId);
  if (!isValidGroupId(groupId) || typeof session.socket.groupInviteCode !== 'function') {
    const error = new Error('This Baileys version does not provide group invite codes.');
    error.statusCode = 501;
    throw error;
  }
  const inviteCode = await session.socket.groupInviteCode(groupId);
  if (typeof inviteCode !== 'string' || !/^[A-Za-z0-9_-]{8,64}$/.test(inviteCode)) {
    const error = new Error('WhatsApp did not return a valid group invite code.');
    error.statusCode = 502;
    throw error;
  }
  return { inviteUrl: `https://chat.whatsapp.com/${inviteCode}` };
};
export const sendWhatsAppGroupMessage = async (connectionId, groupId, { message, imagePath, media, messageType, filename }) => {
  const session = connectedSession(connectionId);
  if (!isValidGroupId(groupId)) {
    const error = new Error('Invalid group id.');
    error.statusCode = 422;
    throw error;
  }
  const legacyImage = imagePath ? normalizeCampaignMessageImagePath(imagePath) : null;
  const payload = await automationMessageContent({
    messageType: messageType || (legacyImage ? 'image' : 'text'),
    message,
    media: media || legacyImage,
    filename,
  });
  const result = await session.socket.sendMessage(groupId, payload.content);
  const messageId = typeof result?.key?.id === 'string' ? result.key.id : null;
  return { groupId, messageId, type: payload.type, status: messageId ? 'sent' : 'unconfirmed' };
};
export const sendWhatsAppDirectMessage = async (connectionId, { recipient, caption, imagePath, media, messageType, filename }) => {
  const session = connectedSession(connectionId);
  if (typeof recipient !== 'string' || !/^[0-9]{10,15}$/.test(recipient)) {
    const error = new Error('Invalid recipient.');
    error.statusCode = 422;
    throw error;
  }
  const legacyImage = imagePath ? normalizeCampaignMessageImagePath(imagePath) : null;
  const payload = await automationMessageContent({
    messageType: messageType || (legacyImage ? 'image' : 'text'),
    message: caption,
    media: media || legacyImage,
    filename,
  });
  const resolved = await resolveRegisteredWhatsAppPhone(session.socket, recipient);
  if (resolved.registered === false || !resolved.jid) {
    const error = new Error('O número não está registrado no WhatsApp.');
    error.statusCode = 422;
    throw error;
  }
  const sent = await session.socket.sendMessage(resolved.jid, payload.content);
  const messageId = typeof sent?.key?.id === 'string' ? sent.key.id : null;
  return {
    recipient,
    messageId,
    type: payload.type,
    status: messageId ? 'sent' : 'unconfirmed',
    usedBrazilianFallback: resolved.usedFallback,
  };
};
