// WhatsApp through external workers. A worker opens a WebSocket to /worker/tunnel (through the app's public
// address, so the worker needs no open port) and carries TCP streams to WhatsApp for the numbers assigned to
// it: WhatsApp then sees the worker's IP. Sessions, keys and logic stay in this connector.
//
// Frame: [type:1][streamId:4 BE][payload]. OPEN carries {"host","port"}; the worker answers OPENED or FAILED.
import https from 'node:https';
import tls from 'node:tls';
import { Duplex } from 'node:stream';
import { createHmac } from 'node:crypto';
import { mkdir, readFile, rename, writeFile } from 'node:fs/promises';
import { dirname } from 'node:path';
import { WebSocketServer } from 'ws';

const OPEN = 1; const OPENED = 2; const DATA = 3; const CLOSE = 4; const FAILED = 5;
const MAX_BUFFERED_BYTES = 4 * 1024 * 1024;
const POLICY_TTL_MS = 30_000;
const OPEN_TIMEOUT_MS = 15_000;

/**
 * Transient tunnel failures carry a network error code. The WhatsApp client maps a socket error with an E... code to
 * 408 (connection lost: reconnect); without one it falls back to 500, the code of a corrupted session, and gives up.
 */
export const tunnelError = (message, code) => Object.assign(new Error(message), { code });

export class WorkerOfflineError extends Error {
  constructor(workerId) {
    super('O worker externo deste número está offline. Reconecte o número para usar outro worker.');
    this.code = 'WORKER_OFFLINE';
    this.workerId = workerId;
  }
}

/** The installation could not say yet how numbers connect (it is starting): retry, never guess. */
export class WorkerPolicyUnavailableError extends Error {
  constructor() {
    super('A Grupizo ainda não informou como os números devem conectar; nova tentativa em instantes.');
    this.code = 'WORKER_POLICY_UNAVAILABLE';
  }
}

const frame = (type, streamId, payload = Buffer.alloc(0)) => {
  const header = Buffer.alloc(5);
  header.writeUInt8(type, 0);
  header.writeUInt32BE(streamId, 1);
  return Buffer.concat([header, payload]);
};

/** One TCP stream to WhatsApp, carried by a worker. Writes made before the worker connects are queued. */
class TunnelStream extends Duplex {
  constructor(tunnel, id) {
    super();
    this.tunnel = tunnel;
    this.id = id;
    this.opened = false;
    this.pending = [];
    this.closedRemotely = false;
  }

  markOpened() {
    this.opened = true;
    clearTimeout(this.openTimer);
    for (const [chunk, callback] of this.pending.splice(0)) this._send(chunk, callback);
  }

  _send(chunk, callback) {
    const { ws } = this.tunnel;
    if (ws.readyState !== ws.OPEN) { callback(tunnelError('Worker tunnel closed.', 'ECONNRESET')); return; }
    ws.send(frame(DATA, this.id, chunk), (error) => {
      if (error) { callback(error); return; }
      // Simple backpressure: wait while the WebSocket holds too much unsent data.
      const wait = () => (ws.bufferedAmount > MAX_BUFFERED_BYTES && ws.readyState === ws.OPEN ? setTimeout(wait, 20) : callback());
      wait();
    });
  }

  _write(chunk, _encoding, callback) {
    if (this.opened) this._send(chunk, callback); else this.pending.push([chunk, callback]);
  }

  _read() {}

  _final(callback) {
    this.tunnel.sendControl(CLOSE, this.id);
    callback();
  }

  _destroy(error, callback) {
    clearTimeout(this.openTimer);
    if (!this.closedRemotely) this.tunnel.sendControl(CLOSE, this.id);
    this.tunnel.streams.delete(this.id);
    for (const [, pendingCallback] of this.pending.splice(0)) pendingCallback(error ?? tunnelError('Stream closed.', 'ECONNRESET'));
    callback(error);
  }

  // net.Socket-like no-ops that http/ws/tls may call on the underlying socket.
  setNoDelay() { return this; }
  setKeepAlive() { return this; }
  setTimeout() { return this; }
  ref() { return this; }
  unref() { return this; }
}

class Tunnel {
  constructor(ws, worker) {
    this.ws = ws;
    this.worker = worker;
    this.streams = new Map();
    this.nextId = 1;
    this.connectedAt = new Date().toISOString();
  }

  sendControl(type, id, payload) {
    if (this.ws.readyState === this.ws.OPEN) this.ws.send(frame(type, id, payload));
  }

  open(host, port) {
    const id = this.nextId;
    this.nextId = this.nextId >= 0xfffffff0 ? 1 : this.nextId + 1;
    const stream = new TunnelStream(this, id);
    this.streams.set(id, stream);
    stream.openTimer = setTimeout(() => stream.destroy(tunnelError('Worker did not open the connection in time.', 'ETIMEDOUT')), OPEN_TIMEOUT_MS);
    this.sendControl(OPEN, id, Buffer.from(JSON.stringify({ host, port })));
    return stream;
  }

