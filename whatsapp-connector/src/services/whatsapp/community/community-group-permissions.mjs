import { createHash } from 'node:crypto';
import { generateMessageID, getBinaryNodeChild, jidEncode } from '@whiskeysockets/baileys';
import { communityPermissionsFromNode } from './permission-state.mjs';

const VALID_COMMUNITY_JID = /^[0-9-]{8,96}@g\.us$/;
const VALID_MODES = new Set(['admins', 'anyone']);

/** The shared implementation uses query/group metadata, not obsolete community-only SDK methods. */
export const assertCommunitySocketSupport = (socket) => {
  if (typeof socket?.query !== 'function' || typeof socket?.groupMetadata !== 'function') {
    const error = new Error('Community operations require query and groupMetadata support.');
    error.statusCode = 501;
    throw error;
  }
};

const assertMode = (mode) => {
  if (!VALID_MODES.has(mode)) throw new Error('Invalid Community group creation mode.');
};

const safeCommunityKey = (jid) => createHash('sha256').update(jid).digest('hex').slice(0, 12);

const safeLog = (logger, jid, details) => {
  if (typeof logger?.info !== 'function') return;
  logger.info({ communityKey: safeCommunityKey(jid), ...details }, '[CommunityGroupPermission]');
};

const delay = (milliseconds) => new Promise((resolve) => setTimeout(resolve, milliseconds));

const isRateLimitError = (error) => {
  const message = String(error?.message ?? error ?? '').toLowerCase();
  return message.includes('rate-overlimit')
    || message.includes('rate limit')
    || message.includes('too many requests');
};

/**
 * WhatsApp throttles consecutive Community IQs aggressively. Retrying only
 * this transient response keeps bulk reconciliation reliable without turning
 * protocol rejections into false positives.
 */
const queryWithRateLimitRetry = async (sock, node, { attempts = 5 } = {}) => {
  let lastError;
  for (let attempt = 0; attempt < attempts; attempt += 1) {
    try {
      return await sock.query(node);
    } catch (error) {
      lastError = error;
      if (!isRateLimitError(error) || attempt === attempts - 1) throw error;
      const backoff = Math.min(700 * (2 ** attempt), 5_000);
      await delay(backoff);
    }
  }
  throw lastError;
};

/**
 * Builds the `<create>` payload used for a Community parent.
 *
 * The WhatsApp protocol treats `allow_non_admin_sub_group_creation` by tag
 * presence. For `admins` the node must be completely absent; a boolean false
 * is not serialized anywhere. This pure builder is intentionally exported so
 * the two wire shapes can be regression-tested without connecting WhatsApp.
 */
export const buildCommunityCreateContent = ({
  subject,
  body = '',
  descriptionId = generateMessageID().substring(0, 12),
  createGeneralChat = false,
  groupCreationMode = 'admins',
}) => {
  assertMode(groupCreationMode);
  const content = [];
  // WhatsApp never answers a create IQ carrying an empty <body>; the request
  // times out and leaves the creation uncertain. Omit the node instead.
  if (typeof body === 'string' && body.trim() !== '') {
    content.push({
      tag: 'description',
      attrs: { id: descriptionId },
      content: [{ tag: 'body', attrs: {}, content: Buffer.from(body, 'utf8') }],
    });
  }
  content.push({
    tag: 'parent',
    attrs: { default_membership_approval_mode: 'request_required' },
  });

  if (groupCreationMode === 'anyone') {
    content.push({ tag: 'allow_non_admin_sub_group_creation', attrs: {} });
  }
  if (createGeneralChat === true) {
    content.push({ tag: 'create_general_chat', attrs: {} });
  }

  return [{ tag: 'create', attrs: { subject }, content }];
};

/** Builds the explicit post-creation setter node for each direction. */
export const buildCommunityGroupCreationUpdateContent = (mode) => {
  assertMode(mode);
  return [{
    tag: mode === 'anyone'
      ? 'allow_non_admin_sub_group_creation'
      : 'not_allow_non_admin_sub_group_creation',
    attrs: {},
  }];
};

const nodeTags = (node) => Array.isArray(node?.content)
  ? node.content.map((child) => child?.tag).filter((tag) => typeof tag === 'string')
  : [];

const findCommunityNode = (response) => getBinaryNodeChild(response, 'community')
    ?? getBinaryNodeChild(response, 'group');

/**
 * Reads the raw Community parent metadata because Baileys 7.0.0-rc14 does not
 * expose this permission in its public GroupMetadata object.
 */
