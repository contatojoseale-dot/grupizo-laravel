// Scheduled community model updates (moved verbatim from server.mjs).
import { createHash, createHmac, randomUUID } from 'node:crypto';
import { platform } from 'node:os';
import { mkdir, open, readFile, rename } from 'node:fs/promises';
import { previousBroadcastOperation } from '../services/whatsapp/broadcast-operation-identity.mjs';
import { modelOperationIdentity } from '../services/whatsapp/model-operation-identity.mjs';
import { modelOperationKey, scheduledModelSteps, restoredModelState } from '../services/whatsapp/scheduled-model-steps.mjs';
import { BROADCAST_MAX_ATTEMPTS, BROADCAST_SEND_DELAY_MS, MAX_BROADCAST_RECIPIENTS, MAX_GROUP_PICTURE_BYTES, MAX_TIMER_DELAY_MS, broadcastCallbackToken, broadcastCallbackUrl, broadcastStorageDirectory, campaignCommunityUploadDirectory, dispatchGuardUrl, scheduledModelUpdatesPath } from './config.mjs';
import { groupProvisionLedger, logger, scheduledModelUpdateMutations, scheduledModelUpdateTimers, scheduledModelUpdates, sessions } from './state.mjs';
import { isValidCommunityId } from './util.mjs';
import { managedUploadPath } from './media.mjs';
import { connectedSession } from './sessions.mjs';
import { broadcastPause } from './broadcast-validation.mjs';
import { broadcastErrorMessage } from './broadcast-send.mjs';
import { dispatchAllowed, parseRescheduledAt, rescheduleFingerprint } from './broadcast-schedule.mjs';
import { applyManagedPhoto } from './communities.mjs';

