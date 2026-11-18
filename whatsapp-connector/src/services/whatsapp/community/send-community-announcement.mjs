import { generateWAMessageContent, generateWAMessageFromContent, proto } from '@whiskeysockets/baileys';

/**
 * Experimental sender for a native WhatsApp Community announcement group.
 *
 * Normal Baileys text generation currently adds `messageContextInfo.messageSecret`.
 * When explicitly enabled, this service can relay a valid text protobuf without
 * that field. The absence of the field is observable and logged, but it is not
 * a WhatsApp guarantee that replies or reactions will be unavailable.
 *
 * This module intentionally does not patch Baileys or change `sock.sendMessage`
 * globally. Only callers of this function can use the experimental flow.
 */

const experimentalRepliesFlagEnabled = () => process.env.EXPERIMENTAL_DISABLE_COMMUNITY_REPLIES === 'true';

const hasMessageSecret = (message) => Boolean(message?.messageContextInfo?.messageSecret);

const safeDebug = (logger, details) => {
  if (typeof logger?.debug !== 'function') return;
  // Deliberately log identifiers and booleans only: never message text, secrets,
  // credentials, auth state, or session keys.
  logger.debug(details, '[CommunityAnnouncement]');
};

const validCaption = (text) => typeof text === 'string' && text.length <= 4_000 && !/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u.test(text);

/**
 * Sends a text announcement to the default announcement group of a Community.
 *
 * @param {{
 *   sock: { groupMetadata: Function, sendMessage: Function, relayMessage: Function, user?: { id?: string } },
 *   jid: string,
 *   text?: string,
 *   image?: Buffer,
 *   audio?: Buffer,
 *   disableReplies?: boolean,
 *   logger?: { debug?: Function },
 *   onBeforeSend?: Function,
 * }} options
 * @returns {Promise<{messageId: string, mode: 'normal'|'experimental', hasMessageSecret: boolean|null, repliesProbablyDisabled: boolean}>}
 */
export const sendCommunityAnnouncement = async ({ sock, jid, text = '', image = null, audio = null, disableReplies = false, logger, onBeforeSend }) => {
  if (!sock || typeof sock.groupMetadata !== 'function' || typeof sock.sendMessage !== 'function' || typeof sock.relayMessage !== 'function') {
    throw new Error('A valid Baileys socket is required to send a Community announcement.');
  }
  if (typeof jid !== 'string' || !/^[0-9-]{8,96}@g\.us$/.test(jid)) {
    throw new Error('A valid Community announcement group JID is required.');
  }
  const hasImage = Buffer.isBuffer(image) && image.length > 0;
  const hasAudio = Buffer.isBuffer(audio) && audio.length > 0;
  if (!validCaption(text) || (!hasImage && !hasAudio && text.trim() === '') || (hasAudio && (hasImage || text.trim() !== ''))) {
    throw new Error('A Community announcement requires text, an image with optional caption, or one standalone voice note.');
  }

  // `isCommunityAnnounce` is the field exposed by the installed Baileys 7.0.0-rc14
  // GroupMetadata type. Do not send through an ordinary Community child group.
  const metadata = await sock.groupMetadata(jid);
  if (metadata?.isCommunityAnnounce !== true) {
    throw new Error('The destination is not the native announcement group of a WhatsApp Community.');
  }

  const shouldUseExperimentalMode = disableReplies === true && experimentalRepliesFlagEnabled();
  if (!shouldUseExperimentalMode) {
    await onBeforeSend?.();
    const sent = await sock.sendMessage(jid, hasAudio
      ? { audio, mimetype: 'audio/ogg; codecs=opus', ptt: true }
      : hasImage
        ? { image, caption: text.trim() === '' ? undefined : text.trim() }
        : { text: text.trim() });
    const messageId = typeof sent?.key?.id === 'string' ? sent.key.id : '';
    if (messageId === '') throw new Error('Baileys did not return the announcement message identifier.');

    const result = {
      messageId,
      mode: 'normal',
      hasMessageSecret: hasMessageSecret(sent?.message),
      repliesProbablyDisabled: false,
    };
    safeDebug(logger, { jid, messageId: result.messageId, mode: result.mode, hasMessageSecret: result.hasMessageSecret });
    return result;
  }

  const userJid = typeof sock.user?.id === 'string' && sock.user.id !== '' ? sock.user.id : '';
  if (userJid === '') throw new Error('The Baileys socket has no authenticated user JID.');
  if ((hasImage || hasAudio) && typeof sock.waUploadToServer !== 'function') {
    throw new Error('The Baileys socket does not expose its media upload function.');
  }

  // `generateWAMessageFromContent` only wraps the supplied protobuf. For an
  // image, let Baileys prepare and upload valid media first, then remove only
  // its generated reporting secret before relaying the otherwise untouched
  // media payload. For text, build the compact protobuf directly.
  const content = hasAudio
    ? await generateWAMessageContent(
      { audio, mimetype: 'audio/ogg; codecs=opus', ptt: true },
      { upload: sock.waUploadToServer, logger },
    )
    : hasImage
      ? await generateWAMessageContent(
        { image, caption: text.trim() === '' ? undefined : text.trim() },
        { upload: sock.waUploadToServer, logger },
      )
      : proto.Message.fromObject({ conversation: text.trim(), messageContextInfo: {} });
  if (content.messageContextInfo) content.messageContextInfo.messageSecret = null;
  const generated = generateWAMessageFromContent(jid, content, { userJid });
  const messageId = typeof generated?.key?.id === 'string' ? generated.key.id : '';
  if (messageId === '') throw new Error('Baileys could not generate the announcement message identifier.');

  await onBeforeSend?.(messageId);
  await sock.relayMessage(jid, generated.message, {
    messageId,
    useCachedGroupMetadata: false,
  });

  const result = {
    messageId,
    mode: 'experimental',
    hasMessageSecret: hasMessageSecret(generated.message),
    // This reports only the experimental payload shape, never an enforcement
    // guarantee from WhatsApp clients or the service.
    repliesProbablyDisabled: !hasMessageSecret(generated.message),
  };
  safeDebug(logger, { jid, messageId: result.messageId, mode: result.mode, hasMessageSecret: result.hasMessageSecret });
  return result;
};
