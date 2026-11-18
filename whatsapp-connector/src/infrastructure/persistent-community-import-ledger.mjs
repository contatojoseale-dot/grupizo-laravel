import { createHash, randomUUID } from 'node:crypto';
import { mkdir, open, readFile, rename } from 'node:fs/promises';
import { dirname } from 'node:path';
import { platform } from 'node:os';

const validKey = /^[a-f0-9]{32}$/;
const validCommunityId = /^[0-9-]{8,96}@g\.us$/;
const steps = ['subject', 'description', 'picture'];
const validStep = ['pending', 'in_flight', 'confirmed', 'uncertain', 'not_required'];
const stable = (value) => Array.isArray(value) ? value.map(stable)
  : value && typeof value === 'object'
    ? Object.fromEntries(Object.keys(value).sort().map((key) => [key, stable(value[key])]))
    : value;

/** A lost response or restart never repeats a WhatsApp metadata mutation. */
export class PersistentCommunityImportLedger {
  constructor(path) {
    this.path = path;
    this.entries = new Map();
    this.persistPromise = Promise.resolve();
  }

  async restore() {
    let stored;
    try { stored = JSON.parse(await readFile(this.path, 'utf8')); }
    catch (error) { if (error?.code === 'ENOENT') return; throw error; }
    if (!Array.isArray(stored)) throw new Error('Invalid community import ledger.');
    for (const entry of stored) {
      if (!entry || typeof entry.key !== 'string' || typeof entry.hash !== 'string'
        || !validCommunityId.test(entry.communityId ?? '')
        || !['in_flight', 'uncertain', 'completed'].includes(entry.status)
        || !entry.steps || steps.some((step) => !validStep.includes(entry.steps[step]))) {
        throw new Error('Invalid community import ledger entry.');
      }
      entry.steps = Object.fromEntries(steps.map((step) =>
        [step, entry.steps[step] === 'in_flight' ? 'uncertain' : entry.steps[step]]));
      if (entry.status === 'in_flight') entry.status = 'uncertain';
      this.entries.set(entry.key, entry);
    }
    await this.persist();
  }

  persist() {
    this.persistPromise = this.persistPromise.catch(() => {}).then(async () => {
      await mkdir(dirname(this.path), { recursive: true });
      const temporary = `${this.path}.${process.pid}.${randomUUID()}.tmp`;
      const handle = await open(temporary, 'w', 0o600);
      try { await handle.writeFile(JSON.stringify([...this.entries.values()]), 'utf8'); await handle.sync(); }
      finally { await handle.close(); }
      await rename(temporary, this.path);
      if (platform() !== 'win32') {
        const directory = await open(dirname(this.path), 'r');
        try { await directory.sync(); } finally { await directory.close(); }
      }
    });
    return this.persistPromise;
  }

  get(connectionId, operationKey) {
    if (!validKey.test(operationKey)) return null;
    const entry = this.entries.get(`${connectionId}:${operationKey}`);
    return entry ? this.result(entry) : null;
  }

  result(entry) {
    return { status: entry.status, communityId: entry.communityId, operationKey: entry.operationKey,
      steps: entry.steps, warnings: entry.warnings ?? [] };
  }

  /** Fresh provider metadata can confirm subject/description, never an unverified picture. */
  async reconcileMetadata(connectionId, operationKey, metadata) {
    const entry = this.entries.get(`${connectionId}:${operationKey}`);
    if (!entry) return null;
    if (entry.status === 'completed' || metadata?.communityId !== entry.communityId) return this.result(entry);
    let changed = false;
    if (metadata.subject === entry.expected.communityName && entry.steps.subject !== 'confirmed') {
      entry.steps.subject = 'confirmed'; changed = true;
    }
    if (String(metadata.description ?? '') === entry.expected.communityDescription
      && entry.steps.description !== 'confirmed') {
      entry.steps.description = 'confirmed'; changed = true;
    }
    if (changed) {
      if (steps.every((step) => ['confirmed', 'not_required'].includes(entry.steps[step]))) entry.status = 'completed';
      entry.updatedAt = new Date().toISOString();
      await this.persist();
    }
    return this.result(entry);
  }

  async execute(connectionId, communityId, operationKey, payload, update) {
    if (!validKey.test(operationKey) || !validCommunityId.test(communityId)) {
      const error = new Error('Invalid community import identity.'); error.statusCode = 422; throw error;
    }
    const key = `${connectionId}:${operationKey}`;
    const hash = createHash('sha256').update(JSON.stringify(stable({ connectionId, communityId, payload }))).digest('hex');
    const existing = this.entries.get(key);
    if (existing) {
      if (existing.hash !== hash) {
        const error = new Error('Community import key was used with different parameters.');
        error.statusCode = 409; throw error;
      }
      return this.result(existing);
    }
    const now = new Date().toISOString();
    const entry = { key, connectionId, communityId, operationKey, hash, status: 'in_flight',
      expected: { communityName: payload.communityName, communityDescription: payload.communityDescription ?? '' },
      steps: { subject: 'pending', description: 'pending', picture: payload.picturePath ? 'pending' : 'not_required' },
      warnings: [], createdAt: now, updatedAt: now };
    this.entries.set(key, entry);
    try { await this.persist(); }
    catch (error) { this.entries.delete(key); throw error; }
    try {
      const markStep = async (step, status) => {
        if (!steps.includes(step) || !validStep.includes(status) || status === 'not_required') {
          throw new Error('Invalid community import checkpoint.');
        }
        entry.steps[step] = status;
        entry.updatedAt = new Date().toISOString();
        await this.persist();
      };
      const result = await update(markStep);
      entry.warnings = Array.isArray(result?.warnings) ? result.warnings.filter((warning) => typeof warning === 'string') : [];
      entry.status = steps.every((step) => ['confirmed', 'not_required'].includes(entry.steps[step]))
        ? 'completed' : 'uncertain';
    } catch {
      for (const step of steps) if (entry.steps[step] === 'in_flight') entry.steps[step] = 'uncertain';
      entry.status = 'uncertain';
    }
    entry.updatedAt = new Date().toISOString();
    await this.persist();
    return this.result(entry);
  }
}
