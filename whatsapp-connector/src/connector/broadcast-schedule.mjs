// Scheduled broadcasts: persistence, dispatch, rescheduling, edits and cancellation (moved verbatim from server.mjs).
import { createHash, createHmac, randomUUID } from 'node:crypto';
import { platform } from 'node:os';
import { mkdir, open, readFile, rename } from 'node:fs/promises';
import { pendingBroadcastTargetIds, recoverInterruptedTargetResults, settleAmbiguousTargetResults } from '../services/whatsapp/broadcast-delivery-policy.mjs';
import { broadcastOperationIdentity, previousBroadcastOperation } from '../services/whatsapp/broadcast-operation-identity.mjs';
import { broadcastContentRevision, hasBroadcastContentEdit, validateBroadcastContentEdit } from '../services/whatsapp/broadcast-content-revision.mjs';
import { normalizeBroadcastRoutes } from '../services/whatsapp/broadcast-routing.mjs';
import { scheduledDispatchAllowed } from '../infrastructure/scheduled-dispatch-guard.mjs';
import { BROADCAST_MAX_ATTEMPTS, BROADCAST_RETRY_DELAYS_MS, MAX_TIMER_DELAY_MS, broadcastCallbackToken, broadcastCallbackUrl, broadcastStorageDirectory, dispatchGuardUrl, scheduledBroadcastsPath } from './config.mjs';
import { logger, scheduledBroadcastMutations, scheduledBroadcastTimers, scheduledBroadcasts } from './state.mjs';
import { connectedSession } from './sessions.mjs';
import { validateBroadcast } from './broadcast-validation.mjs';
import { broadcastErrorMessage, sendCommunityBroadcast } from './broadcast-send.mjs';

