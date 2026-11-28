import { randomBytes } from 'node:crypto';
import { hostname } from 'node:os';
import net from 'node:net';
import tls from 'node:tls';

const safePart = (value, fallback) => {
  const normalized = String(value ?? '').replace(/[^A-Za-z0-9._-]/g, '-').slice(0, 120);
  return normalized || fallback;
};

const parseInteger = (value, fallback, minimum, maximum) => {
  const parsed = Number.parseInt(value ?? '', 10);
  return Number.isInteger(parsed) ? Math.max(minimum, Math.min(maximum, parsed)) : fallback;
};

const encodeCommand = (parts) => {
  const buffers = [Buffer.from(`*${parts.length}\r\n`)];
  for (const part of parts) {
    const value = Buffer.from(String(part));
    buffers.push(Buffer.from(`$${value.length}\r\n`), value, Buffer.from('\r\n'));
  }
  return Buffer.concat(buffers);
};

const readLine = (buffer, offset) => {
  const end = buffer.indexOf('\r\n', offset);
  return end === -1 ? null : { value: buffer.toString('utf8', offset, end), offset: end + 2 };
};

const parseResponse = (buffer, offset = 0) => {
  if (offset >= buffer.length) return null;
  const type = String.fromCharCode(buffer[offset]);
  const line = readLine(buffer, offset + 1);
  if (!line) return null;
  if (type === '+' || type === '-' || type === ':') {
    return { value: type === ':' ? Number.parseInt(line.value, 10) : line.value, error: type === '-', offset: line.offset };
  }
  if (type === '$') {
    const length = Number.parseInt(line.value, 10);
    if (length < 0) return { value: null, error: false, offset: line.offset };
    if (buffer.length < line.offset + length + 2) return null;
    return { value: buffer.toString('utf8', line.offset, line.offset + length), error: false, offset: line.offset + length + 2 };
  }
  if (type === '*') {
    const count = Number.parseInt(line.value, 10);
    if (count < 0) return { value: null, error: false, offset: line.offset };
    const values = [];
    let cursor = line.offset;
    for (let index = 0; index < count; index += 1) {
      const parsed = parseResponse(buffer, cursor);
      if (!parsed) return null;
      if (parsed.error) return parsed;
      values.push(parsed.value);
      cursor = parsed.offset;
    }
    return { value: values, error: false, offset: cursor };
  }
  throw new Error('Unsupported Redis response.');
};

class RedisConnection {
  constructor(rawUrl, timeoutMs) {
    this.url = new URL(rawUrl);
    if (!['redis:', 'rediss:'].includes(this.url.protocol)) throw new Error('REDIS_URL must use redis:// or rediss://.');
    this.timeoutMs = timeoutMs;
  }

