import { createHash, randomUUID } from 'node:crypto';
import { mkdir, readFile, readdir, rename, rm, writeFile } from 'node:fs/promises';
import { resolve } from 'node:path';

const MAX_PROFILE_PICTURE_BYTES = 5 * 1024 * 1024;
const ALLOWED_CONNECTION_ID = /^[A-Za-z0-9_-]{1,64}$/;

const imageExtension = (bytes) => {
  if (bytes.length >= 3 && bytes[0] === 0xff && bytes[1] === 0xd8 && bytes[2] === 0xff) return 'jpg';
  if (bytes.length >= 8 && bytes.subarray(0, 8).equals(Buffer.from([0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a]))) return 'png';
  if (bytes.length >= 12 && bytes.subarray(0, 4).toString('ascii') === 'RIFF' && bytes.subarray(8, 12).toString('ascii') === 'WEBP') return 'webp';
  return null;
};

const matchingFiles = async (directory, connectionId) => {
  const entries = await readdir(directory).catch(() => []);
  const expression = new RegExp(`^${connectionId}-[a-f0-9]{16}\\.(?:jpg|png|webp)$`);
  return entries.filter((entry) => expression.test(entry));
};

/**
 * Mantém no máximo uma foto por conexão. A nova versão é gravada e
 * renomeada antes da exclusão da anterior para evitar avatar quebrado.
 */
export const storeProfilePicture = async ({ directory, connectionId, bytes }) => {
  if (!ALLOWED_CONNECTION_ID.test(connectionId)) throw new Error('Invalid profile picture connection id.');
  if (!Buffer.isBuffer(bytes) || bytes.length < 1 || bytes.length > MAX_PROFILE_PICTURE_BYTES) {
    throw new Error('Invalid profile picture size.');
  }
  const extension = imageExtension(bytes);
  if (!extension) throw new Error('Unsupported profile picture type.');

  await mkdir(directory, { recursive: true });
  const digest = createHash('sha256').update(bytes).digest('hex');
  const filename = `${connectionId}-${digest.slice(0, 16)}.${extension}`;
  const destination = resolve(directory, filename);
  const previousFiles = await matchingFiles(directory, connectionId);

  if (!previousFiles.includes(filename)) {
    const temporary = resolve(directory, `.${filename}.${randomUUID()}.tmp`);
    try {
      await writeFile(temporary, bytes, { flag: 'wx', mode: 0o660 });
      await rename(temporary, destination);
    } finally {
      await rm(temporary, { force: true }).catch(() => undefined);
    }
  } else {
    const current = await readFile(destination).catch(() => null);
    if (!Buffer.isBuffer(current) || !createHash('sha256').update(current).digest('hex').startsWith(digest.slice(0, 16))) {
      await writeFile(destination, bytes, { mode: 0o660 });
    }
  }

  await Promise.all(previousFiles
    .filter((entry) => entry !== filename)
    .map((entry) => rm(resolve(directory, entry), { force: true }).catch(() => undefined)));

  return { filename, version: digest.slice(0, 16), changed: !previousFiles.includes(filename) };
};

export const removeProfilePicture = async ({ directory, connectionId }) => {
  if (!ALLOWED_CONNECTION_ID.test(connectionId)) return;
  const files = await matchingFiles(directory, connectionId);
  await Promise.all(files.map((entry) => rm(resolve(directory, entry), { force: true }).catch(() => undefined)));
};