export const readCommunityPermissionState = async (sock, communityJid) => {
  if (!VALID_COMMUNITY_JID.test(communityJid)) throw new Error('Invalid Community parent JID.');
  const response = await sock.query({ tag: 'iq', attrs: { type: 'get', xmlns: 'w:g2', to: communityJid },
    content: [{ tag: 'query', attrs: { request: 'interactive' } }] });
  return communityPermissionsFromNode(findCommunityNode(response), communityJid);
};

export const readCommunityGroupCreationMode = async (sock, communityJid) => {
  if (!VALID_COMMUNITY_JID.test(communityJid)) throw new Error('Invalid Community parent JID.');
  const response = await queryWithRateLimitRetry(sock, {
    tag: 'iq',
    attrs: { type: 'get', xmlns: 'w:g2', to: communityJid },
    content: [{ tag: 'query', attrs: { request: 'interactive' } }],
  });
  const community = findCommunityNode(response);
  if (!community || !getBinaryNodeChild(community, 'parent')) {
    const rootTags = nodeTags(response).join(',') || 'none';
    const communityTags = nodeTags(community).join(',') || 'none';
    throw new Error(`The target is not a WhatsApp Community parent (root: ${rootTags}; children: ${communityTags}).`);
  }
  const allowTagPresent = Boolean(getBinaryNodeChild(community, 'allow_non_admin_sub_group_creation'));
  return {
    isCommunityParent: true,
    allowTagPresent,
    observedMode: allowTagPresent ? 'anyone' : 'admins',
  };
};

/**
 * Creates a Community with a permission-safe BinaryNode instead of the
 * installed Baileys helper, which always includes the non-admin allow tag.
 */
export const createCommunityWithPermissions = async ({
  sock,
  subject,
  body = '',
  createGeneralChat = false,
  groupCreationMode = 'admins',
  logger,
}) => {
  if (typeof sock?.query !== 'function') throw new Error('A valid Baileys socket is required.');
  const content = buildCommunityCreateContent({ subject, body, createGeneralChat, groupCreationMode });
  const response = await queryWithRateLimitRetry(sock, {
    tag: 'iq',
    attrs: { type: 'set', xmlns: 'w:g2', to: '@g.us' },
    content,
  });
  const group = getBinaryNodeChild(response, 'group');
  const rawId = typeof group?.attrs?.id === 'string' ? group.attrs.id : '';
  const communityId = rawId.includes('@') ? rawId : jidEncode(rawId, 'g.us');
  if (!VALID_COMMUNITY_JID.test(communityId)) {
    throw new Error('WhatsApp did not return a valid Community parent id.');
  }
  safeLog(logger, communityId, {
    mode: groupCreationMode,
    phase: 'create',
    protocolRequestSucceeded: true,
    allowTagSent: groupCreationMode === 'anyone',
  });
  return {
    id: communityId,
    protocolRequestSucceeded: true,
    metadataConfirmed: false,
    behaviorConfirmed: false,
  };
};

/**
 * Changes an existing Community and verifies the effective tag in raw metadata.
 * A successful IQ alone is not considered confirmation.
 */
export const setCommunityGroupCreationMode = async ({ sock, communityJid, mode, logger }) => {
  if (typeof sock?.query !== 'function') throw new Error('A valid Baileys socket is required.');
  assertMode(mode);
  await readCommunityGroupCreationMode(sock, communityJid); // Also validates that this is the parent.
  await queryWithRateLimitRetry(sock, {
    tag: 'iq',
    attrs: { type: 'set', xmlns: 'w:g2', to: communityJid },
    content: buildCommunityGroupCreationUpdateContent(mode),
  });

  let observed = null;
  for (let attempt = 0; attempt < 4; attempt += 1) {
    if (attempt > 0) await delay(400);
    observed = await readCommunityGroupCreationMode(sock, communityJid);
    if (observed.observedMode === mode) break;
  }
  const metadataConfirmed = observed?.observedMode === mode;
  safeLog(logger, communityJid, {
    mode,
    phase: 'update',
    protocolRequestSucceeded: true,
    metadataConfirmed,
    behaviorConfirmed: false,
  });
  return {
    communityJid,
    requestedMode: mode === 'admins' ? 'admins_only' : 'all_members',
    protocolRequestSucceeded: true,
    metadataConfirmed,
    behaviorConfirmed: false,
    observedMode: observed?.observedMode ?? null,
  };
};

export const updateCommunityPermissions = async (sock, communityJid, permissions, logger) => {
  const mode = permissions?.createGroups === 'anyone' ? 'anyone' : 'admins';
  return setCommunityGroupCreationMode({ sock, communityJid, mode, logger });
};
