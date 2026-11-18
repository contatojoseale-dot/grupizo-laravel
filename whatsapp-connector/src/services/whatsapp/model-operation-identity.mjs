import { createHash } from 'node:crypto';

export const modelOperationIdentity = (connectionId, payload, normalized) => {
  const operationId = payload.operationId ?? null;
  if (operationId === null) return { operationId: null, operationHash: null };
  if (typeof operationId !== 'string' || !/^[A-Za-z0-9:._-]{8,128}$/.test(operationId)
      || (normalized.picturePath !== null && !/^[a-f0-9]{64}$/.test(payload.pictureSha256 ?? ''))) {
    const error = new Error('Invalid model operation identity or approved picture hash.');
    error.statusCode = 422; throw error;
  }
  const immediate = payload.scheduledAt === 'immediate';
  const date = Date.parse(payload.scheduledAt);
  if (!immediate && !Number.isFinite(date)) {
    const error = new Error('Invalid model schedule.'); error.statusCode = 422; throw error;
  }
  return { operationId, operationHash: createHash('sha256').update(JSON.stringify({
    connectionId, targets: normalized.targets, communityDescription: normalized.communityDescription,
    picturePath: normalized.picturePath, pictureSha256: normalized.picturePath === null ? null : payload.pictureSha256,
    scheduledAt: immediate ? 'immediate' : new Date(date).toISOString(),
  })).digest('hex') };
};
