// WhatsApp communities: creation, metadata, members, invites and settings (moved verbatim from server.mjs).
import { createHash } from 'node:crypto';
import { readFile } from 'node:fs/promises';
import { generateProfilePicture } from '@whiskeysockets/baileys';
import { createCommunityWithPermissions, assertCommunitySocketSupport, setCommunityGroupCreationMode, readCommunityPermissionState } from '../services/whatsapp/community/community-group-permissions.mjs';
import { MAX_GROUP_PICTURE_BYTES, campaignCommunityUploadDirectory } from './config.mjs';
import { communityCreationLedger, logger, sessions } from './state.mjs';
import { isValidCommunityId, isValidCreationKey, isValidGroupId } from './util.mjs';
import { managedUploadPath } from './media.mjs';
import { connectedSession } from './sessions.mjs';
import { broadcastPause } from './broadcast-validation.mjs';
import { isOwnWelcomeRecipient, participantPhoneJid, resolvedParticipantName } from './welcome.mjs';
import { normalizedJidPhone } from './incoming.mjs';
import { resolveCommunityAnnouncementDestination } from './broadcast-send.mjs';
import { executeGroupProvision, extractGroupId } from './groups.mjs';

export const assertCommunitySupport = (session) => {
  assertCommunitySocketSupport(session.socket);
};
export const validateCommunityConfiguration = ({ communityName, communityDescription, picturePath, creationKey }, requireCreationKey = true) => {
  if (typeof communityName !== 'string' || communityName.length < 2 || communityName.length > 120 || /[\p{C}]/u.test(communityName)) {
    const error = new Error('Invalid community name.');
    error.statusCode = 422;
    throw error;
  }
  if (typeof communityDescription !== 'string' || communityDescription.length > 1_000 || /[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u.test(communityDescription)) {
    const error = new Error('Invalid community description.');
    error.statusCode = 422;
    throw error;
  }
  if (requireCreationKey && !isValidCreationKey(creationKey)) {
    const error = new Error('Invalid community configuration.');
    error.statusCode = 422;
    throw error;
  }
  if (picturePath) managedUploadPath(campaignCommunityUploadDirectory, picturePath, 'Invalid community picture path.');
};
export const applyManagedPhoto = async (session, entityId, picturePath, directory, expectedHash = null, beforeTransport = null) => {
  const managedPath = managedUploadPath(directory, picturePath, 'Invalid picture path.');
  const picture = await readFile(managedPath);
  if (picture.length === 0 || picture.length > MAX_GROUP_PICTURE_BYTES
    || (expectedHash !== null && createHash('sha256').update(picture).digest('hex') !== expectedHash)) {
    const error = new Error('Invalid picture content.'); error.statusCode = 422; throw error;
  }
  // Decode with the same SDK before declaring transport started. Invalid images cannot become uncertain uploads.
  await generateProfilePicture(picture);
  if (beforeTransport) await beforeTransport();
  await session.socket.updateProfilePicture(entityId, picture);
};
const applyCommunityPicture = async (session, communityId, picturePath, warnings) => {
  if (!picturePath) return true;
  try {
    await applyManagedPhoto(session, communityId, picturePath, campaignCommunityUploadDirectory);
    return true;
  } catch (error) {
    warnings.push('A capa poderá ser ajustada diretamente no WhatsApp.');
    logger.warn({ err: error, communityId }, 'Unable to update community picture');
    return false;
  }
};
export const createWhatsAppCommunity = async (connectionId, { communityName, communityDescription, picturePath, creationKey, generalChatEnabled = false, settings = null }) => {
  let session;

  return communityCreationLedger.execute(connectionId, creationKey,
    { communityName, communityDescription, picturePath, generalChatEnabled, settings }, async (checkpoint, markStep) => {
    const groupCreationMode = settings?.groupCreationMode === 'anyone' ? 'anyone' : 'admins';
    const created = await createCommunityWithPermissions({
      sock: session.socket,
      subject: communityName,
      body: communityDescription,
      createGeneralChat: generalChatEnabled,
      groupCreationMode,
      logger,
    });
    let communityId = extractGroupId(created);
    await checkpoint(communityId);
    const warnings = [];
    let groupCreationPermission = {
      requestedMode: groupCreationMode === 'admins' ? 'admins_only' : 'all_members',
      protocolRequestSucceeded: created.protocolRequestSucceeded === true,
      metadataConfirmed: false,
      behaviorConfirmed: false,
    };
    if (picturePath) {
      await markStep('picture', 'in_flight');
      const pictureConfirmed = await applyCommunityPicture(session, communityId, picturePath, warnings);
      await markStep('picture', pictureConfirmed ? 'confirmed' : 'uncertain');
    }
    if (settings !== null) {
      await markStep('settings', 'in_flight');
      const settingsResult = await updateWhatsAppCommunitySettings(connectionId, communityId, settings);
      if (Array.isArray(settingsResult?.warnings)) warnings.push(...settingsResult.warnings);
      if (settingsResult?.groupCreationPermission) groupCreationPermission = settingsResult.groupCreationPermission;
      await markStep('settings', Array.isArray(settingsResult?.warnings) && settingsResult.warnings.length === 0
        ? 'confirmed' : 'uncertain');
    }
    await markStep('metadata', 'in_flight');
    try {
      const metadata = await getWhatsAppCommunityMetadata(connectionId, communityId);
      if (metadata?.communityId === communityId) {
        await markStep('metadata', 'confirmed');
      } else {
        warnings.push('A Comunidade foi criada, mas os metadados iniciais ainda não foram confirmados.');
        await markStep('metadata', 'uncertain');
      }
    } catch (error) {
      warnings.push('A Comunidade foi criada, mas os metadados iniciais ainda não foram confirmados.');
      logger.warn({ err: error, communityId }, 'Unable to confirm community metadata after creation');
      await markStep('metadata', 'uncertain');
    }

    return { communityId, warnings, groupCreationPermission };
  }, () => {
    session = connectedSession(connectionId);
    assertCommunitySupport(session);
    validateCommunityConfiguration({ communityName, communityDescription, picturePath, creationKey });
    if (typeof generalChatEnabled !== 'boolean') throw Object.assign(new Error('Invalid General chat setting.'), { statusCode: 422 });
    if (settings !== null && (typeof settings !== 'object' || Array.isArray(settings)))
      throw Object.assign(new Error('Invalid Community settings.'), { statusCode: 422 });
  });
};
export const updateWhatsAppCommunity = async (connectionId, communityId, { communityName, communityDescription, picturePath }, markStep = null) => {
  const session = connectedSession(connectionId);
  assertCommunitySupport(session);
  if (!isValidCommunityId(communityId)) {
    const error = new Error('Invalid community id.');
    error.statusCode = 422;
    throw error;
  }
  if (typeof session.socket.communityUpdateSubject !== 'function' || typeof session.socket.groupUpdateDescription !== 'function' || typeof session.socket.updateProfilePicture !== 'function') {
    const error = new Error('This Baileys version does not provide the required community update methods.');
    error.statusCode = 501;
    throw error;
  }
  validateCommunityConfiguration({ communityName, communityDescription, picturePath, creationKey: null }, false);
  if (markStep) await markStep('subject', 'in_flight');
  await session.socket.communityUpdateSubject(communityId, communityName);
  if (markStep) await markStep('subject', 'confirmed');
  const warnings = [];
  if (markStep) await markStep('description', 'in_flight');
  try {
    await session.socket.groupUpdateDescription(communityId, communityDescription || undefined);
    if (markStep) await markStep('description', 'confirmed');
  } catch (error) {
    if (markStep) await markStep('description', 'uncertain');
    warnings.push('A descrição não pôde ser confirmada automaticamente neste momento.');
    logger.warn({ err: error, communityId }, 'Unable to update community description');
  }
  if (picturePath && markStep) await markStep('picture', 'in_flight');
  const pictureConfirmed = await applyCommunityPicture(session, communityId, picturePath, warnings);
  if (picturePath && markStep) await markStep('picture', pictureConfirmed ? 'confirmed' : 'uncertain');
  return { communityId, warnings };
};
export const createWhatsAppCommunityGroup = async (connectionId, communityId, group) => {
  if (!isValidCommunityId(communityId)) throw new Error('Invalid parent Community.');
  return executeGroupProvision(connectionId, 'child', { ...group, communityId });
};
export const getWhatsAppCommunityMetadata = async (connectionId, communityId) => {
  const session = connectedSession(connectionId);
  assertCommunitySupport(session);
  if (!isValidCommunityId(communityId)) {
    const error = new Error('Invalid community id.');
    error.statusCode = 422;
    throw error;
  }
  let metadata;
  let metadataError;
  for (let attempt = 0; attempt < 2 && !metadata; attempt += 1) {
    try {
      metadata = await session.socket.communityMetadata(communityId);
    } catch (communityMetadataError) {
      metadataError ??= communityMetadataError;
      // Some current WhatsApp Web builds reject the Community-specific metadata
      // query while still accepting the standard group metadata query for the
      // same Community JID.
      try {
        metadata = await session.socket.groupMetadata(communityId);
        logger.debug({ communityId }, 'Using group metadata fallback for Community members');
      } catch {
        if (attempt === 0) {
          // Concurrent Community queries occasionally return an empty stanza in
          // Baileys. A short staggered retry avoids exposing that transient
          // parser failure as an unavailable member counter.
          const stagger = [...communityId].reduce((total, character) => total + character.charCodeAt(0), 0) % 180;
          await broadcastPause(220 + stagger);
        }
      }
    }
  }
  if (!metadata) throw metadataError ?? new Error('Unable to load Community metadata.');
  const communityParticipantCount = Array.isArray(metadata?.participants) ? metadata.participants.length : 0;
  let participantCount = communityParticipantCount;
  let participantSource = 'community';
  try {
    // A person joining through the Community link is also represented in the
    // default announcement group. That group's metadata is the reliable live
    // source for the member counter shown on the campaign card.
    const announcement = await resolveCommunityAnnouncementDestination(session, communityId);
    if (Array.isArray(announcement.metadata?.participants)) {
      participantCount = announcement.metadata.participants.length;
      participantSource = 'announcement_group';
    }
  } catch (error) {
    logger.debug({ err: error, communityId }, 'Using Community metadata fallback for member count');
  }
  return {
    communityId: typeof metadata?.id === 'string' ? metadata.id : communityId,
    subject: typeof metadata?.subject === 'string' ? metadata.subject : null,
    description: typeof metadata?.desc === 'string' ? metadata.desc : null,
    owner: typeof metadata?.owner === 'string' ? metadata.owner : null,
    participants: participantCount,
    participantSource,
  };
};
export const getWhatsAppCommunityMembers = async (connectionId, communityId) => {
  const session = connectedSession(connectionId);
  assertCommunitySupport(session);
  if (!isValidCommunityId(communityId)) {
    const error = new Error('Invalid community id.');
    error.statusCode = 422;
    throw error;
  }

  // People entering through the Community link are represented in its native
  // announcement group. This is the same source used by the live member count.
  const announcement = await resolveCommunityAnnouncementDestination(session, communityId);
  const participants = Array.isArray(announcement.metadata?.participants) ? announcement.metadata.participants : [];
  const collectMembers = () => {
    const members = [];
    const seen = new Set();
    for (const participant of participants) {
      const jid = participantPhoneJid(participant);
      if (!jid || isOwnWelcomeRecipient(session, jid)) continue;
      const phone = jid.split('@')[0].split(':')[0];
      if (!/^[0-9]{10,15}$/.test(phone) || seen.has(phone)) continue;
      seen.add(phone);
      const name = resolvedParticipantName(session, participant);
      const role = typeof participant?.admin === 'string' ? participant.admin.toLowerCase() : '';
      members.push({ phone, name, isAdmin: role === 'admin' || role === 'superadmin' });
    }
    return members;
  };
  const members = collectMembers();
  return { communityId, memberCount: members.length, members };
};
export const getWhatsAppCommunityInvite = async (connectionId, communityId) => {
  const session = connectedSession(connectionId);
  assertCommunitySupport(session);
  if (!isValidCommunityId(communityId) || typeof session.socket.communityInviteCode !== 'function') {
    const error = new Error('This Baileys version does not provide Community invite codes.');
    error.statusCode = 501;
    throw error;
  }
  const inviteCode = await session.socket.communityInviteCode(communityId);
  if (typeof inviteCode !== 'string' || !/^[A-Za-z0-9_-]{8,64}$/.test(inviteCode)) {
    const error = new Error('WhatsApp did not return a valid Community invite code.');
    error.statusCode = 502;
    throw error;
  }
  return { inviteUrl: `https://chat.whatsapp.com/${inviteCode}` };
};
/**
 * Compatibility adapter for properties still transported through WhatsApp
 * Web's MEX mutation, currently used here only for the member-add policy.
 * Group creation uses the presence-based `w:g2` service below.
 */
const updateCommunityMexProperty = async (session, communityId, property) => {
  if (typeof session.socket?.query !== 'function') {
    throw new Error('This Baileys socket does not expose Community IQ queries.');
  }

  const update = JSON.stringify(property);
  const variables = JSON.stringify({
    variables: {
      group_id: communityId,
      update,
    },
  });
  const response = await session.socket.query({
    tag: 'iq',
    attrs: { type: 'get', xmlns: 'w:mex', to: 's.whatsapp.net' },
    content: [{
      tag: 'query',
      // WAWebMexUpdateGroupPropertyJobMutation.
      attrs: { query_id: '9418211574894172' },
      content: Buffer.from(variables, 'utf8'),
    }],
  });

  if (response?.attrs?.type !== 'result') {
    throw new Error('WhatsApp did not accept the MEX Community property update.');
  }

  const result = Array.isArray(response.content)
    ? response.content.find((node) => node?.tag === 'result')
    : null;
  const rawPayload = result?.content;
  const jsonPayload = Buffer.isBuffer(rawPayload)
    ? rawPayload.toString('utf8')
    : typeof rawPayload === 'string'
      ? rawPayload
      : null;
  // Some WhatsApp Web builds acknowledge this mutation with an empty result.
  // A successful IQ result is still the protocol-level confirmation in that
  // case; only inspect the payload when the relay supplied one.
  if (!jsonPayload) return;

  let payload;
  try {
    payload = JSON.parse(jsonPayload);
  } catch {
    return;
  }
  const state = payload?.data?.xwa2_group_update_property?.state;
  if (typeof state === 'string' && state !== 'ACTIVE') {
    const safeState = typeof state === 'string' && /^[A-Z_]{1,48}$/.test(state) ? state : 'missing';
    const dataKeys = payload?.data && typeof payload.data === 'object'
      ? Object.keys(payload.data).filter((key) => /^[a-zA-Z0-9_]{1,80}$/.test(key)).slice(0, 5).join(',')
      : 'none';
    throw new Error(`WhatsApp rejected the Community group policy update (state: ${safeState}; data: ${dataKeys}).`);
  }
};
const updateCommunityGroupCreationMode = async (session, communityId, mode) => {
  const result = await setCommunityGroupCreationMode({
    sock: session.socket,
    communityJid: communityId,
    mode,
    logger,
  });
  if (result.metadataConfirmed !== true) {
    throw new Error(`WhatsApp metadata still reports the Community group policy as ${result.observedMode ?? 'unknown'}.`);
  }
  return result;
};
/**
 * Dispatches the Community toggles with the current grouped `w:g2` shape.
 *
 * Baileys 7.0.0-rc14 exposes individual helpers for these settings, but the
 * current WhatsApp relay rejects those older one-property forms for Community
 * parent groups. WhatsApp Web sends them together and places the join approval
 * state on `membership_approval_mode.group_join_mode`. Some current relay
 * builds do not answer this settings IQ; `sendNode` intentionally dispatches
 * it without making the rest of the settings flow wait for an ACK that never
 * arrives.
 */
const dispatchCommunityBaseSettings = async (session, communityId, { announce, locked, joinApproval }) => {
  // announce is a fixed product policy for Avisos, not a writable parent flag.
  // Never mutate the announcement child or create a chat as a side effect.
  if (announce !== true) throw new Error('Community announcement policy is fixed.');
  if (typeof session.socket?.query !== 'function') {
    throw new Error('This Baileys socket does not expose Community IQ dispatch.');
  }
  // Match the installed SDK: one acknowledged IQ per setting. sendNode only
  // confirms socket transport, and sibling mutations are not a groupQuery.
  const current = await readCommunityPermissionState(session.socket, communityId);
  for (const node of [
    ...(locked === current.locked ? [] : [{ tag: locked ? 'locked' : 'unlocked', attrs: {} }]),
    ...(joinApproval === current.joinApproval ? [] : [{ tag: 'membership_approval_mode', attrs: {}, content: [{ tag: 'community_join', attrs: { state: joinApproval } }] }]),
  ]) {
    await session.socket.query({ tag: 'iq', attrs: { type: 'set', xmlns: 'w:g2', to: communityId }, content: [node] });
  }
};
export const updateWhatsAppCommunitySettings = async (connectionId, communityId, settings) => {
  const session = connectedSession(connectionId);
  assertCommunitySupport(session);
  if (!isValidCommunityId(communityId)) throw new Error('Invalid community id.');
  const { announce, locked, memberAddMode, joinApproval, generalChatEnabled = false, groupCreationMode = 'admins' } = settings;
  if (announce !== true) {
    const error = new Error('Avisos is administrator-only; participant chat requires an explicit subgroup.');
    error.statusCode = 422;
    throw error;
  }
  if (typeof announce !== 'boolean' || typeof locked !== 'boolean' || typeof generalChatEnabled !== 'boolean' || !['admin_add', 'all_member_add'].includes(memberAddMode) || !['on', 'off'].includes(joinApproval) || !['admins', 'anyone'].includes(groupCreationMode)) throw new Error('Invalid community settings.');
  const warnings = [];
  let groupCreationPermission = null;
  // Community settings round-trip through WhatsApp's relay. A short timeout
  // produced false warnings on healthy but slightly slower sessions, even when
  // the requested change had already reached WhatsApp.
  const apply = async (label, operation, timeoutMs = 5000) => {
    let timeoutId;
    try {
      return await Promise.race([
        operation(),
        new Promise((_, reject) => {
          timeoutId = setTimeout(() => reject(new Error('Community setting request timed out.')), timeoutMs);
        }),
      ]);
    } catch (error) {
      warnings.push(label);
      logger.warn({
        err: error,
        communityKey: createHash('sha256').update(communityId).digest('hex').slice(0, 12),
        label,
      }, 'Unable to update Community setting');
    } finally {
      if (timeoutId) clearTimeout(timeoutId);
    }
  };
  // A Community parent exposes group creation policy, not group-chat controls.
  // Legacy template fields remain readable but are never sent to the parent
  // or redirected to Avisos/child groups by this shared adapter.
  groupCreationPermission = await apply('criação de grupos', () => updateCommunityGroupCreationMode(session, communityId, groupCreationMode), 30000);
  return { communityId, warnings, generalChatAppliesToNewCommunities: true, groupCreationPermission,
    writableSettings: ['groupCreationMode'], legacySettingsNotApplied: ['locked','memberAddMode','joinApproval'] };
};
export const getWhatsAppGroupMetadata = async (connectionId, groupId) => {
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
  if (!isValidGroupId(groupId)) {
    const error = new Error('Invalid group id.');
    error.statusCode = 422;
    throw error;
  }
  const metadata = await session.socket.groupMetadata(groupId);
  const members = [];
  for (const participant of Array.isArray(metadata?.participants) ? metadata.participants : []) {
    const phone = normalizedJidPhone(participant?.id || participant?.phoneNumber || participant?.lid || '');
    if (!phone) continue;
    const role = participant?.admin;
    members.push({ phone, name: null, isAdmin: role === 'admin' || role === 'superadmin' });
  }
  return {
    groupId,
    memberCount: members.length,
    members,
  };
};
