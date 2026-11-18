import { sanitizeLogText } from './safe-logger.mjs';

const PRIORITY = { high: 0, medium: 1, low: 2 };

const statusCodeFromError = (error) => {
  const candidates = [
    error?.statusCode,
    error?.output?.statusCode,
    error?.response?.status,
    error?.data?.status,
  ];
  return candidates.find((value) => Number.isInteger(Number(value))) ?? null;
};

export const isWhatsAppRateLimitError = (error) => {
  if (Number(statusCodeFromError(error)) === 429) return true;
  const message = String(error?.message ?? error ?? '').toLowerCase();
  return message.includes('rate-overlimit')
    || message.includes('rate limit')
    || message.includes('too many requests')
    || /(^|\D)429(\D|$)/.test(message);
};

export const normalizeWhatsAppOperationError = (error) => {
  if (isWhatsAppRateLimitError(error)) {
    const normalized = new Error('O WhatsApp limitou temporariamente esta consulta. Tente novamente em instantes.');
    normalized.code = 'WHATSAPP_RATE_LIMIT';
    normalized.statusCode = 429;
    normalized.retryable = true;
    normalized.cause = error;
    return normalized;
  }
  const statusCode = Number(statusCodeFromError(error));
  if (statusCode === 401 || statusCode === 403 || statusCode === 404 || statusCode === 410) {
    const normalized = new Error('Este destino não está mais acessível nesta conexão do WhatsApp.');
    normalized.code = 'WHATSAPP_DESTINATION_INACCESSIBLE';
    normalized.statusCode = 409;
    normalized.retryable = false;
    normalized.cause = error;
    return normalized;
  }
  if (statusCode === 408 || statusCode === 502 || statusCode === 503 || statusCode === 504) {
    const normalized = new Error('O WhatsApp está temporariamente indisponível para esta operação.');
    normalized.code = 'WHATSAPP_TEMPORARILY_UNAVAILABLE';
    normalized.statusCode = 503;
    normalized.retryable = true;
    normalized.cause = error;
    return normalized;
  }
  return error;
};

const publicError = (error) => {
  const statusCode = Number.isInteger(error?.statusCode) ? error.statusCode : 500;
  const code = typeof error?.code === 'string' ? error.code : 'WHATSAPP_OPERATION_FAILED';
  return {
    code,
    message: statusCode >= 500 && code === 'WHATSAPP_OPERATION_FAILED'
      ? 'Não foi possível concluir a operação no WhatsApp.'
      : sanitizeLogText(error?.message || 'Não foi possível concluir a operação no WhatsApp.'),
    retryable: error?.retryable === true,
    statusCode,
    retryAfterMs: Number.isInteger(error?.retryAfterMs) ? error.retryAfterMs : null,
  };
};

const freshMetrics = () => ({
  processed: 0,
  failed: 0,
  rateLimits: 0,
  retries: 0,
  totalQueueWaitMs: 0,
  maximumQueueWaitMs: 0,
  lastRateLimitAt: null,
  lastSuccessAt: null,
  lastError: null,
  recentErrors: [],
  currentOperation: null,
  currentOperationStartedAt: null,
  nextRetryAt: null,
});

export class WhatsAppOperationQueue {
  constructor({
    logger,
    maxAttempts = 3,
    baseDelayMs = 1_000,
    maximumDelayMs = 8_000,
    circuitThreshold = 3,
    circuitCooldownMs = 30_000,
    maximumStaleMs = 60 * 60 * 1_000,
    minIntervalMs = 0,
    now = () => Date.now(),
    random = Math.random,
    sleep = (milliseconds) => new Promise((resolve) => setTimeout(resolve, milliseconds)),
  } = {}) {
    this.logger = logger;
    this.maxAttempts = maxAttempts;
    this.baseDelayMs = baseDelayMs;
    this.maximumDelayMs = maximumDelayMs;
    this.circuitThreshold = circuitThreshold;
    this.circuitCooldownMs = circuitCooldownMs;
    this.maximumStaleMs = maximumStaleMs;
    this.minIntervalMs = Math.max(0, Number(minIntervalMs) || 0);
    this.now = now;
    this.random = random;
    this.sleep = sleep;
    this.connections = new Map();
  }

