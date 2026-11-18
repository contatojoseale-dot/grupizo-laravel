import { createHash, randomUUID } from 'node:crypto';
import { mkdir, open, readFile, rename } from 'node:fs/promises';
import { dirname } from 'node:path';
import { platform } from 'node:os';

/** Persist before upload. Lost acknowledgements and restarts never cause another upload. */
export class PersistentPhotoLedger {
  constructor(path) { this.path = path; this.entries = new Map(); this.pending = Promise.resolve(); }
  async restore() {
    let rows;
    try { rows = JSON.parse(await readFile(this.path, 'utf8')); }
    catch (error) { if (error?.code === 'ENOENT') return; throw error; }
    if (!Array.isArray(rows)) throw new Error('Invalid photo ledger.');
    const restored = new Map();
    for (const row of rows) {
      const identity = typeof row?.key === 'string' ? row.key.match(/^([A-Za-z0-9_-]{1,64}):([a-f0-9]{48})$/) : null;
      if (!identity || row.operationKey !== identity[2] || !/^[0-9-]{8,96}@g\.us$/.test(row.entityId ?? '')
        || !['group', 'community'].includes(row.entityType) || !/^[a-f0-9]{64}$/.test(row.imageSha256 ?? '')
        || !/^[a-f0-9]{64}$/.test(row.hash ?? '') || restored.has(row.key)
        || !['dispatching', 'uncertain', 'completed', 'rejected'].includes(row.status)) throw new Error('Invalid photo entry.');
      if (row.phase !== undefined && !['preflight','external_started','completed'].includes(row.phase)) throw new Error('Invalid photo phase.');
      if (row.status === 'rejected' && row.phase !== 'preflight') throw new Error('Invalid rejected photo proof.');
      const expectedHash = createHash('sha256').update(JSON.stringify([identity[1], row.entityId, row.entityType, row.imageSha256])).digest('hex');
      if (row.hash !== expectedHash) throw new Error('Photo ledger identity mismatch.');
      if (row.status === 'dispatching') row.status = row.phase === 'preflight' ? 'rejected' : 'uncertain';
      restored.set(row.key, row);
    }
    this.entries = restored;
    await this.persist();
  }
  persist() {
    this.pending = this.pending.catch(() => {}).then(async () => {
      await mkdir(dirname(this.path), { recursive: true });
      const temporary = `${this.path}.${process.pid}.${randomUUID()}.tmp`;
      const file = await open(temporary, 'wx', 0o600);
      try { await file.writeFile(JSON.stringify([...this.entries.values()])); await file.sync(); }
      finally { await file.close(); }
      await rename(temporary, this.path);
      if (platform() !== 'win32') {
        const directory = await open(dirname(this.path), 'r');
        try { await directory.sync(); } finally { await directory.close(); }
      }
    });
    return this.pending;
  }
  get(connection, key) {
    const row = this.entries.get(`${connection}:${key}`);
    return row ? { status: row.status, entityId: row.entityId, entityType: row.entityType,
      operationKey: row.operationKey, imageSha256: row.imageSha256, phase: row.phase ?? 'legacy_unknown' } : null;
  }
  async execute(connection, entityId, entityType, operationKey, imageSha256, upload, preflightAware = false) {
    if (!/^[A-Za-z0-9_-]{1,64}$/.test(connection) || !/^[0-9-]{8,96}@g\.us$/.test(entityId)
      || !['group', 'community'].includes(entityType) || !/^[a-f0-9]{48}$/.test(operationKey)
      || !/^[a-f0-9]{64}$/.test(imageSha256)) throw new Error('Invalid photo operation identity.');
    const key = `${connection}:${operationKey}`;
    const hash = createHash('sha256').update(JSON.stringify([connection, entityId, entityType, imageSha256])).digest('hex');
    const prior = this.entries.get(key);
    if (prior) {
      if (prior.hash !== hash) { const error = new Error('Photo operation parameters changed.'); error.statusCode = 409; throw error; }
      return this.get(connection, operationKey);
    }
    const row = { key, hash, entityId, entityType, operationKey, imageSha256, status: 'dispatching', phase: preflightAware ? 'preflight' : 'external_started' };
    this.entries.set(key, row);
    try { await this.persist(); } catch (error) { this.entries.delete(key); throw error; }
    const markExternalStarted = async () => { row.phase = 'external_started'; await this.persist(); };
    try { await upload(markExternalStarted); row.status = 'completed'; row.phase = 'completed'; }
    catch { row.status = row.phase === 'preflight' ? 'rejected' : 'uncertain'; }
    await this.persist();
    return this.get(connection, operationKey);
  }
}
