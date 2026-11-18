import { createHash } from 'node:crypto';

export const broadcastOperationIdentity = (connectionId, mode, payload, normalized) => {
  const operationId = payload.operationId ?? null;
  if (operationId !== null && (typeof operationId !== 'string' || !/^[A-Za-z0-9:._-]{8,128}$/.test(operationId))) {
    const error = new Error('Invalid broadcast operation id.');
    error.statusCode = 422;
    throw error;
  }
  return {
    operationId,
    operationHash: operationId === null ? null : createHash('sha256').update(JSON.stringify({
      connectionId, mode, communityIds: normalized.communityIds, routes: normalized.routes,
      message: normalized.message, imagePath: normalized.imagePath, audioPath: normalized.audioPath,
      disableReplies: normalized.disableReplies, poll: normalized.poll,
      ...(payload.mediaSha256 == null ? {} : { mediaSha256: payload.mediaSha256 }),
      scheduledAt: mode === 'scheduled' ? payload.scheduledAt : null,
    })).digest('hex'),
  };
};

export const previousBroadcastOperation = (jobs, identity, connectionId) => {
  if (identity.operationId === null) return null;
  const existing = [...jobs].find((job) => job.connectionId === connectionId && job.operationId === identity.operationId);
  if (!existing) return null;
  if (existing.operationHash !== identity.operationHash) {
    const error = new Error('Broadcast operation id was already used with different parameters.');
    error.statusCode = 409;
    throw error;
  }
  return existing;
};