  enqueue(connectionId, {
    operation,
    priority = 'medium',
    idempotent = false,
    cacheKey = null,
    allowStale = false,
    execute,
  }) {
    if (typeof execute !== 'function') throw new TypeError('WhatsApp operation execute callback is required.');
    if (!Object.hasOwn(PRIORITY, priority)) throw new TypeError('Invalid WhatsApp operation priority.');
    const state = this.#state(connectionId);
    return new Promise((resolve, reject) => {
      state.queue.push({
        operation,
        priority,
        idempotent,
        cacheKey,
        allowStale,
        execute,
        resolve,
        reject,
        sequence: state.sequence++,
        queuedAt: this.now(),
      });
      state.queue.sort((left, right) => PRIORITY[left.priority] - PRIORITY[right.priority] || left.sequence - right.sequence);
      void this.#drain(connectionId, state);
    });
  }

  diagnostics(connectionId) {
    const state = this.#state(connectionId);
    const now = this.now();
    if (state.circuit.state === 'open' && now >= state.circuit.openUntil) state.circuit.state = 'half_open';
    return {
      queueSize: state.queue.length,
      queueOldestJobAt: state.queue.length > 0 ? new Date(Math.min(...state.queue.map((job) => job.queuedAt))).toISOString() : null,
      currentOperation: state.metrics.currentOperation,
      currentOperationStartedAt: state.metrics.currentOperationStartedAt,
      nextRetryAt: state.metrics.nextRetryAt,
      lastRateLimitAt: state.metrics.lastRateLimitAt,
      lastSuccessAt: state.metrics.lastSuccessAt,
      retryCount: state.metrics.retries,
      processedCount: state.metrics.processed,
      failureCount: state.metrics.failed,
      rateLimitCount: state.metrics.rateLimits,
      averageQueueWaitMs: state.metrics.processed + state.metrics.failed > 0
        ? Math.round(state.metrics.totalQueueWaitMs / (state.metrics.processed + state.metrics.failed))
        : 0,
      maximumQueueWaitMs: state.metrics.maximumQueueWaitMs,
      circuitBreaker: state.circuit.state,
      circuitOpenUntil: state.circuit.state === 'open' ? new Date(state.circuit.openUntil).toISOString() : null,
      lastError: state.metrics.lastError,
      recentErrors: [...state.metrics.recentErrors],
    };
  }

  forget(connectionId) {
    const state = this.connections.get(connectionId);
    if (!state || state.running || state.queue.length > 0) return false;
    return this.connections.delete(connectionId);
  }