  receive(data) {
    if (!Buffer.isBuffer(data) || data.length < 5) return;
    const type = data.readUInt8(0);
    const stream = this.streams.get(data.readUInt32BE(1));
    if (!stream) return;
    const payload = data.subarray(5);
    if (type === OPENED) stream.markOpened();
    else if (type === DATA) {
      if (stream.readableLength + payload.length > 4 * 1024 * 1024) {
        stream.destroy(tunnelError('Worker stream exceeded buffer limit.', 'ECONNRESET'));
        return;
      }
      stream.push(Buffer.from(payload));
    }
    else if (type === CLOSE) { stream.closedRemotely = true; stream.push(null); stream.destroy(); }
    else if (type === FAILED) { stream.closedRemotely = true; stream.destroy(tunnelError(payload.toString('utf8').slice(0, 200) || 'Worker could not connect.', 'ECONNREFUSED')); }
  }

  closeAll() {
    for (const stream of [...this.streams.values()]) { stream.closedRemotely = true; stream.destroy(tunnelError('Worker tunnel closed.', 'ECONNRESET')); }
  }
}

/** https.Agent whose connections go through a worker: TLS still ends here, the worker only relays bytes. */
class WorkerAgent extends https.Agent {
  constructor(tunnels, workerId) {
    super({ keepAlive: false });
    this.tunnels = tunnels;
    this.workerId = workerId;
  }

  createConnection(options) {
    const tunnel = this.tunnels.get(this.workerId);
    const host = options.host || options.hostname;
    const port = Number(options.port) || 443;
    if (!tunnel) {
      // The tunnel dropped since the number was routed: fail this connection like a network error.
      const failed = new Duplex({ read() {}, write(_chunk, _encoding, callback) { callback(); } });
      process.nextTick(() => failed.destroy(new WorkerOfflineError(this.workerId)));
      return failed;
    }
    return tls.connect({ socket: tunnel.open(host, port), servername: options.servername || host, ALPNProtocols: options.ALPNProtocols });
  }
}

