// Managed upload paths and media loading for campaign messages, voice notes and automations (moved verbatim from server.mjs).
import { lookup } from 'node:dns/promises';
import { readFile } from 'node:fs/promises';
import https from 'node:https';
import { BlockList, isIP } from 'node:net';
import { extname, isAbsolute, relative, resolve, sep } from 'node:path';
import { MAX_AUTOMATION_MEDIA_BYTES, MAX_BROADCAST_MESSAGE_LENGTH, MAX_MESSAGE_IMAGE_BYTES, MAX_VOICE_NOTE_BYTES, applicationStorageDirectory, campaignMessageUploadDirectory, campaignVoiceNoteUploadDirectory, connectorStorageDirectory } from './config.mjs';

const isPathInsideDirectory = (directory, target) => {
  const relativePath = relative(directory, resolve(target));
  return relativePath !== '' && relativePath !== '..' && !relativePath.startsWith(`..${sep}`) && !isAbsolute(relativePath);
};
// O PHP e o conector montam o mesmo volume em diretórios diferentes. Converta
// apenas caminhos que estejam dentro da raiz de storage declarada pelo app;
// qualquer caminho externo continua sendo rejeitado pela validação abaixo.
const translateSharedStoragePath = (value) => {
  const target = resolve(value);
  if (applicationStorageDirectory !== connectorStorageDirectory
    && (target === applicationStorageDirectory || isPathInsideDirectory(applicationStorageDirectory, target))) {
    return resolve(connectorStorageDirectory, relative(applicationStorageDirectory, target));
  }
  return target;
};
export const managedUploadPath = (directory, value, errorMessage) => {
  const target = translateSharedStoragePath(value);
  const managedDirectory = resolve(connectorStorageDirectory, 'app', 'managed-media', relative(connectorStorageDirectory, directory));
  const isManagedUpload = isPathInsideDirectory(connectorStorageDirectory, directory)
    && isPathInsideDirectory(managedDirectory, target);
  if (!isPathInsideDirectory(directory, target) && !isManagedUpload) {
    const error = new Error(errorMessage);
    error.statusCode = 422;
    throw error;
  }
  return target;
};
export const normalizeCampaignMessageImagePath = (value) => {
  if (value === undefined || value === null || value === '') return null;
  if (typeof value !== 'string') {
    const error = new Error('Campaign message image must be a file path.');
    error.statusCode = 422;
    throw error;
  }
  const imagePath = managedUploadPath(
    campaignMessageUploadDirectory,
    value,
    'Campaign message image must be inside the managed upload directory.',
  );
  if (!['.jpg', '.jpeg', '.png', '.webp'].includes(extname(imagePath).toLowerCase())) {
    const error = new Error('Campaign message image type is not supported.');
    error.statusCode = 422;
    throw error;
  }
  return imagePath;
};
export const normalizeCampaignVoiceNotePath = (value) => {
  if (value === undefined || value === null || value === '') return null;
  if (typeof value !== 'string') {
    const error = new Error('Campaign voice note must be a file path.');
    error.statusCode = 422;
    throw error;
  }
  const audioPath = managedUploadPath(
    campaignVoiceNoteUploadDirectory,
    value,
    'Campaign voice note must be inside the managed upload directory.',
  );
  if (extname(audioPath).toLowerCase() !== '.ogg') {
    const error = new Error('Campaign voice note must be a processed OGG/Opus file.');
    error.statusCode = 422;
    throw error;
  }
  return audioPath;
};
export const sanitizeCampaignMessage = (message, imagePath, errorMessage) => {
  if (typeof message !== 'string' || message.length > MAX_BROADCAST_MESSAGE_LENGTH || /[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u.test(message) || (message.trim() === '' && imagePath === null)) {
    const error = new Error(errorMessage);
    error.statusCode = 422;
    throw error;
  }
  return message.trim();
};
export const readCampaignMessageImage = async (imagePath) => {
  if (imagePath === null) return null;
  const image = await readFile(imagePath);
  if (image.length === 0 || image.length > MAX_MESSAGE_IMAGE_BYTES) {
    const error = new Error('Invalid campaign message image.');
    error.statusCode = 422;
    throw error;
  }
  return image;
};
export const readCampaignVoiceNote = async (audioPath) => {
  if (audioPath === null) return null;
  const audio = await readFile(audioPath);
  if (audio.length < 4 || audio.length > MAX_VOICE_NOTE_BYTES
      || audio.subarray(0, 4).toString('ascii') !== 'OggS' || !audio.includes(Buffer.from('OpusHead'))) {
    const error = new Error('Invalid campaign voice note.');
    error.statusCode = 422;
    throw error;
  }
  return audio;
};
const automationMediaExtensions = {
  image: new Set(['.jpg', '.jpeg', '.png', '.webp']),
  video: new Set(['.mp4']),
  audio: new Set(['.mp3', '.ogg', '.m4a', '.wav']),
  document: new Set(['.pdf', '.doc', '.docx', '.xls', '.xlsx', '.csv', '.txt', '.zip']),
};
const automationMediaMime = {
  '.jpg': 'image/jpeg', '.jpeg': 'image/jpeg', '.png': 'image/png', '.webp': 'image/webp',
  '.mp4': 'video/mp4', '.mp3': 'audio/mpeg', '.ogg': 'audio/ogg', '.m4a': 'audio/mp4', '.wav': 'audio/wav',
  '.pdf': 'application/pdf', '.doc': 'application/msword', '.docx': 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
  '.xls': 'application/vnd.ms-excel', '.xlsx': 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
  '.csv': 'text/csv', '.txt': 'text/plain', '.zip': 'application/zip',
};
const privateAddressBlockList = (() => {
  const list = new BlockList();
  for (const [prefix, mask] of [
    ['0.0.0.0', 8], ['10.0.0.0', 8], ['100.64.0.0', 10], ['127.0.0.0', 8],
    ['169.254.0.0', 16], ['172.16.0.0', 12], ['192.0.0.0', 24], ['192.0.2.0', 24],
    ['192.168.0.0', 16], ['198.18.0.0', 15], ['198.51.100.0', 24], ['203.0.113.0', 24],
    ['224.0.0.0', 4], ['240.0.0.0', 4],
  ]) list.addSubnet(prefix, mask, 'ipv4');
  for (const [prefix, mask] of [
    ['::', 128], ['::1', 128], ['64:ff9b::', 96], ['100::', 64], ['2001::', 32],
    ['2001:2::', 48], ['2001:db8::', 32], ['2002::', 16], ['fc00::', 7], ['fe80::', 10], ['ff00::', 8],
  ]) list.addSubnet(prefix, mask, 'ipv6');
  return list;
})();
const unwrapIpv4MappedIpv6 = (address) => {
  const dotted = /^::ffff:(\d{1,3}(?:\.\d{1,3}){3})$/i.exec(address);
  if (dotted && isIP(dotted[1]) === 4) return dotted[1];
  try {
    const canonical = new URL(`http://[${address}]/`).hostname.slice(1, -1);
    const hexMatch = /^::ffff:([0-9a-f]{1,4}):([0-9a-f]{1,4})$/i.exec(canonical);
    if (hexMatch) {
      const hi = Number.parseInt(hexMatch[1], 16);
      const lo = Number.parseInt(hexMatch[2], 16);
      return `${(hi >> 8) & 0xff}.${hi & 0xff}.${(lo >> 8) & 0xff}.${lo & 0xff}`;
    }
  } catch {
    // Non-bracketable input is handled below.
  }
  return null;
};
export const isPrivateMediaAddress = (address) => {
  const clean = String(address ?? '').split('%')[0].trim();
  const family = isIP(clean);
  if (family === 4) return privateAddressBlockList.check(clean, 'ipv4');
  if (family === 6) {
    const mapped = unwrapIpv4MappedIpv6(clean);
    if (mapped !== null) return privateAddressBlockList.check(mapped, 'ipv4');
    return privateAddressBlockList.check(clean, 'ipv6');
  }
  return true;
};
const isRasterImageMagicValid = (buffer) => (
  buffer.length >= 12 && (
    (buffer[0] === 0xff && buffer[1] === 0xd8 && buffer[2] === 0xff)
    || (buffer[0] === 0x89 && buffer[1] === 0x50 && buffer[2] === 0x4e && buffer[3] === 0x47)
    || (buffer.subarray(0, 4).toString('ascii') === 'RIFF' && buffer.subarray(8, 12).toString('ascii') === 'WEBP')
  )
);
export const fetchBoundedPublicHttps = async (remoteUrl, maxBytes, { allowedHostSuffixes = null } = {}) => {
  const remote = remoteUrl instanceof URL ? remoteUrl : new URL(String(remoteUrl));
  const hostname = remote.hostname.replace(/^\[|\]$/g, '').replace(/\.$/, '').toLowerCase();
  if (remote.protocol !== 'https:' || remote.username || remote.password || (remote.port !== '' && remote.port !== '443')
    || hostname === '' || ['localhost', 'localhost.localdomain'].includes(hostname) || hostname.endsWith('.local')) {
    const error = new Error('Remote media host is not allowed.'); error.statusCode = 422; throw error;
  }
  if (Array.isArray(allowedHostSuffixes) && !allowedHostSuffixes.some((suffix) => hostname === suffix.replace(/^\./, '') || hostname.endsWith(suffix))) {
    const error = new Error('Remote media host is not allowed.'); error.statusCode = 422; throw error;
  }
  const addresses = isIP(hostname) ? [{ address: hostname, family: isIP(hostname) }] : await lookup(hostname, { all: true, verbatim: true });
  if (addresses.length === 0 || addresses.some(({ address }) => isPrivateMediaAddress(address))) {
    const error = new Error('Remote media resolved to a private address.'); error.statusCode = 422; throw error;
  }
  const pinned = addresses[0];
  return new Promise((resolvePromise, rejectPromise) => {
    const req = https.request({
      protocol: 'https:',
      hostname: remote.hostname,
      port: 443,
      path: `${remote.pathname || '/'}${remote.search || ''}`,
      method: 'GET',
      servername: isIP(hostname) ? undefined : hostname,
      headers: { 'Accept-Encoding': 'identity', 'User-Agent': 'Grupizo-WhatsApp-Connector/1.0' },
      timeout: 15_000,
      lookup: (_host, opts, callback) => {
        if (opts && opts.all) callback(null, [{ address: pinned.address, family: pinned.family }]);
        else callback(null, pinned.address, pinned.family);
      },
    }, (res) => {
      const status = res.statusCode ?? 0;
      const declaredLength = Number.parseInt(String(res.headers['content-length'] ?? '0'), 10);
      if (status < 200 || status >= 300 || (declaredLength > 0 && declaredLength > maxBytes)) {
        res.resume();
        const error = new Error('Remote media could not be loaded.'); error.statusCode = 422;
        rejectPromise(error);
        return;
      }
      const chunks = [];
      let total = 0;
      res.on('data', (chunk) => {
        total += chunk.length;
        if (total > maxBytes) {
          req.destroy();
          const error = new Error('Remote media exceeded size limit.'); error.statusCode = 422;
          rejectPromise(error);
          return;
        }
        chunks.push(chunk);
      });
      res.on('end', () => {
        const contentType = String(res.headers['content-type'] ?? '').split(';')[0].trim().toLowerCase();
        resolvePromise({ buffer: Buffer.concat(chunks, total), contentType });
      });
      res.on('error', rejectPromise);
    });
    req.on('timeout', () => req.destroy(new Error('Remote media timed out.')));
    req.on('error', rejectPromise);
    req.end();
  });
};
const readAutomationMedia = async (value, messageType) => {
  if (typeof value !== 'string' || value.trim() === '' || !automationMediaExtensions[messageType]) {
    const error = new Error('Invalid automation media.'); error.statusCode = 422; throw error;
  }
  const media = value.trim();
  let extension = extname(media).toLowerCase();
  let buffer;
  let responseType = '';
  if (/^https:\/\//i.test(media)) {
    const remote = new URL(media);
    extension = extname(remote.pathname).toLowerCase();
    if (!automationMediaExtensions[messageType].has(extension)) {
      const error = new Error('Automation media type or size is not supported.'); error.statusCode = 422; throw error;
    }
    const fetched = await fetchBoundedPublicHttps(remote, MAX_AUTOMATION_MEDIA_BYTES);
    buffer = fetched.buffer;
    responseType = fetched.contentType;
  } else {
    const mediaPath = managedUploadPath(
      campaignMessageUploadDirectory,
      media,
      'Automation media must be inside the managed upload directory.',
    );
    buffer = await readFile(mediaPath);
  }
  if (!automationMediaExtensions[messageType].has(extension) || buffer.length === 0 || buffer.length > MAX_AUTOMATION_MEDIA_BYTES) {
    const error = new Error('Automation media type or size is not supported.'); error.statusCode = 422; throw error;
  }
  if (messageType === 'image' && !isRasterImageMagicValid(buffer)) {
    const error = new Error('Automation image content is invalid.'); error.statusCode = 422; throw error;
  }
  return { buffer, mimetype: responseType || automationMediaMime[extension] || 'application/octet-stream' };
};
export const automationMessageContent = async ({ messageType = 'text', message = '', media = null, filename = null }) => {
  const type = typeof messageType === 'string' ? messageType : 'text';
  const caption = typeof message === 'string' ? message.trim() : '';
  if (caption.length > MAX_BROADCAST_MESSAGE_LENGTH || /[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u.test(caption)) {
    const error = new Error('Invalid WhatsApp message.'); error.statusCode = 422; throw error;
  }
  if (type === 'text') {
    if (caption === '') { const error = new Error('A text message is required.'); error.statusCode = 422; throw error; }
    return { content: { text: caption }, type, media: null };
  }
  const loaded = await readAutomationMedia(media, type);
  const content = type === 'image' ? { image: loaded.buffer, caption: caption || undefined }
    : type === 'video' ? { video: loaded.buffer, caption: caption || undefined, mimetype: loaded.mimetype }
      : type === 'audio' ? { audio: loaded.buffer, mimetype: loaded.mimetype, ptt: false }
        : type === 'document' ? { document: loaded.buffer, mimetype: loaded.mimetype, fileName: typeof filename === 'string' && filename.trim() !== '' ? filename.trim().slice(0, 180) : 'arquivo', caption: caption || undefined }
          : null;
  if (content === null) { const error = new Error('Unsupported WhatsApp message type.'); error.statusCode = 422; throw error; }
  return { content, type, media: loaded };
};
