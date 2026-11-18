import { createHash, randomUUID } from 'node:crypto';
import { mkdir, open, readFile, rename } from 'node:fs/promises';
import { dirname } from 'node:path';
import { platform } from 'node:os';

/** Durable intent and target receipts. Observation never invokes a removal. */
export class PersistentBlacklistLedger {
  constructor(path) { this.path = path; this.entries = new Map(); this.running = new Set(); this.pending = Promise.resolve(); }
  async restore() {
    let rows;
    try { rows = JSON.parse(await readFile(this.path, 'utf8')); }
    catch (error) { if (error.code === 'ENOENT') return; throw error; }
    if (!Array.isArray(rows)) throw new Error('Invalid blacklist ledger');
    for (const row of rows) {
      if (!/^[A-Za-z0-9:._-]{8,128}$/.test(row?.id ?? '') || !/^[0-9]{10,15}@s\.whatsapp\.net$/.test(row.participantJid ?? '')
        || !Array.isArray(row.connectionIds) || !Array.isArray(row.targets) || this.entries.has(row.id)
        || row.hash !== this.hash(row.connectionIds, row.participantJid)
        || !['queued','planning','processing','completed','uncertain','held'].includes(row.status)
        || row.targets.some(t => !row.connectionIds.includes(t.connectionId) || !/^[0-9-]{8,96}@g\.us$/.test(t.groupId ?? '')
          || !['group','community'].includes(t.type) || !['pending','in_flight','confirmed','uncertain'].includes(t.state))) {
        throw new Error('Invalid blacklist operation');
      }
      for (const target of row.targets) if (target.state === 'in_flight') target.state = 'uncertain';
      if (['planning','processing'].includes(row.status)) row.status = 'uncertain';
      this.entries.set(row.id, row);
    }
    await this.persist();
  }
  hash(connections, participant) { return createHash('sha256').update(JSON.stringify([[...connections].sort(), participant])).digest('hex'); }
  persist() {
    this.pending = this.pending.catch(() => {}).then(async () => {
      await mkdir(dirname(this.path), { recursive: true });
      const temporary = `${this.path}.${process.pid}.${randomUUID()}.tmp`;
      const file = await open(temporary, 'wx', 0o600);
      try { await file.writeFile(JSON.stringify([...this.entries.values()])); await file.sync(); }
      finally { await file.close(); }
      await rename(temporary, this.path);
      if (platform() !== 'win32') { const dir = await open(dirname(this.path), 'r'); try { await dir.sync(); } finally { await dir.close(); } }
    });
    return this.pending;
  }
  get(id) {
    const row = this.entries.get(id);
    return row ? { id: row.id, status: row.status, requestedConnections: row.connectionIds.length,
      attemptedGroups: row.targets.filter(t => t.attempted === true).length,
      removedGroups: row.targets.filter(t => t.state === 'confirmed').length,
      uncertainGroups: row.targets.filter(t => ['uncertain','in_flight'].includes(t.state)).length,
      pendingGroups: row.targets.filter(t => t.state === 'pending').length, createdAt: row.createdAt,
      targets: row.targets.map(t => ({ connectionId: t.connectionId, groupId: t.groupId, state: t.state,
        confirmation: t.confirmation ?? null })) } : null;
  }
  async reserve(id, connectionIds, participantJid) {
    if (!/^[A-Za-z0-9:._-]{8,128}$/.test(id)) throw Object.assign(new Error('Invalid blacklist operation ID'), { statusCode: 422 });
    const hash = this.hash(connectionIds, participantJid);
    const prior = this.entries.get(id);
    if (prior) {
      if (prior.hash !== hash) throw Object.assign(new Error('Blacklist operation parameters changed'), { statusCode: 409 });
      return this.get(id);
    }
    const row = { id, hash, connectionIds, participantJid, targets: [], status: 'queued', planned: false, createdAt: new Date().toISOString() };
    this.entries.set(id, row);
    try { await this.persist(); } catch (error) { this.entries.delete(id); throw error; }
    return this.get(id);
  }
  /** Execute is called explicitly by the authorized queue, never by get/reconcile. */
  async execute(id, discover, remove, allowed = async () => true) {
    const row = this.entries.get(id);
    if (!row || this.running.has(id) || row.status === 'completed') return this.get(id);
    this.running.add(id);
    try {
      if (!row.planned) {
        if (!await allowed(row)) { row.status = 'held'; await this.persist(); return this.get(id); }
        row.status = 'planning'; await this.persist();
        // Discovery is read-only. A restart may repeat discovery, not a removal.
        const targets = await discover(row.connectionIds, row.participantJid);
        const keys = new Set();
        for (const t of targets) {
          const key = `${t.connectionId}:${t.groupId}`;
          if (keys.has(key) || !row.connectionIds.includes(t.connectionId) || !/^[0-9-]{8,96}@g\.us$/.test(t.groupId ?? '')
            || !['group','community'].includes(t.type) || typeof t.participantJid !== 'string') throw new Error('Invalid blacklist target plan');
          keys.add(key);
        }
        row.targets = targets.map(t => ({ ...t, state: 'pending', attempted: false })); row.planned = true;
        await this.persist();
      }
      row.status = 'processing'; await this.persist();
      for (const target of row.targets) {
        if (target.state !== 'pending') continue;
        // A parent removal may have propagated. Never issue another removal on uncertain propagation.
        const parent = row.targets.find(t => t.connectionId === target.connectionId && t.type === 'community' && t.groupId === target.parentId);
        if (parent && parent.state !== 'pending') {
          target.state = parent.state === 'confirmed' ? 'confirmed' : 'uncertain';
          target.confirmation = parent.state === 'confirmed' ? 'parent_propagation' : null;
          await this.persist(); continue;
        }
        if (!await allowed(row)) { row.status = 'held'; await this.persist(); return this.get(id); }
        target.state = 'in_flight'; target.attempted = true; await this.persist();
        try { await remove(target); target.state = 'confirmed'; target.confirmation = 'provider'; }
        catch { target.state = 'uncertain'; }
        // A persistence failure retains the reservation on disk. Restart yields uncertain, not pending.
        await this.persist();
      }
      row.status = row.targets.some(t => t.state !== 'confirmed') ? 'uncertain' : 'completed';
      await this.persist(); return this.get(id);
    } finally { this.running.delete(id); }
  }
  /** Metadata evidence can confirm absence only for a previously attempted target. */
  async reconcile(id, absent) {
    const row = this.entries.get(id);
    if (!row || this.running.has(id)) return this.get(id);
    for (const target of row.targets) {
      if (target.state === 'uncertain' && await absent(target)) {
        target.state = 'confirmed'; target.confirmation = 'metadata_absence'; await this.persist();
      }
    }
    if (row.planned && row.targets.every(t => t.state === 'confirmed')) { row.status = 'completed'; await this.persist(); }
    return this.get(id);
  }
}
