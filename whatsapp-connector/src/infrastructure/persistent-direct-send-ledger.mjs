import { createHash, randomUUID } from 'node:crypto';
import { mkdir, open, readFile, rename } from 'node:fs/promises';
import { dirname } from 'node:path';
import { platform } from 'node:os';

const validOperationId = /^[A-Za-z0-9:._-]{8,128}$/;

export class PersistentDirectSendLedger {
  constructor(path) {
    this.path = path;
    this.entries = new Map();
    this.persistPromise = Promise.resolve();
  }

  async restore() {
    let stored;
    try {
      stored = JSON.parse(await readFile(this.path, 'utf8'));
    } catch (error) {
      if (error?.code === 'ENOENT') return;
      throw error;
    }
    if (!Array.isArray(stored)) throw new Error('Invalid direct send ledger.');
    for (const entry of stored) {
      if (!entry || typeof entry.key !== 'string' || typeof entry.hash !== 'string') {
        throw new Error('Invalid direct send ledger entry.');
      }
      this.entries.set(entry.key, entry.status === 'in_flight'
        ? { ...entry, status: 'unconfirmed', updatedAt: new Date().toISOString() }
        : entry);
    }
    await this.persist();
  }

  persist() {
    this.persistPromise = this.persistPromise.catch(() => {}).then(async () => {
      await mkdir(dirname(this.path), { recursive: true });
      const temporaryPath = `${this.path}.${process.pid}.${randomUUID()}.tmp`;
      const handle = await open(temporaryPath, 'w', 0o600);
      try {
        await handle.writeFile(JSON.stringify([...this.entries.values()]), 'utf8');
        await handle.sync();
      } finally {
        await handle.close();
      }
      await rename(temporaryPath, this.path);
      if (platform() !== 'win32') {
        const directory = await open(dirname(this.path), 'r');
        try { await directory.sync(); } finally { await directory.close(); }
      }
    });
    return this.persistPromise;
  }

  get(connectionId, operationId) {
    return this.entries.get(`${connectionId}:${operationId}`) ?? null;
  }

  async execute(connectionId, kind, operationId, payload, send) {
    if (typeof operationId !== 'string' || !validOperationId.test(operationId)) {
      const error = new Error('Invalid direct send operation id.');
      error.statusCode = 422;
      throw error;
    }
    const key = `${connectionId}:${operationId}`;
    const hash = createHash('sha256').update(JSON.stringify({ connectionId, kind, payload })).digest('hex');
    const existing = this.entries.get(key);
    if (existing) {
      if (existing.hash !== hash) {
        const error = new Error('Direct send operation id was already used with different parameters.');
        error.statusCode = 409;
        throw error;
      }
      return existing;
    }
    const now = new Date().toISOString();
    const entry = { key, connectionId, kind, operationId, hash, status: 'in_flight', messageId: null, createdAt: now, updatedAt: now };
    // Reserve before the first await. A concurrent request observes this entry
    // and cannot execute the same operation while the snapshot is persisted.
    this.entries.set(key, entry);
    try {
      await this.persist();
    } catch (error) {
      this.entries.delete(key);
      throw error;
    }
    try {
      const result = await send();
      entry.messageId = typeof result?.messageId === 'string' && result.messageId !== '' ? result.messageId : null;
      entry.status = entry.messageId ? 'sent' : 'unconfirmed';
    } catch {
      // After dispatch begins, a transport error cannot prove the message was
      // not accepted by WhatsApp. Never retry it automatically.
      entry.status = 'unconfirmed';
    }
    entry.updatedAt = new Date().toISOString();
    await this.persist();
    return entry;
  }
}