export const createWorkerTunnels = ({ logger, apiBaseUrl, token, assignmentsPath, onWorkerOnline = () => {}, onWorkerOffline = () => {} }) => {
  const tunnels = new Map();
  let assignments = new Map();
  let policy = null;
  let policyAt = 0;
  const enabled = apiBaseUrl !== '' && token !== '';

  const call = async (path, body) => {
    const raw = JSON.stringify(body);
    const response = await fetch(`${apiBaseUrl}${path}`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'X-Grupizo-Signature': createHmac('sha256', token).update(raw).digest('hex') },
      body: raw,
      signal: AbortSignal.timeout(8_000),
    });
    return { status: response.status, body: await response.json().catch(() => ({})) };
  };

  const loadAssignments = async () => {
    try {
      const stored = JSON.parse(await readFile(assignmentsPath, 'utf8'));
      assignments = new Map(Object.entries(stored).filter(([, id]) => Number.isInteger(id)));
    } catch { assignments = new Map(); }
  };
  const saveAssignments = async () => {
    await mkdir(dirname(assignmentsPath), { recursive: true });
    const temporary = `${assignmentsPath}.${process.pid}.tmp`;
    await writeFile(temporary, JSON.stringify(Object.fromEntries(assignments)), { mode: 0o600 });
    await rename(temporary, assignmentsPath);
  };

  const currentPolicy = async () => {
    if (!enabled) return { workers: [], allow_direct_fallback: true };
    if (policy && Date.now() - policyAt < POLICY_TTL_MS) return policy;
    try {
      const { status, body } = await call('/tunnel-policy.php', {});
      if (status === 200 && Array.isArray(body.workers)) {
        policy = { workers: body.workers.filter((worker) => Number.isInteger(worker?.id)), allow_direct_fallback: body.allow_direct_fallback === true };
        policyAt = Date.now();
      }
    } catch (error) {
      logger.warn({ err: error }, 'Unable to read the worker tunnel policy');
    }
    if (!policy) throw new WorkerPolicyUnavailableError();
    // Revoked workers lose their tunnel right away.
    for (const [workerId, tunnel] of tunnels) {
      if (!policy.workers.some((worker) => worker.id === workerId)) tunnel.ws.close(4001, 'revoked');
    }
    return policy;
  };

  const leastLoadedOnline = (allowed) => {
    const load = new Map();
    for (const workerId of assignments.values()) load.set(workerId, (load.get(workerId) ?? 0) + 1);
    return [...tunnels.keys()].filter((id) => allowed.has(id)).sort((a, b) => (load.get(a) ?? 0) - (load.get(b) ?? 0) || a - b)[0] ?? null;
  };

  /**
   * How a number reaches WhatsApp: through its fixed worker, directly (no WhatsApp-capable workers, or the
   * owner allowed it while the worker is offline), or not at all (WorkerOfflineError). reassign=true is an
   * explicit "connect" by the user: a number whose worker is offline moves to the least loaded online one.
   */
  const egressFor = async (connectionId, { reassign = false } = {}) => {
    const { workers, allow_direct_fallback: allowDirect } = await currentPolicy();
    if (workers.length === 0) return { mode: 'direct' };
    const allowed = new Set(workers.map((worker) => worker.id));
    let workerId = assignments.get(connectionId) ?? null;
    if (workerId !== null && !allowed.has(workerId)) workerId = null; // its worker was revoked
    if (workerId === null || (reassign && !tunnels.has(workerId))) {
      const chosen = leastLoadedOnline(allowed);
      if (chosen !== null) {
        workerId = chosen;
        assignments.set(connectionId, chosen);
        await saveAssignments();
        logger.info({ connectionId, workerId }, 'WhatsApp number assigned to external worker');
      }
    }
    if (workerId !== null && tunnels.has(workerId)) {
      const agent = new WorkerAgent(tunnels, workerId);
      return { mode: 'worker', workerId, agent };
    }
    if (allowDirect) return { mode: 'direct', workerId, reason: 'worker_offline' };
    throw new WorkerOfflineError(workerId);
  };

  const attach = (server, path = '/worker/tunnel') => {
    if (!enabled) return;
    const wss = new WebSocketServer({ noServer: true, maxPayload: 1024 * 1024 });
    server.on('upgrade', (request, socket, head) => {
      socket.on('error', () => socket.destroy());
      const safeReject = (response) => {
        if (!socket.destroyed && socket.writable) socket.end(response);
      };
      const url = new URL(request.url ?? '/', 'http://127.0.0.1');
      if (url.pathname !== path) { socket.destroy(); return; }
      const authorization = String(request.headers.authorization ?? '');
      const match = /^Bearer ([A-Za-z0-9_-]{40,96})$/.exec(authorization);
      if (!match) { safeReject('HTTP/1.1 401 Unauthorized\r\n\r\n'); return; }
      call('/tunnel-auth.php', { token: match[1], version: String(request.headers['x-grupizo-worker-version'] ?? '').slice(0, 40) }).then(({ status, body }) => {
        if (socket.destroyed || !socket.writable) return;
        if (status !== 200 || !Number.isInteger(body.worker?.id)) { safeReject('HTTP/1.1 401 Unauthorized\r\n\r\n'); return; }
        wss.handleUpgrade(request, socket, head, (ws) => {
          const worker = { id: body.worker.id, name: String(body.worker.name ?? '') };
          const previous = tunnels.get(worker.id);
          if (previous) previous.ws.close(4000, 'replaced');
          const tunnel = new Tunnel(ws, worker);
          tunnels.set(worker.id, tunnel);
          policyAt = 0; // a new capable worker may have just appeared
          logger.info({ workerId: worker.id }, 'External worker WhatsApp tunnel connected');
          let alive = true;
          ws.on('pong', () => { alive = true; });
          const heartbeat = setInterval(() => {
            if (!alive) { ws.terminate(); return; }
            alive = false;
            ws.ping();
          }, 20_000);
          ws.on('message', (data, isBinary) => { if (isBinary) tunnel.receive(Buffer.isBuffer(data) ? data : Buffer.from(data)); });
          ws.on('close', () => {
            clearInterval(heartbeat);
            tunnel.closeAll();
            if (tunnels.get(worker.id) === tunnel) {
              tunnels.delete(worker.id);
              logger.warn({ workerId: worker.id }, 'External worker WhatsApp tunnel closed');
              onWorkerOffline(worker.id);
            }
          });
          ws.on('error', () => ws.terminate());
          onWorkerOnline(worker.id);
        });
      }).catch((error) => {
        logger.warn({ err: error }, 'Unable to authenticate worker tunnel');
        safeReject('HTTP/1.1 503 Service Unavailable\r\n\r\n');
      });
    });
  };

  const assign = async (connectionId, workerId) => {
    const { workers } = await currentPolicy();
    if (!workers.some((worker) => worker.id === workerId)) {
      const error = new Error('Este worker não pode carregar conexões do WhatsApp.'); error.statusCode = 422; throw error;
    }
    assignments.set(connectionId, workerId);
    await saveAssignments();
  };

  const status = async () => {
    let known = [];
    try { known = (await currentPolicy()).workers; } catch { known = []; }
    return {
      workers: known.map((worker) => ({
        id: worker.id, name: worker.name, online: tunnels.has(worker.id), connectedAt: tunnels.get(worker.id)?.connectedAt ?? null,
        streams: tunnels.get(worker.id)?.streams.size ?? 0,
      })),
      assignments: Object.fromEntries(assignments),
      allowDirectFallback: policy?.allow_direct_fallback ?? null,
    };
  };

  return {
    load: loadAssignments, attach, egressFor, assign, status,
    assignedTo: (connectionId) => assignments.get(connectionId) ?? null,
    forget: async (connectionId) => { if (assignments.delete(connectionId)) await saveAssignments(); },
    isOnline: (workerId) => tunnels.has(workerId),
  };
};