const validateScheduledModelUpdate = ({ targets, communityDescription, picturePath }) => {
  if (!Array.isArray(targets) || targets.length === 0 || targets.length > MAX_BROADCAST_RECIPIENTS) {
    const error = new Error('Invalid Community model update targets.');
    error.statusCode = 422;
    throw error;
  }
  const uniqueIds = new Set();
  for (const target of targets) {
    const communityId = typeof target?.communityId === 'string' ? target.communityId : '';
    const communityName = typeof target?.communityName === 'string' ? target.communityName.trim() : '';
    if (!isValidCommunityId(communityId) || uniqueIds.has(communityId) || communityName.length < 2 || communityName.length > 120 || /[\p{C}]/u.test(communityName)) {
      const error = new Error('Invalid Community model update targets.');
      error.statusCode = 422;
      throw error;
    }
    uniqueIds.add(communityId);
  }
  if (typeof communityDescription !== 'string' || communityDescription.length > 1_000 || /[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u.test(communityDescription)) {
    const error = new Error('Invalid Community model description.');
    error.statusCode = 422;
    throw error;
  }
  const managedPicturePath = picturePath
    ? managedUploadPath(campaignCommunityUploadDirectory, picturePath, 'Invalid Community model picture path.')
    : null;
  return { targets, communityDescription, picturePath: managedPicturePath };
};
const clearScheduledModelUpdateTimer = (jobId) => {
  const timer = scheduledModelUpdateTimers.get(jobId);
  if (timer) clearTimeout(timer);
  scheduledModelUpdateTimers.delete(jobId);
};
let scheduledModelUpdatePersistPromise = Promise.resolve();
const persistScheduledModelUpdates = () => {
  scheduledModelUpdatePersistPromise = scheduledModelUpdatePersistPromise.catch(() => {}).then(async () => {
    await mkdir(broadcastStorageDirectory, { recursive: true });
    const payload = JSON.stringify([...scheduledModelUpdates.values()], null, 2);
    const temporaryPath = `${scheduledModelUpdatesPath}.${process.pid}.${randomUUID()}.tmp`;
    const handle = await open(temporaryPath, 'w', 0o600);
    try { await handle.writeFile(payload, 'utf8'); await handle.sync(); } finally { await handle.close(); }
    await rename(temporaryPath, scheduledModelUpdatesPath);
    if (platform() !== 'win32') {
      const directory = await open(broadcastStorageDirectory, 'r');
      try { await directory.sync(); } finally { await directory.close(); }
    }
  });
  return scheduledModelUpdatePersistPromise;
};
export const modelUpdateCallbackPayload = (job) => ({
  kind: 'community_template_update',
  connectionId: job.connectionId,
  job: {
    id: job.id,
    operationId: job.operationId ?? null,
    operationHash: job.operationHash ?? null,
    dispatchGuardEnabled: dispatchGuardUrl !== '',
    status: job.status,
    scheduledAt: job.scheduledAt,
    lastRescheduleOperationId: job.lastRescheduleOperationId ?? null,
    nextAttemptAt: job.nextAttemptAt ?? null,
    attempts: Number(job.attempts ?? 0),
    maxAttempts: Number(job.maxAttempts ?? BROADCAST_MAX_ATTEMPTS),
    lastError: typeof job.lastError === 'string' ? job.lastError : null,
    completedAt: job.completedAt ?? null,
    results: Array.isArray(job.results) ? job.results : [],
  },
});
const notifyModelUpdateStatus = async (job) => {
  if (broadcastCallbackUrl === '' || broadcastCallbackToken === '') return false;
  try {
    const body = JSON.stringify(modelUpdateCallbackPayload(job));
    const signature = createHmac('sha256', broadcastCallbackToken).update(body).digest('hex');
    const response = await fetch(broadcastCallbackUrl, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'X-Grupizo-Signature': signature },
      body,
      signal: AbortSignal.timeout(8_000),
    });
    if (!response.ok) logger.warn({ jobId: job.id, statusCode: response.status }, 'Unable to synchronize scheduled Community model update');
    return response.ok;
  } catch (error) {
    logger.warn({ err: error, jobId: job.id }, 'Unable to synchronize scheduled Community model update');
    return false;
  }
};
const persistAndNotifyModelUpdate = async (job) => {
  await persistScheduledModelUpdates();
  const synchronized = await notifyModelUpdateStatus(job);
  // Keep terminal history in the database, but remove the executable local job after
  // acknowledgement so it cannot be revived by a connector restart.
  if (synchronized && !job.operationId && ['completed', 'partially_completed', 'failed'].includes(job.status)) {
    clearScheduledModelUpdateTimer(job.id);
    scheduledModelUpdates.delete(job.id);
    await persistScheduledModelUpdates();
  }
  return synchronized;
};
const executeScheduledModelUpdate = async (job) => {
  const session = connectedSession(job.connectionId);
  const previous = new Map(
    (Array.isArray(job.results) ? job.results : [])
      .filter((entry) => entry && typeof entry.communityId === 'string')
      .map((entry) => [entry.communityId, entry]),
  );
  const pendingTargets = job.targets.filter((target) => {
    const result = previous.get(target.communityId);
    return !result || result.status === 'retrying';
  });

  for (let index = 0; index < pendingTargets.length; index += 1) {
    const target = pendingTargets[index];
    try {
      const payload = { groupId: target.communityId, groupName: target.communityName,
        description: job.communityDescription, picturePath: job.picturePath,
        pictureSha256: job.pictureSha256 ?? null };
      const updated = await groupProvisionLedger.execute(job.connectionId,
        modelOperationKey(job.id, target.communityId), 'model', payload,
        scheduledModelSteps(session.socket, payload, (id, path, hash) =>
          applyManagedPhoto(session, id, path, campaignCommunityUploadDirectory, hash)),
        () => dispatchAllowed('model_update', job));
      previous.set(target.communityId, {
        communityId: target.communityId,
        status: updated.status === 'completed' ? 'confirmed' : 'unconfirmed',
        steps: updated.steps,
      });
    } catch (error) {
      logger.warn({ err: error, jobId: job.id, communityId: target.communityId }, 'Unable to apply scheduled Community model update');
      previous.set(target.communityId, {
        communityId: target.communityId,
        status: 'unconfirmed',
        error: broadcastErrorMessage(error, 'O WhatsApp não confirmou esta alteração de Comunidade.'),
      });
    }
    job.results = job.targets.map((entry) => previous.get(entry.communityId)).filter(Boolean);
    await persistScheduledModelUpdates();
    if (index < pendingTargets.length - 1) await broadcastPause(BROADCAST_SEND_DELAY_MS);
  }
  return job.targets.map((target) => previous.get(target.communityId)).filter(Boolean);
};
const scheduledModelUpdateTerminalStatus = (job) => {
  const results = Array.isArray(job.results) ? job.results : [];
  const confirmed = results.filter((result) => result?.status === 'confirmed').length;
  if (results.length !== job.targets.length || results.some(result => result?.status === 'unconfirmed')) return 'unconfirmed';
  if (confirmed === results.length && confirmed > 0) return 'completed';
  if (confirmed > 0) return 'partially_completed';
  return 'failed';
};
// Evidence-only recovery. No provider mutation, executor, retry or timer is called here.
export const reconcileScheduledModelUpdate = async (job) => {
  if (job.status !== 'unconfirmed') return;
  const session = sessions.get(job.connectionId);
  if (!session?.socket || session.status !== 'connected') return;
  const previous = new Map((job.results ?? []).map(entry => [entry.communityId, entry]));
  for (const target of job.targets) {
    const key = modelOperationKey(job.id, target.communityId);
    const existing = groupProvisionLedger.get(job.connectionId, key);
    if (!existing) continue; // Legacy crash without step evidence remains explicitly uncertain.
    const metadata = await session.socket.groupMetadata(target.communityId);
    const receipt = await groupProvisionLedger.reconcile(job.connectionId, key, metadata);
    previous.set(target.communityId, { communityId: target.communityId,
      status: receipt.status === 'completed' ? 'confirmed' : 'unconfirmed', steps: receipt.steps });
  }
  job.results = job.targets.map(target => previous.get(target.communityId)).filter(Boolean);
  const status = scheduledModelUpdateTerminalStatus(job);
  if (status === 'completed') { job.status = status; job.completedAt = new Date().toISOString(); }
  job.updatedAt = new Date().toISOString();
  await persistScheduledModelUpdates();
};
const dispatchScheduledModelUpdate = async (jobId, expectedDueAt = null) => {
  const job = scheduledModelUpdates.get(jobId);
  if (!job || !['scheduled', 'retrying'].includes(job.status)) return;
  const dueAt = job.nextAttemptAt ?? job.scheduledAt;
  if (expectedDueAt !== null && expectedDueAt !== Date.parse(dueAt)) return;
  if (scheduledModelUpdateMutations.has(jobId)) return;
  clearScheduledModelUpdateTimer(jobId);
  if (!(await dispatchAllowed('model_update', job))) {
    if (!['scheduled', 'retrying'].includes(job.status)) return;
    job.nextAttemptAt = new Date(Date.now() + 10_000).toISOString();
    job.updatedAt = new Date().toISOString();
    await persistScheduledModelUpdates();
    scheduleStoredModelUpdate(job);
    return;
  }
  if (!['scheduled', 'retrying'].includes(job.status) || scheduledModelUpdateMutations.has(jobId)
    || (job.nextAttemptAt ?? job.scheduledAt) !== dueAt) return;
  job.status = 'sending';
  job.nextAttemptAt = null;
  job.attempts = Number(job.attempts ?? 0) + 1;
  job.updatedAt = new Date().toISOString();
  await persistAndNotifyModelUpdate(job);
  try {
    job.results = await executeScheduledModelUpdate(job);
    job.status = scheduledModelUpdateTerminalStatus(job);
    job.completedAt = job.status === 'unconfirmed' ? null : new Date().toISOString();
    if (job.status === 'unconfirmed') job.lastError = 'Etapas não confirmadas: reconciliação necessária, sem retry automático.';
  } catch (error) {
    logger.warn({ err: error, jobId }, 'Unable to execute scheduled Community model update');
    job.status = 'unconfirmed';
    job.nextAttemptAt = null;
    job.lastError = 'O resultado da atualização precisa de reconciliação; não haverá repetição automática.';
  }
  job.updatedAt = new Date().toISOString();
  await persistAndNotifyModelUpdate(job);
  if (job.status === 'retrying') scheduleStoredModelUpdate(job);
};
const scheduleStoredModelUpdate = (job) => {
  if (!job || !['scheduled', 'retrying'].includes(job.status)) return;
  clearScheduledModelUpdateTimer(job.id);
  const dueAt = Date.parse(job.nextAttemptAt ?? job.scheduledAt);
  if (!Number.isFinite(dueAt)) {
    job.status = 'failed';
    job.completedAt = new Date().toISOString();
    return;
  }
  const delay = Math.max(0, dueAt - Date.now());
  const timer = setTimeout(() => {
    if (delay > MAX_TIMER_DELAY_MS) {
      scheduleStoredModelUpdate(job);
      return;
    }
    dispatchScheduledModelUpdate(job.id, dueAt).catch((error) => logger.warn({ err: error, jobId: job.id }, 'Scheduled Community model update failed'));
  }, Math.min(delay, MAX_TIMER_DELAY_MS));
  scheduledModelUpdateTimers.set(job.id, timer);
};
export const scheduleCommunityModelUpdate = async (connectionId, payload) => {
  const validated = (() => {
    try {
      return validateScheduledModelUpdate(payload);
    } catch (error) {
      if (error?.statusCode === 422) error.code = 'MODEL_REJECTED_BEFORE_RESERVATION';
      throw error;
    }
  })();
  const { targets, communityDescription, picturePath } = validated;
  const identity = modelOperationIdentity(connectionId, payload, { targets, communityDescription, picturePath });
  const replay = async (job) => {
    // Persist the existing reservation if the first response failed while
    // storing it. Never create a new identity or perform a WhatsApp operation.
    await persistScheduledModelUpdates();
    return { ...modelUpdateCallbackPayload(job).job, jobId: job.id, targetCount: job.targets.length };
  };
  const previous = previousBroadcastOperation(scheduledModelUpdates.values(), identity, connectionId);
  if (previous) return replay(previous);
  connectedSession(connectionId);
  let pictureSha256 = null;
  if (picturePath) {
    const bytes = await readFile(managedUploadPath(campaignCommunityUploadDirectory, picturePath, 'Invalid picture path.'));
    if (!bytes.length || bytes.length > MAX_GROUP_PICTURE_BYTES) throw new Error('Invalid model picture content.');
    pictureSha256 = createHash('sha256').update(bytes).digest('hex');
    if (identity.operationId !== null && pictureSha256 !== payload.pictureSha256) {
      const error = new Error('Approved model picture changed.'); error.statusCode = 409; throw error;
    }
  }
  const scheduledAt = payload.scheduledAt === 'immediate' && identity.operationId !== null
    ? Date.now() + 10_000 : (typeof payload.scheduledAt === 'string' ? Date.parse(payload.scheduledAt) : Number.NaN);
  if (!Number.isFinite(scheduledAt) || scheduledAt < Date.now() + 5_000 || scheduledAt > Date.now() + 366 * 24 * 60 * 60 * 1_000) {
    const error = new Error('Invalid Community model update schedule.');
    error.statusCode = 422;
    throw error;
  }
  const now = new Date().toISOString();
  // A concurrent request may have reserved this identity during file I/O.
  const concurrent = previousBroadcastOperation(scheduledModelUpdates.values(), identity, connectionId);
  if (concurrent) return replay(concurrent);
  const job = {
    id: randomUUID(),
    ...identity,
    connectionId,
    targets,
    communityDescription,
    pictureSha256,
    picturePath,
    scheduledAt: new Date(scheduledAt).toISOString(),
    status: 'scheduled',
    attempts: 0,
    maxAttempts: BROADCAST_MAX_ATTEMPTS,
    results: [],
    createdAt: now,
    updatedAt: now,
  };
  scheduledModelUpdates.set(job.id, job);
  await persistAndNotifyModelUpdate(job);
  scheduleStoredModelUpdate(job);
  return { jobId: job.id, scheduledAt: job.scheduledAt, targetCount: job.targets.length };
};
const scheduledModelUpdateForConnection = (connectionId, jobId) => {
  const job = scheduledModelUpdates.get(jobId);
  if (!job || job.connectionId !== connectionId) {
    const error = new Error('Community model update not found.');
    error.statusCode = 404;
    throw error;
  }
  if (job.status !== 'scheduled') {
    const error = new Error('Community model update can no longer be changed.');
    error.statusCode = 409;
    throw error;
  }
  return job;
};
export const rescheduleCommunityModelUpdate = async (connectionId, jobId, scheduledAtValue, expectedScheduledAt = null, operationId = null) => {
  const job = scheduledModelUpdateForConnection(connectionId, jobId);
  const scheduledAt = parseRescheduledAt(scheduledAtValue, 'Invalid Community model update schedule.');
  const fingerprint = rescheduleFingerprint(scheduledAt, expectedScheduledAt, operationId);
  if (scheduledModelUpdateMutations.has(jobId)) {
    const error = new Error('Model job has another change in progress.'); error.statusCode = 409; throw error;
  }
  if (operationId !== null && job.lastRescheduleOperationId === operationId) {
    if (job.lastRescheduleFingerprint !== fingerprint) {
      const error = new Error('Reschedule operation parameters changed.'); error.statusCode = 409; throw error;
    }
    return { ...modelUpdateCallbackPayload(job).job, jobId: job.id };
  }
  if (expectedScheduledAt !== null && Date.parse(expectedScheduledAt) !== Date.parse(job.scheduledAt)) {
    const error = new Error('Model schedule changed.'); error.statusCode = 409; throw error;
  }
  scheduledModelUpdateMutations.add(jobId);
  const original = { ...job };
  try {
    clearScheduledModelUpdateTimer(job.id);
    job.scheduledAt = new Date(scheduledAt).toISOString();
    job.nextAttemptAt = null;
    job.lastRescheduleOperationId = operationId;
    job.lastRescheduleFingerprint = fingerprint;
    job.updatedAt = new Date().toISOString();
    await persistScheduledModelUpdates();
    scheduleStoredModelUpdate(job);
    return { jobId: job.id, scheduledAt: job.scheduledAt, targetCount: job.targets.length, lastRescheduleOperationId: operationId };
  } catch (error) {
    scheduledModelUpdates.set(jobId, original); scheduleStoredModelUpdate(original); throw error;
  } finally { scheduledModelUpdateMutations.delete(jobId); }
};
export const cancelCommunityModelUpdate = async (connectionId, jobId) => {
  const job = scheduledModelUpdates.get(jobId);
  if (!job || job.connectionId !== connectionId) {
    const error = new Error('Community model update not found.');
    error.statusCode = 404;
    throw error;
  }
  if (job.status === 'cancelled') return { jobId: job.id, cancelled: true };
  if (scheduledModelUpdateMutations.has(jobId)) {
    const error = new Error('Model job has another change in progress.'); error.statusCode = 409; throw error;
  }
  if (!['scheduled', 'retrying'].includes(job.status)) {
    const error = new Error('Community model update can no longer be changed.');
    error.statusCode = 409;
    throw error;
  }
  clearScheduledModelUpdateTimer(job.id);
  job.status = 'cancelled';
  job.completedAt = new Date().toISOString();
  job.updatedAt = job.completedAt;
  await persistScheduledModelUpdates();
  return { jobId: job.id, cancelled: true };
};
export const restoreScheduledModelUpdates = async () => {
  try {
    const raw = await readFile(scheduledModelUpdatesPath, 'utf8');
    const stored = JSON.parse(raw);
    if (!Array.isArray(stored)) return;
    let prunedTerminalJobs = false;
    for (const job of stored) {
      if (!job || typeof job.id !== 'string' || typeof job.connectionId !== 'string' || typeof job.scheduledAt !== 'string') continue;
      try {
        validateScheduledModelUpdate(job);
      } catch {
        continue;
      }
      job.attempts = Math.max(0, Number(job.attempts ?? 0));
      job.maxAttempts = Math.max(1, Math.min(BROADCAST_MAX_ATTEMPTS, Number(job.maxAttempts ?? BROADCAST_MAX_ATTEMPTS)));
      job.results = Array.isArray(job.results) ? job.results : [];
      Object.assign(job, restoredModelState(job));
      if (['completed', 'partially_completed', 'failed'].includes(job.status)) {
        const synchronized = await notifyModelUpdateStatus(job);
        if (synchronized && !job.operationId) {
          prunedTerminalJobs = true;
          continue;
        }
      }
      scheduledModelUpdates.set(job.id, job);
      scheduleStoredModelUpdate(job);
      if (job.status !== 'cancelled') await notifyModelUpdateStatus(job);
    }
    if (prunedTerminalJobs) await persistScheduledModelUpdates();
  } catch (error) {
    if (error?.code !== 'ENOENT') logger.warn({ err: error }, 'Unable to restore scheduled Community model updates');
  }
};
