import { createHash } from 'node:crypto';
import { basename } from 'node:path';

// Descriptor only: status must not read/upload media or call WhatsApp.
export const broadcastContentRevision = (job) => createHash('sha256').update(JSON.stringify({
  message: String(job.message ?? ''),
  // PHP and Node mount the same private files at different absolute roots.
  // The media directory is fixed by kind and the managed basename is unique.
  imagePath: job.imagePath == null ? null : basename(job.imagePath),
  audioPath: job.audioPath == null ? null : basename(job.audioPath),
  disableReplies: job.disableReplies === true,
  poll: job.poll == null ? null : {
    question: job.poll.question,
    options: job.poll.options,
    selectableCount: job.poll.selectableCount,
  },
  mediaSha256: job.mediaSha256 ?? null,
})).digest('hex');

export const hasBroadcastContentEdit = (payload) => Object.hasOwn(payload, 'content');

export const validateBroadcastContentEdit = (payload) => {
  const value = payload.content;
  if (!value || typeof value !== 'object' || Array.isArray(value)
      || Object.keys(value).some(key => !['imagePath', 'audioPath', 'poll', 'mediaSha256'].includes(key))
      || !['imagePath', 'audioPath', 'poll', 'mediaSha256'].every(key => Object.hasOwn(value, key))
      || !/^[a-f0-9]{64}$/.test(payload.expectedContentRevision ?? '')
      || (value.imagePath !== null && typeof value.imagePath !== 'string')
      || (value.audioPath !== null && typeof value.audioPath !== 'string')
      || ((value.imagePath !== null || value.audioPath !== null)
        ? !/^[a-f0-9]{64}$/.test(value.mediaSha256 ?? '') : value.mediaSha256 !== null)) {
    const error = new Error('Invalid complete content edit or expected content revision.');
    error.statusCode = 422;
    throw error;
  }
  return value;
};
