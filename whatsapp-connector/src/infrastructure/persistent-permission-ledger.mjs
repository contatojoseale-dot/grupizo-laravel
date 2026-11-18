import { createHash, randomUUID } from 'node:crypto';
import { mkdir, open, readFile, rename } from 'node:fs/promises';
import { dirname } from 'node:path';
import { platform } from 'node:os';

/** Persist before apply. Lost acknowledgements and restarts never cause another apply. */
export class PersistentPermissionLedger {
  constructor(path) { this.path = path; this.entries = new Map(); this.pending = Promise.resolve(); }
  async restore() {
    let rows;
    try { rows = JSON.parse(await readFile(this.path, 'utf8')); }
    catch (error) { if (error?.code === 'ENOENT') return; throw error; }
    if (!Array.isArray(rows)) throw new Error('Invalid permission ledger.');
    const restored = new Map();
    for (const row of rows) {
      const identity = typeof row?.key === 'string' ? row.key.match(/^([A-Za-z0-9_-]{1,64}):([a-f0-9]{48})$/) : null;
      if (!identity || row.operationKey !== identity[2] || !/^[0-9-]{8,96}@g\.us$/.test(row.entityId ?? '')
        || !['group', 'community'].includes(row.entityType) || !/^[a-f0-9]{64}$/.test(row.payloadSha256 ?? '')
        || !/^[a-f0-9]{64}$/.test(row.hash ?? '') || restored.has(row.key)
        || !['dispatching', 'uncertain', 'completed', 'rejected'].includes(row.status)
        || (row.phase !== undefined && !['preflight','external_started','completed','fenced'].includes(row.phase))) throw new Error('Invalid permission entry.');
      const expectedHash = createHash('sha256').update(JSON.stringify([identity[1], row.entityId, row.entityType, row.payloadSha256])).digest('hex');
      if (row.hash !== expectedHash) throw new Error('Permission ledger identity mismatch.');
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
      operationKey: row.operationKey, payloadSha256: row.payloadSha256,
      phase: row.phase ?? 'legacy_unknown', errorCode: row.errorCode ?? null } : null;
  }
  async reconcile(connection, key, observe) {
    const row = this.entries.get(`${connection}:${key}`);
    if (row?.status !== 'uncertain') return this.get(connection, key);
    if (await observe(this.get(connection, key))) {
      row.status = 'completed';
      await this.persist();
    }
    return this.get(connection, key);
  }
  // Durable negative fence, not an acknowledgement that a past effect failed.
  // Competes with execute's synchronous reservation; an existing operation wins.
  async fenceAbsent(connection, entityId, operationKey, payloadSha256) {
    if (this.get(connection, operationKey)) return this.get(connection, operationKey);
    await this.execute(connection, entityId, 'community', operationKey, payloadSha256,
      async () => { throw new Error('Explicitly fenced before external transport'); }, true);
    const row=this.entries.get(`${connection}:${operationKey}`);
    row.phase='fenced';row.errorCode='missing_receipt_fenced';await this.persist();
    return this.get(connection, operationKey);
  }
  async execute(connection, entityId, entityType, operationKey, payloadSha256, apply, preflightAware = false) {
    if (!/^[A-Za-z0-9_-]{1,64}$/.test(connection) || !/^[0-9-]{8,96}@g\.us$/.test(entityId)
      || !['group', 'community'].includes(entityType) || !/^[a-f0-9]{48}$/.test(operationKey)
      || !/^[a-f0-9]{64}$/.test(payloadSha256)) throw new Error('Invalid permission operation identity.');
    const key = `${connection}:${operationKey}`;
    const hash = createHash('sha256').update(JSON.stringify([connection, entityId, entityType, payloadSha256])).digest('hex');
    const prior = this.entries.get(key);
    if (prior) {
      if (prior.hash !== hash) { const error = new Error('Permission operation parameters changed.'); error.statusCode = 409; throw error; }
      return this.get(connection, operationKey);
    }
    const row = { key, hash, entityId, entityType, operationKey, payloadSha256, status: 'dispatching',
      phase: preflightAware ? 'preflight' : 'external_started' };
    this.entries.set(key, row);
    try { await this.persist(); } catch (error) { this.entries.delete(key); throw error; }
    const markExternalStarted = async () => {
      row.phase = 'external_started';
      await this.persist(); // The external transport may begin only after this commit succeeds.
    };
    try { await apply(markExternalStarted); row.status = 'completed'; row.phase = 'completed'; }
    catch (error) {
      row.status = row.phase === 'preflight' ? 'rejected' : 'uncertain';
      row.errorCode = row.status === 'rejected' ? 'preflight_rejected' : 'external_result_unconfirmed';
    }
    await this.persist();
    return this.get(connection, operationKey);
  }
}