  async command(command, args = []) {
    const commands = [];
    const username = decodeURIComponent(this.url.username || '');
    const password = decodeURIComponent(this.url.password || '');
    if (password) commands.push(['AUTH', ...(username ? [username] : []), password]);
    const database = Number.parseInt(this.url.pathname.replace(/^\//, '') || '0', 10);
    if (database > 0) commands.push(['SELECT', database]);
    commands.push([command, ...args]);

    return new Promise((resolve, reject) => {
      const options = { host: this.url.hostname || '127.0.0.1', port: Number.parseInt(this.url.port || '6379', 10) };
      const socket = this.url.protocol === 'rediss:' ? tls.connect(options) : net.createConnection(options);
      let buffer = Buffer.alloc(0);
      let responses = 0;
      let settled = false;
      const finish = (error, value) => {
        if (settled) return;
        settled = true;
        clearTimeout(deadline);
        socket.destroy();
        if (error) reject(error); else resolve(value);
      };
      const deadline = setTimeout(() => finish(new Error('Redis command timeout.')), this.timeoutMs);
      socket.once('error', (error) => finish(error));
      socket.once('close', () => finish(new Error('Redis connection closed before completing the command.')));
      socket.once(this.url.protocol === 'rediss:' ? 'secureConnect' : 'connect', () => socket.write(Buffer.concat(commands.map(encodeCommand))));
      socket.on('data', (chunk) => {
        buffer = Buffer.concat([buffer, chunk]);
        let offset = 0;
        while (offset < buffer.length) {
          let parsed;
          try { parsed = parseResponse(buffer, offset); } catch (error) { finish(error); return; }
          if (!parsed) break;
          offset = parsed.offset;
          if (parsed.error) { finish(new Error(`Redis rejected command: ${parsed.value}`)); return; }
          responses += 1;
          if (responses === commands.length) { finish(null, parsed.value); return; }
        }
        if (offset > 0) buffer = buffer.subarray(offset);
      });
    });
  }
}

export const createWhatsAppRedisRuntime = ({ logger }) => {
  const rawUrl = String(process.env.REDIS_URL ?? '').trim();
  const prefix = String(process.env.REDIS_PREFIX ?? 'grupizo:').replace(/:+$/, '') + ':';
  const workerId = safePart(process.env.WORKER_ID, `whatsapp-${safePart(hostname(), 'local')}-${process.pid}`);
  const workerToken = `${workerId}:${randomBytes(24).toString('hex')}`;
  const heartbeatSeconds = parseInteger(process.env.WORKER_HEARTBEAT_SECONDS, 15, 5, 300);
  const leaseSeconds = Math.max(30, heartbeatSeconds * 3);
  const timeoutMs = parseInteger(process.env.REDIS_CONNECT_TIMEOUT_MS, 800, 100, 10_000);
  const requireLocks = /^(1|true|yes|on)$/i.test(String(process.env.WHATSAPP_REQUIRE_REDIS_LOCKS ?? 'false'));
  const redis = rawUrl ? new RedisConnection(rawUrl, timeoutMs) : null;
  const sessions = new Set();
  let timer = null;

  const key = (value) => prefix + value.replace(/^:+/, '');
  const sessionKey = (connectionId) => key(`lock:session:${connectionId}:owner`);
  const safeCommand = async (command, args) => {
    if (!redis) return null;
    try { return await redis.command(command, args); }
    catch (error) {
      logger.warn({ err: error, workerId }, 'Redis coordination unavailable');
      return null;
    }
  };

  const acquireSession = async (connectionId, { requireLock = false } = {}) => {
    if (!redis) return !requireLock;
    const lockKey = sessionKey(connectionId);
    const result = await safeCommand('SET', [lockKey, workerToken, 'NX', 'EX', leaseSeconds]);
    if (result === 'OK' || (await renew(connectionId)) === true) return true;
    return !requireLocks && !requireLock && (await safeCommand('GET', [lockKey])) === null;
  };

  const releaseSession = async (connectionId) => {
    sessions.delete(connectionId);
    if (!redis) return;
    const script = "if redis.call('get',KEYS[1])==ARGV[1] then return redis.call('del',KEYS[1]) else return 0 end";
    await safeCommand('EVAL', [script, 1, sessionKey(connectionId), workerToken]);
  };

  const renew = async (connectionId) => {
    if (!redis) return true;
    const script = "if redis.call('get',KEYS[1])==ARGV[1] then return redis.call('expire',KEYS[1],ARGV[2]) else return 0 end";
    try {
      return (await redis.command('EVAL', [script, 1, sessionKey(connectionId), workerToken, leaseSeconds])) === 1;
    } catch (error) {
      // Uma indisponibilidade transitória não derruba sessões existentes. Se o
      // Redis perder de fato a chave, a primeira renovação após a volta retorna
      // false e encerra a sessão antes que dois workers a mantenham ativa.
      logger.warn({ err: error, workerId }, 'Unable to renew WhatsApp session lease');
      return null;
    }
  };

  const heartbeat = async (sessionCount, onLeaseLost) => {
    if (!redis) return;
    const payload = JSON.stringify({ type: 'whatsapp', worker_id: workerId, at: new Date().toISOString(), metadata: { sessions: sessionCount } });
    await safeCommand('SET', [key(`worker:whatsapp:${workerId}`), payload, 'EX', heartbeatSeconds * 3]);
    for (const connectionId of [...sessions]) {
      if ((await renew(connectionId)) === false) {
        sessions.delete(connectionId);
        onLeaseLost(connectionId);
      }
    }
  };

  return {
    configured: Boolean(redis),
    workerId,
    acquireSession,
    registerSession: (connectionId) => sessions.add(connectionId),
    releaseSession,
    start(sessionCount, onLeaseLost) {
      if (!redis || timer) return;
      const run = () => heartbeat(sessionCount(), onLeaseLost).catch((error) => logger.warn({ err: error }, 'WhatsApp heartbeat failed'));
      void run();
      timer = setInterval(run, heartbeatSeconds * 1000);
      timer.unref?.();
    },
    async stop() {
      if (timer) clearInterval(timer);
      timer = null;
      await Promise.all([...sessions].map(releaseSession));
    },
  };
};