let scheduledBroadcastPersistPromise = Promise.resolve(); // serializes writes of this module's file
const clearScheduledBroadcastTimer = (jobId) => {
  const timer = scheduledBroadcastTimers.get(jobId);
  if (timer) clearTimeout(timer);
  scheduledBroadcastTimers.delete(jobId);
};
const persistScheduledBroadcasts = () => {
  // Serialize snapshots: concurrent HTTP requests and per-target checkpoints
  // must never rename an older snapshot over a newer one.
  scheduledBroadcastPersistPromise = scheduledBroadcastPersistPromise.catch(() => {}).then(async () => {
    await mkdir(broadcastStorageDirectory, { recursive: true });
    const payload = JSON.stringify([...scheduledBroadcasts.values()], null, 2);
    const temporaryPath = `${scheduledBroadcastsPath}.${process.pid}.${randomUUID()}.tmp`;
    const handle = await open(temporaryPath, 'w', 0o600);
    try {
      await handle.writeFile(payload, 'utf8');
      await handle.sync();
    } finally {
      await handle.close();
    }
    await rename(temporaryPath, scheduledBroadcastsPath);
    if (platform() !== 'win32') {
      const directory = await open(broadcastStorageDirectory, 'r');
      try { await directory.sync(); } finally { await directory.close(); }
    }
  });
  return scheduledBroadcastPersistPromise;
};
export const dispatchAllowed = async (kind, job) => {
  if (dispatchGuardUrl === '') return true;
  if (broadcastCallbackToken === '') {
    logger.error({ jobId: job.id }, 'Scheduled dispatch guard token is missing; failing closed');
    return false;
  }
  const allowed = await scheduledDispatchAllowed({ url: dispatchGuardUrl, token: broadcastCallbackToken,
    kind, connectionId: job.connectionId, jobId: job.id, operationId: job.operationId ?? null });
  if (!allowed) logger.warn({ jobId: job.id }, 'Scheduled dispatch guard withheld permission; holding job');
  return allowed;
};
export const broadcastCallbackPayload = (job) => ({
  connectionId: job.connectionId,
  job: {
    id: job.id,
    dispatchGuardEnabled: dispatchGuardUrl !== '',
    operationId: job.operationId ?? null,
    status: job.status,
    scheduledAt: job.scheduledAt,
    revision: Number(job.revision ?? 0),
    messageSha256: createHash('sha256').update(String(job.message ?? '')).digest('hex'),
    contentRevision: broadcastContentRevision(job),
    mediaSha256: job.mediaSha256 ?? null,
    communityIds: job.communityIds,
    routes: job.routes ?? [],
    lastEditOperationId: job.lastEditOperationId ?? null,
    lastRescheduleOperationId: job.lastRescheduleOperationId ?? null,
    nextAttemptAt: job.nextAttemptAt ?? null,
    attempts: Number(job.attempts ?? 0),
    maxAttempts: Number(job.maxAttempts ?? BROADCAST_MAX_ATTEMPTS),
    lastError: typeof job.lastError === 'string' ? job.lastError : null,
    completedAt: job.completedAt ?? null,
    results: Array.isArray(job.results) ? job.results : [],
  },
});
const notifyBroadcastStatus = async (job) => {
  if (broadcastCallbackUrl === '' || broadcastCallbackToken === '') return false;
  try {
    const body = JSON.stringify(broadcastCallbackPayload(job));
    const signature = createHmac('sha256', broadcastCallbackToken).update(body).digest('hex');
    const response = await fetch(broadcastCallbackUrl, {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        'X-Grupizo-Signature': signature,
      },
      body,
      signal: AbortSignal.timeout(8_000),
    });
    if (!response.ok) {
      logger.warn({ jobId: job.id, statusCode: response.status }, 'Unable to synchronize campaign broadcast status');
    }
    return response.ok;
  } catch (error) {
    logger.warn({ err: error, jobId: job.id }, 'Unable to synchronize campaign broadcast status');
    return false;
  }
};
const persistAndNotifyBroadcast = async (job) => {
  await persistScheduledBroadcasts();
  // Terminal records are retained as idempotency tombstones. A delayed retry
  // must return the original job, never enqueue a second WhatsApp send.
  return notifyBroadcastStatus(job);
};
const replayBroadcastOperation = async (existing) => {
  // A prior response may have been lost after the in-memory reservation.
  await persistScheduledBroadcasts();
  if (existing.status === 'scheduled') scheduleStoredBroadcast(existing);
  return { jobId: existing.id, scheduledAt: existing.scheduledAt, targetCount: existing.communityIds.length,
    status: existing.status, results: existing.results ?? [] };
};
const setTerminalBroadcastStatus = (job) => {
  const results = Array.isArray(job.results) ? job.results : [];
  const confirmed = results.filter((entry) => entry?.status === 'confirmed').length;
  const unconfirmed = results.filter((entry) => entry?.status === 'unconfirmed').length;
  if (confirmed === results.length && confirmed > 0) return 'completed';
  if (confirmed > 0) return 'partially_sent';
  if (unconfirmed > 0) return 'unconfirmed';
  return 'failed';
};
const finalizeUnresolvedBroadcastResults = (job, error) => {
  const resultsByCommunity = new Map(
    (Array.isArray(job.results) ? job.results : [])
      .filter((entry) => entry && typeof entry.communityId === 'string')
      .map((entry) => [entry.communityId, entry]),
  );
  for (const communityId of job.communityIds) {
    const result = resultsByCommunity.get(communityId);
    if (!result || result.status === 'retrying') {
      resultsByCommunity.set(communityId, {
        communityId,
        destinationId: result?.destinationId ?? null,
        messageId: result?.messageId ?? null,
        status: 'failed',
        error,
      });
    }
  }
  job.results = job.communityIds.map((communityId) => resultsByCommunity.get(communityId));
};
const dispatchScheduledBroadcast = async (jobId) => {
  clearScheduledBroadcastTimer(jobId);
  const job = scheduledBroadcasts.get(jobId);
  if (!job || !['scheduled', 'retrying'].includes(job.status)) return;
  const scheduledAtAtDispatch = job.scheduledAt;
  const revisionAtDispatch = Number(job.revision ?? 0);
  if (!(await dispatchAllowed('broadcast', job))) {
    if (!['scheduled', 'retrying'].includes(job.status)) return;
    if (job.scheduledAt !== scheduledAtAtDispatch || Number(job.revision ?? 0) !== revisionAtDispatch) {
      scheduleStoredBroadcast(job);
      return;
    }
    job.nextAttemptAt = new Date(Date.now() + 10_000).toISOString();
    job.updatedAt = new Date().toISOString();
    await persistScheduledBroadcasts();
    scheduleStoredBroadcast(job);
    return;
  }
  if (!['scheduled', 'retrying'].includes(job.status)) return;
  // Content verification can await disk I/O before revision is changed. The
  // mutator always rearms the timer after persistence (or restored failure).
  if (scheduledBroadcastMutations.has(jobId)) return;
  // A PATCH may have moved this same job while the dispatch guard was pending.
  // Never send from the timer belonging to its previous schedule.
  if (job.scheduledAt !== scheduledAtAtDispatch || Number(job.revision ?? 0) !== revisionAtDispatch) {
    scheduleStoredBroadcast(job);
    return;
  }
  job.status = 'sending';
  job.nextAttemptAt = null;
  job.attempts = Number(job.attempts ?? 0) + 1;
  job.updatedAt = new Date().toISOString();
  await persistAndNotifyBroadcast(job);
  try {
    const result = await sendCommunityBroadcast(
      job.connectionId,
      { communityIds: job.communityIds, routes: job.routes, message: job.message, imagePath: job.imagePath, audioPath: job.audioPath, disableReplies: job.disableReplies === true, poll: job.poll ?? null, mediaSha256: job.mediaSha256 ?? null },
      Array.isArray(job.results) ? job.results : [],
      async (results) => {
        job.results = results;
        job.updatedAt = new Date().toISOString();
        await persistScheduledBroadcasts();
      },
    );
    job.results = result.results;
    const needsRetry = result.results.some((entry) => entry.status === 'retrying');
    if (needsRetry && job.attempts < Number(job.maxAttempts ?? BROADCAST_MAX_ATTEMPTS)) {
      const delayIndex = Math.min(job.attempts - 1, BROADCAST_RETRY_DELAYS_MS.length - 1);
      job.status = 'retrying';
      job.nextAttemptAt = new Date(Date.now() + BROADCAST_RETRY_DELAYS_MS[delayIndex]).toISOString();
      job.lastError = 'A conexão do WhatsApp ficou indisponível. O Grupizo tentará novamente.';
    } else {
      if (needsRetry) finalizeUnresolvedBroadcastResults(job, 'O WhatsApp permaneceu indisponível após novas tentativas.');
      job.status = setTerminalBroadcastStatus(job);
      job.completedAt = new Date().toISOString();
    }
  } catch (error) {
    logger.warn({ err: error, jobId }, 'Unable to execute scheduled campaign broadcast');
    // A persistence or callback failure can happen after the provider call.
    // Never turn an in-flight target back into a retryable target.
    job.results = settleAmbiguousTargetResults(job.results,
      'A confirmação do WhatsApp ficou indisponível.');
    const pending = pendingBroadcastTargetIds(job.communityIds, job.results);
    if (pending.length > 0 && job.attempts < Number(job.maxAttempts ?? BROADCAST_MAX_ATTEMPTS)) {
      const delayIndex = Math.min(job.attempts - 1, BROADCAST_RETRY_DELAYS_MS.length - 1);
      job.status = 'retrying';
      job.nextAttemptAt = new Date(Date.now() + BROADCAST_RETRY_DELAYS_MS[delayIndex]).toISOString();
      job.lastError = 'O WhatsApp não estava disponível. O Grupizo tentará novamente.';
    } else {
      job.lastError = broadcastErrorMessage(error, 'Não foi possível iniciar o envio pelo WhatsApp.');
      finalizeUnresolvedBroadcastResults(job, job.lastError);
      job.status = setTerminalBroadcastStatus(job);
      job.completedAt = new Date().toISOString();
    }
  }
  job.updatedAt = new Date().toISOString();
  await persistAndNotifyBroadcast(job);
  if (job.status === 'retrying') scheduleStoredBroadcast(job);
};
const scheduleStoredBroadcast = (job) => {
  if (!job || !['scheduled', 'retrying'].includes(job.status)) return;
  clearScheduledBroadcastTimer(job.id);
  const dueAt = Date.parse(job.nextAttemptAt ?? job.scheduledAt);
  if (!Number.isFinite(dueAt)) {
    job.status = 'failed';
    job.completedAt = new Date().toISOString();
    return;
  }
  const delay = Math.max(0, dueAt - Date.now());
  const nextDelay = Math.min(delay, MAX_TIMER_DELAY_MS);
  const timer = setTimeout(() => {
    if (delay > MAX_TIMER_DELAY_MS) {
      scheduleStoredBroadcast(job);
      return;
    }
    dispatchScheduledBroadcast(job.id).catch((error) => logger.warn({ err: error, jobId: job.id }, 'Scheduled broadcast execution failed'));
  }, nextDelay);
  scheduledBroadcastTimers.set(job.id, timer);
};
export const scheduleCommunityBroadcast = async (connectionId, payload) => {
  const { communityIds, message, imagePath, audioPath, disableReplies, poll, routes: rawRoutes } = validateBroadcast(payload);
  const mediaSha256 = payload.mediaSha256 ?? null;
  if (mediaSha256 !== null && (!/^[a-f0-9]{64}$/.test(mediaSha256) || (imagePath ?? audioPath) === null)) {
    const error = new Error('Invalid broadcast media hash.'); error.statusCode = 422; throw error;
  }
  const routes = normalizeBroadcastRoutes(communityIds, rawRoutes, connectionId);
  const identity = broadcastOperationIdentity(connectionId, 'scheduled', payload, { communityIds, routes, message, imagePath, audioPath, disableReplies, poll });
  const previous = previousBroadcastOperation(scheduledBroadcasts.values(), identity, connectionId);
  if (previous) return replayBroadcastOperation(previous);
  if (mediaSha256 !== null && createHash('sha256').update(await readFile(imagePath ?? audioPath)).digest('hex') !== mediaSha256) {
    const error = new Error('Approved broadcast media changed.'); error.statusCode = 409; throw error;
  }
  for (const routeConnectionId of new Set(routes.map((route) => route.connectionId))) connectedSession(routeConnectionId);
  const scheduledAt = typeof payload.scheduledAt === 'string' ? Date.parse(payload.scheduledAt) : Number.NaN;
  if (!Number.isFinite(scheduledAt) || scheduledAt < Date.now() + 5_000 || scheduledAt > Date.now() + 366 * 24 * 60 * 60 * 1_000) {
    const error = new Error('Invalid broadcast schedule.');
    error.statusCode = 422;
    throw error;
  }
  const job = {
    id: randomUUID(),
    ...identity,
    mediaSha256,
    connectionId,
    communityIds,
    routes,
    message,
    imagePath,
    audioPath,
    disableReplies,
    poll,
    scheduledAt: new Date(scheduledAt).toISOString(),
    status: 'scheduled',
    attempts: 0,
    maxAttempts: BROADCAST_MAX_ATTEMPTS,
    results: [],
    createdAt: new Date().toISOString(),
    updatedAt: new Date().toISOString(),
  };
  scheduledBroadcasts.set(job.id, job);
  await persistAndNotifyBroadcast(job);
  scheduleStoredBroadcast(job);
  return { jobId: job.id, scheduledAt: job.scheduledAt, targetCount: job.communityIds.length };
};
export const parseRescheduledAt = (value, errorMessage) => {
  const scheduledAt = typeof value === 'string' ? Date.parse(value) : Number.NaN;
  if (!Number.isFinite(scheduledAt) || scheduledAt < Date.now() + 5_000 || scheduledAt > Date.now() + 366 * 24 * 60 * 60 * 1_000) {
    const error = new Error(errorMessage);
    error.statusCode = 422;
    throw error;
  }
  return scheduledAt;
};
const scheduledBroadcastForConnection = (connectionId, jobId) => {
  const job = scheduledBroadcasts.get(jobId);
  if (!job || job.connectionId !== connectionId) {
    const error = new Error('Broadcast job not found.');
    error.statusCode = 404;
    throw error;
  }
  if (job.status !== 'scheduled') {
    const error = new Error('Broadcast job can no longer be changed.');
    error.statusCode = 409;
    throw error;
  }
  return job;
};
export const rescheduleFingerprint = (scheduledAt, expectedScheduledAt, operationId) => {
  if (operationId !== null && (!/^mcp-reschedule-[0-9a-f]{48}$/.test(operationId)
    || typeof expectedScheduledAt !== 'string' || !Number.isFinite(Date.parse(expectedScheduledAt)))) {
    const error = new Error('Invalid conditional reschedule identity.'); error.statusCode = 422; throw error;
  }
  return createHash('sha256').update(JSON.stringify({ scheduledAt: new Date(scheduledAt).toISOString(),
    expectedScheduledAt: expectedScheduledAt === null ? null : new Date(expectedScheduledAt).toISOString() })).digest('hex');
};
export const rescheduleCommunityBroadcast = async (connectionId, jobId, scheduledAtValue, expectedScheduledAt = null, operationId = null) => {
  const job = scheduledBroadcastForConnection(connectionId, jobId);
  if (scheduledBroadcastMutations.has(jobId)) {
    const error = new Error('Broadcast job has another change in progress.'); error.statusCode = 409; throw error;
  }
  const scheduledAt = parseRescheduledAt(scheduledAtValue, 'Invalid broadcast schedule.');
  const fingerprint = rescheduleFingerprint(scheduledAt, expectedScheduledAt, operationId);
  if (operationId !== null && job.lastRescheduleOperationId === operationId) {
    if (job.lastRescheduleFingerprint !== fingerprint) {
      const error = new Error('Reschedule operation parameters changed.'); error.statusCode = 409; throw error;
    }
    return { ...broadcastCallbackPayload(job).job, jobId: job.id };
  }
  if (expectedScheduledAt !== null && (typeof expectedScheduledAt !== 'string'
    || !Number.isFinite(Date.parse(expectedScheduledAt))
    || Date.parse(expectedScheduledAt) !== Date.parse(job.scheduledAt))) {
    const error = new Error('Broadcast schedule changed; fetch the job before retrying.');
    error.statusCode = 409;
    throw error;
  }
  scheduledBroadcastMutations.add(jobId);
  const original = { ...job };
  try {
    clearScheduledBroadcastTimer(job.id);
    job.scheduledAt = new Date(scheduledAt).toISOString();
    job.revision = Number(job.revision ?? 0) + 1;
    job.nextAttemptAt = null;
    job.updatedAt = new Date().toISOString();
    job.lastRescheduleOperationId = operationId;
    job.lastRescheduleFingerprint = fingerprint;
    await persistScheduledBroadcasts();
    scheduleStoredBroadcast(job);
    return { jobId: job.id, scheduledAt: job.scheduledAt, targetCount: job.communityIds.length, lastRescheduleOperationId: operationId };
  } catch (error) {
    scheduledBroadcasts.set(jobId, original);
    scheduleStoredBroadcast(original);
    throw error;
  } finally {
    scheduledBroadcastMutations.delete(jobId);
  }
};
export const editScheduledBroadcast = async (connectionId, jobId, payload) => {
  const job = scheduledBroadcasts.get(jobId);
  if (!job || job.connectionId !== connectionId) {
    const error = new Error('Broadcast job not found.'); error.statusCode = 404; throw error;
  }
  if (scheduledBroadcastMutations.has(jobId)) {
    const error = new Error('Broadcast job has another change in progress.'); error.statusCode = 409; throw error;
  }
  const operationId = typeof payload.editOperationId === 'string' ? payload.editOperationId : '';
  if (!/^mcp-schedule-edit-[0-9a-f]{48}$/.test(operationId)) {
    const error = new Error('Invalid edit operation.'); error.statusCode = 422; throw error;
  }
  const contentRequested = hasBroadcastContentEdit(payload);
  const content = contentRequested ? validateBroadcastContentEdit(payload) : null;
  if (!contentRequested && (job.poll != null || job.imagePath != null || job.audioPath != null)) {
    const error = new Error('Editing media and polls is not supported.'); error.statusCode = 422; throw error;
  }
  const routingRequested = payload.communityIds !== undefined || payload.routes !== undefined;
  if ((routingRequested || contentRequested) && (dispatchGuardUrl === '' || broadcastCallbackToken === '')) {
    const error = new Error('Changing senders or recipients requires the persistent dispatch guard.');
    error.statusCode = 503; throw error;
  }
  if (routingRequested && (!Array.isArray(payload.communityIds) || !Array.isArray(payload.routes))) {
    const error = new Error('Recipients and sender routes must be edited together.'); error.statusCode = 422; throw error;
  }
  const normalized = validateBroadcast({ communityIds: routingRequested ? payload.communityIds : job.communityIds,
    routes: routingRequested ? payload.routes : job.routes,
    message: payload.message, imagePath: contentRequested ? content.imagePath : job.imagePath,
    audioPath: contentRequested ? content.audioPath : job.audioPath,
    disableReplies: payload.disableReplies, poll: contentRequested ? content.poll : job.poll });
  const nextRoutes = normalizeBroadcastRoutes(normalized.communityIds, normalized.routes, connectionId);
  if (routingRequested && nextRoutes.some((route) => route.strictSender !== true)) {
    const error = new Error('Edited senders must be explicit and cannot fall back to the previous connection.');
    error.statusCode = 422; throw error;
  }
  const scheduledAt = parseRescheduledAt(payload.scheduledAt, 'Invalid broadcast schedule.');
  const nextAt = new Date(scheduledAt).toISOString();
  const fingerprint = createHash('sha256').update(JSON.stringify({ message: normalized.message,
    disableReplies: normalized.disableReplies, scheduledAt: nextAt,
    ...(contentRequested ? { contentRevision: broadcastContentRevision({ ...normalized,
      mediaSha256: content.mediaSha256 }), expectedContentRevision: payload.expectedContentRevision } : {}),
    ...(routingRequested ? { communityIds: normalized.communityIds, routes: nextRoutes } : {}) })).digest('hex');
  if (job.lastEditOperationId === operationId) {
    if (job.lastEditFingerprint !== fingerprint) {
      const error = new Error('Edit operation parameters changed.'); error.statusCode = 409; throw error;
    }
    return broadcastCallbackPayload(job).job;
  }
  for (const routeConnectionId of new Set(nextRoutes.map((route) => route.connectionId))) connectedSession(routeConnectionId);
  if (job.status !== 'scheduled' || !Number.isSafeInteger(payload.expectedRevision)
    || payload.expectedRevision !== Number(job.revision ?? 0) || scheduledBroadcastMutations.has(jobId)
    || (contentRequested && payload.expectedContentRevision !== broadcastContentRevision(job))) {
    const error = new Error('Broadcast job changed or already started.'); error.statusCode = 409; throw error;
  }
  scheduledBroadcastMutations.add(jobId);
  const original = { ...job };
  try {
    clearScheduledBroadcastTimer(job.id);
    if (contentRequested) {
      const path = normalized.imagePath ?? normalized.audioPath;
      if (path !== null) {
        const bytes = await readFile(path);
        if (createHash('sha256').update(bytes).digest('hex') !== content.mediaSha256) {
          const error = new Error('Approved media content changed.'); error.statusCode = 409; throw error;
        }
      }
      job.imagePath = normalized.imagePath;
      job.audioPath = normalized.audioPath;
      job.poll = normalized.poll;
      job.mediaSha256 = content.mediaSha256;
    }
    job.message = normalized.message;
    job.disableReplies = normalized.disableReplies;
    if (routingRequested) {
      job.communityIds = normalized.communityIds;
      job.routes = nextRoutes;
    }
    job.scheduledAt = nextAt;
    job.nextAttemptAt = null;
    job.revision = Number(job.revision ?? 0) + 1;
    job.lastEditOperationId = operationId;
    job.lastEditFingerprint = fingerprint;
    job.updatedAt = new Date().toISOString();
    await persistScheduledBroadcasts();
    scheduleStoredBroadcast(job);
    return broadcastCallbackPayload(job).job;
  } catch (error) {
    // The durable intent remains active in PHP. Restore the in-memory view and
    // let the dispatch guard hold either snapshot until reconciliation.
    scheduledBroadcasts.set(jobId, original);
    scheduleStoredBroadcast(original);
    throw error;
  } finally {
    scheduledBroadcastMutations.delete(jobId);
  }
};
export const cancelCommunityBroadcast = async (connectionId, jobId) => {
  const job = scheduledBroadcasts.get(jobId);
  if (!job || job.connectionId !== connectionId) {
    const error = new Error('Broadcast job not found.');
    error.statusCode = 404;
    throw error;
  }
  if (job.status === 'cancelled') return { jobId: job.id, cancelled: true };
  if (scheduledBroadcastMutations.has(jobId)) {
    const error = new Error('Broadcast job has another change in progress.'); error.statusCode = 409; throw error;
  }
  if (job.status !== 'scheduled') {
    const error = new Error('Broadcast job can no longer be changed.');
    error.statusCode = 409;
    throw error;
  }
  scheduledBroadcastMutations.add(jobId);
  const original = { ...job };
  try {
    clearScheduledBroadcastTimer(job.id);
    job.status = 'cancelled';
    job.completedAt = new Date().toISOString();
    job.updatedAt = job.completedAt;
    await persistScheduledBroadcasts();
    return { jobId: job.id, cancelled: true };
  } catch (error) {
    scheduledBroadcasts.set(jobId, original);
    scheduleStoredBroadcast(original);
    throw error;
  } finally {
    scheduledBroadcastMutations.delete(jobId);
  }
};
export const queueCommunityBroadcast = async (connectionId, payload) => {
  const { communityIds, message, imagePath, audioPath, disableReplies, poll, routes: rawRoutes } = validateBroadcast(payload);
  const mediaSha256 = payload.mediaSha256 ?? null;
  if (mediaSha256 !== null && (!/^[a-f0-9]{64}$/.test(mediaSha256) || (imagePath ?? audioPath) === null)) {
    const error = new Error('Invalid broadcast media hash.'); error.statusCode = 422; throw error;
  }
  const routes = normalizeBroadcastRoutes(communityIds, rawRoutes, connectionId);
  const identity = broadcastOperationIdentity(connectionId, 'queue', payload, { communityIds, routes, message, imagePath, audioPath, disableReplies, poll });
  const previous = previousBroadcastOperation(scheduledBroadcasts.values(), identity, connectionId);
  if (previous) return replayBroadcastOperation(previous);
  if (mediaSha256 !== null && createHash('sha256').update(await readFile(imagePath ?? audioPath)).digest('hex') !== mediaSha256) {
    const error = new Error('Approved broadcast media changed.'); error.statusCode = 409; throw error;
  }
  for (const routeConnectionId of new Set(routes.map((route) => route.connectionId))) connectedSession(routeConnectionId);
  const now = new Date().toISOString();
  // Reserve a small hand-off window so PHP can persist the connector job id before it starts.
  const queuedFor = new Date(Date.now() + 1_000).toISOString();
  const job = {
    id: randomUUID(),
    ...identity,
    mediaSha256,
    connectionId,
    communityIds,
    routes,
    message,
    imagePath,
    audioPath,
    disableReplies,
    poll,
    scheduledAt: queuedFor,
    status: 'scheduled',
    attempts: 0,
    maxAttempts: BROADCAST_MAX_ATTEMPTS,
    results: [],
    createdAt: now,
    updatedAt: now,
  };
  scheduledBroadcasts.set(job.id, job);
  await persistAndNotifyBroadcast(job);
  scheduleStoredBroadcast(job);
  return { jobId: job.id, scheduledAt: job.scheduledAt, targetCount: job.communityIds.length };
};
export const restoreScheduledBroadcasts = async () => {
  try {
    const raw = await readFile(scheduledBroadcastsPath, 'utf8');
    const stored = JSON.parse(raw);
    if (!Array.isArray(stored)) return;
    for (const job of stored) {
      if (!job || typeof job.id !== 'string' || typeof job.connectionId !== 'string' || typeof job.scheduledAt !== 'string' || !Array.isArray(job.communityIds) || typeof job.message !== 'string') continue;
      if (Array.isArray(job.results) && job.results.some((entry) => entry?.status === 'sent')) {
        // Jobs created before server acknowledgements existed cannot be represented as delivered safely.
        job.results = job.results.map((entry) => entry?.status === 'sent'
          ? { ...entry, status: 'unconfirmed', error: 'Envio registrado pela versão anterior sem confirmação do servidor do WhatsApp.' }
          : entry);
        job.status = setTerminalBroadcastStatus(job);
        job.lastError = 'Este job foi criado antes da confirmação do WhatsApp ser implementada.';
        job.completedAt = job.completedAt ?? new Date().toISOString();
      }
      if (job.status === 'sending') {
        // A process crash after a message is queued makes its delivery ambiguous. Never retry it automatically.
        job.status = 'unconfirmed';
        job.lastError = 'O conector foi reiniciado durante o envio; a confirmação do WhatsApp ficou indisponível.';
        job.completedAt = new Date().toISOString();
        job.results = recoverInterruptedTargetResults(job.communityIds, job.results, job.lastError);
      } else if (Array.isArray(job.results) && job.results.some((entry) => entry?.status === 'in_flight')) {
        const reason = 'O conector foi reiniciado durante uma tentativa de envio; o resultado é incerto.';
        job.results = job.results.map((entry) => entry?.status === 'in_flight'
          ? { ...entry, status: 'unconfirmed', error: reason } : entry);
        if (job.status === 'retrying' && pendingBroadcastTargetIds(job.communityIds, job.results).length === 0) {
          job.status = setTerminalBroadcastStatus(job);
          job.completedAt = new Date().toISOString();
        }
      }
      job.attempts = Math.max(0, Number(job.attempts ?? 0));
      job.maxAttempts = Math.max(1, Math.min(BROADCAST_MAX_ATTEMPTS, Number(job.maxAttempts ?? BROADCAST_MAX_ATTEMPTS)));
      job.results = Array.isArray(job.results) ? job.results : [];
      scheduledBroadcasts.set(job.id, job);
      scheduleStoredBroadcast(job);
      if (job.status !== 'cancelled') await notifyBroadcastStatus(job);
    }
    await persistScheduledBroadcasts();
  } catch (error) {
    if (error?.code !== 'ENOENT') logger.warn({ err: error }, 'Unable to restore scheduled campaign broadcasts');
  }
};