  #state(connectionId) {
    if (!this.connections.has(connectionId)) {
      this.connections.set(connectionId, {
        queue: [],
        running: false,
        sequence: 0,
        cache: new Map(),
        metrics: freshMetrics(),
        circuit: { state: 'closed', consecutiveRateLimits: 0, openUntil: 0 },
        lastFinishedAt: null,
      });
    }
    return this.connections.get(connectionId);
  }

  async #drain(connectionId, state) {
    if (state.running) return;
    state.running = true;
    try {
      while (state.queue.length > 0) {
        // Space consecutive WhatsApp calls on one connection: bursts are what trigger rate-overlimit.
        if (this.minIntervalMs > 0 && state.lastFinishedAt !== null) {
          const waitMs = state.lastFinishedAt + this.minIntervalMs - this.now();
          if (waitMs > 0) await this.sleep(waitMs);
        }
        const job = state.queue.shift();
        const queueWaitMs = Math.max(0, this.now() - job.queuedAt);
        state.metrics.totalQueueWaitMs += queueWaitMs;
        state.metrics.maximumQueueWaitMs = Math.max(state.metrics.maximumQueueWaitMs, queueWaitMs);
        state.metrics.currentOperation = job.operation;
        state.metrics.currentOperationStartedAt = new Date(this.now()).toISOString();
        try {
          job.resolve(await this.#execute(connectionId, state, job));
        } catch (error) {
          state.metrics.failed += 1;
          const normalized = normalizeWhatsAppOperationError(error);
          state.metrics.lastError = publicError(normalized);
          state.metrics.recentErrors = [
            { ...state.metrics.lastError, occurredAt: new Date(this.now()).toISOString(), operation: job.operation },
            ...state.metrics.recentErrors,
          ].slice(0, 5);
          job.reject(normalized);
        } finally {
          state.metrics.currentOperation = null;
          state.metrics.currentOperationStartedAt = null;
          state.metrics.nextRetryAt = null;
          state.lastFinishedAt = this.now();
        }
      }
    } finally {
      state.running = false;
    }
  }

  async #execute(connectionId, state, job) {
    const now = this.now();
    if (state.circuit.state === 'open' && now < state.circuit.openUntil) {
      return this.#staleOrThrow(state, job, this.#circuitError(state));
    }
    if (state.circuit.state === 'open') state.circuit.state = 'half_open';

    const attempts = job.idempotent ? this.maxAttempts : 1;
    for (let attempt = 1; attempt <= attempts; attempt += 1) {
      try {
        const value = await job.execute();
        state.metrics.processed += 1;
        state.metrics.lastSuccessAt = new Date(this.now()).toISOString();
        state.metrics.lastError = null;
        state.circuit = { state: 'closed', consecutiveRateLimits: 0, openUntil: 0 };
        if (job.cacheKey) state.cache.set(job.cacheKey, { value, storedAt: this.now() });
        return { value, operation: { stale: false, attempts: attempt, queuedAt: new Date(job.queuedAt).toISOString() } };
      } catch (error) {
        const normalized = normalizeWhatsAppOperationError(error);
        const rateLimited = normalized?.code === 'WHATSAPP_RATE_LIMIT';
        if (rateLimited) {
          state.metrics.rateLimits += 1;
          state.metrics.lastRateLimitAt = new Date(this.now()).toISOString();
          state.circuit.consecutiveRateLimits += 1;
          this.logger?.warn({
            event: 'whatsapp_rate_limit',
            connectionId,
            operation: job.operation,
            attempt,
            retryable: job.idempotent,
          }, 'WhatsApp operation rate limited');

          if (state.circuit.consecutiveRateLimits >= this.circuitThreshold) {
            state.circuit.state = 'open';
            state.circuit.openUntil = this.now() + this.circuitCooldownMs;
            normalized.retryAfterMs = this.circuitCooldownMs;
            return this.#staleOrThrow(state, job, normalized);
          }
        }
        if (normalized?.retryable !== true || attempt >= attempts) {
          return this.#staleOrThrow(state, job, normalized);
        }

        const exponential = Math.min(this.maximumDelayMs, this.baseDelayMs * (2 ** (attempt - 1)));
        const delayMs = Math.max(1, Math.round(exponential * (0.75 + this.random() * 0.5)));
        state.metrics.retries += 1;
        state.metrics.nextRetryAt = new Date(this.now() + delayMs).toISOString();
        await this.sleep(delayMs);
      }
    }
    throw new Error('WhatsApp operation exhausted without a result.');
  }

  #staleOrThrow(state, job, error) {
    const cached = job.cacheKey ? state.cache.get(job.cacheKey) : null;
    if (job.allowStale && cached && this.now() - cached.storedAt <= this.maximumStaleMs) {
      return {
        value: cached.value,
        operation: {
          stale: true,
          cachedAt: new Date(cached.storedAt).toISOString(),
          error: publicError(error),
        },
      };
    }
    throw error;
  }

  #circuitError(state) {
    const error = new Error('O WhatsApp limitou temporariamente esta conexão. A operação será liberada após a pausa de segurança.');
    error.code = 'WHATSAPP_RATE_LIMIT';
    error.statusCode = 429;
    error.retryable = true;
    error.retryAfterMs = Math.max(0, state.circuit.openUntil - this.now());
    return error;
  }
}

export const whatsappOperationErrorResponse = (error) => {
  const normalized = normalizeWhatsAppOperationError(error);
  const details = publicError(normalized);
  return {
    statusCode: details.statusCode,
    body: {
      error: details.message,
      code: details.code,
      retryable: details.retryable,
      ...(details.retryAfterMs !== null ? { retryAfterMs: details.retryAfterMs } : {}),
    },
  };
};
