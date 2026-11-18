import { createHash, randomUUID } from 'node:crypto';
import { mkdir, open, readFile, rename } from 'node:fs/promises';
import { dirname } from 'node:path';
import { platform } from 'node:os';

const validCreationKey = /^[a-f0-9]{32}$/;
const validCommunityId = /^[0-9-]{8,96}@g\.us$/;
const creationSteps = ['external', 'picture', 'settings', 'metadata'];
const validStepStatus = ['pending', 'in_flight', 'confirmed', 'uncertain', 'not_required'];
const stableValue = (value) => Array.isArray(value) ? value.map(stableValue)
  : value && typeof value === 'object'
    ? Object.fromEntries(Object.keys(value).sort().map((key) => [key, stableValue(value[key])]))
    : value;

export class PersistentCommunityCreationLedger {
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
    if (!Array.isArray(stored)) throw new Error('Invalid community creation ledger.');
    for (const entry of stored) {
      if (!entry || typeof entry.key !== 'string' || typeof entry.hash !== 'string'
        || !['in_flight', 'uncertain', 'external_created', 'created', 'rejected'].includes(entry.status)) {
        throw new Error('Invalid community creation ledger entry.');
      }
      if (['created', 'external_created'].includes(entry.status) && !validCommunityId.test(entry.communityId ?? '')) {
        throw new Error('Invalid created community in ledger.');
      }
      if (entry.phase != null && !['preflight', 'external_started'].includes(entry.phase)) {
        throw new Error('Invalid community creation transport phase.');
      }
      if (entry.status === 'rejected' && (entry.phase !== 'preflight' || entry.communityId !== null
          || entry.steps?.external !== 'pending')) {
        throw new Error('Invalid community preflight rejection.');
      }
      if (entry.steps != null && (!entry.steps || typeof entry.steps !== 'object'
        || creationSteps.some((step) => !validStepStatus.includes(entry.steps[step])))) {
        throw new Error('Invalid community creation steps in ledger.');
      }
      // Older completed records did not store per-step checkpoints. Preserve
      // their result; never infer that an older in-flight request completed.
      if (entry.steps == null && entry.status === 'created') {
        entry.steps = Object.fromEntries(creationSteps.map((step) => [step, 'confirmed']));
      }
      if (entry.steps != null) {
        entry.steps = Object.fromEntries(creationSteps.map((step) =>
          [step, entry.steps[step] === 'in_flight' ? 'uncertain' : entry.steps[step]]));
      }
      if (entry.status === 'in_flight') {
        entry.status = entry.phase === 'preflight' ? 'rejected'
          : validCommunityId.test(entry.communityId ?? '') ? 'external_created' : 'uncertain';
        entry.updatedAt = new Date().toISOString();
      }
      this.entries.set(entry.key, entry);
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
      // Windows does not support fsync on directory handles; the connector's
      // production Linux filesystem does, and must persist the rename itself.
      if (platform() !== 'win32') {
        const directory = await open(dirname(this.path), 'r');
        try { await directory.sync(); } finally { await directory.close(); }
      }
    });
    return this.persistPromise;
  }

  get(connectionId, creationKey) {
    if (!validCreationKey.test(creationKey)) return null;
    const entry = this.entries.get(`${connectionId}:${creationKey}`);
    return entry ? this.result(entry) : null;
  }

  /** Read-only provider evidence may close the metadata step; never replays a POST. */
  async reconcileMetadata(connectionId, creationKey, live) {
    const entry = this.entries.get(`${connectionId}:${creationKey}`);
    if (!entry) return null;
    if (entry.status !== 'external_created' || entry.steps == null || entry.expected == null) return this.result(entry);
    if (live?.communityId !== entry.communityId
      || live?.subject !== entry.expected.communityName
      || String(live?.description ?? '') !== entry.expected.communityDescription) {
      return this.result(entry);
    }
    if (entry.steps.metadata !== 'confirmed') {
      entry.steps.metadata = 'confirmed';
      entry.updatedAt = new Date().toISOString();
      if (creationSteps.every((step) => ['confirmed', 'not_required'].includes(entry.steps[step]))) {
        entry.status = 'created';
      }
      await this.persist();
    }
    return this.result(entry);
  }

  result(entry) {
    return {
      status: entry.status,
      phase: entry.phase ?? null,
      creationKey: entry.creationKey,
      communityId: entry.status === 'created' ? entry.communityId : null,
      externalCommunityId: entry.status === 'external_created' ? entry.communityId : null,
      steps: entry.steps ?? null,
      warnings: ['created', 'external_created'].includes(entry.status) ? entry.warnings : [],
      groupCreationPermission: entry.status === 'created' ? entry.groupCreationPermission : null,
    };
  }

  async execute(connectionId, creationKey, payload, create, preflight = null) {
    if (!validCreationKey.test(creationKey)) {
      const error = new Error('Invalid community creation key.');
      error.statusCode = 422;
      throw error;
    }
    const key = `${connectionId}:${creationKey}`;
    const hash = createHash('sha256').update(JSON.stringify(stableValue({ connectionId, payload }))).digest('hex');
    const existing = this.entries.get(key);
    if (existing) {
      if (existing.hash !== hash) {
        const error = new Error('Community creation key was already used with different parameters.');
        error.statusCode = 409;
        throw error;
      }
      return this.result(existing);
    }
    const now = new Date().toISOString();
    const entry = { key, connectionId, creationKey, hash, status: 'in_flight', communityId: null,
      phase: preflight ? 'preflight' : 'external_started',
      expected: { communityName: payload?.communityName ?? null,
        communityDescription: payload?.communityDescription ?? '' },
      steps: { external: preflight ? 'pending' : 'in_flight', picture: payload?.picturePath ? 'pending' : 'not_required',
        settings: payload?.settings ? 'pending' : 'not_required', metadata: 'pending' },
      warnings: [], groupCreationPermission: null, createdAt: now, updatedAt: now };
    this.entries.set(key, entry);
    try {
      await this.persist();
    } catch (error) {
      this.entries.delete(key);
      throw error;
    }
    try {
      if (preflight) {
        await preflight(); // Local checks only; no WhatsApp transport.
        entry.phase = 'external_started';
        entry.steps.external = 'in_flight';
        await this.persist();
      }
      const checkpoint = async (communityId) => {
        if (!validCommunityId.test(communityId ?? '')) throw new Error('Invalid externally created community.');
        entry.communityId = communityId;
        entry.status = 'external_created';
        entry.steps.external = 'confirmed';
        entry.updatedAt = new Date().toISOString();
        await this.persist();
      };
      const markStep = async (step, status) => {
        if (!creationSteps.includes(step) || step === 'external'
          || !validStepStatus.includes(status) || status === 'not_required') {
          throw new Error('Invalid community creation checkpoint.');
        }
        if (entry.status !== 'external_created') throw new Error('Community was not externally created.');
        entry.steps[step] = status;
        entry.updatedAt = new Date().toISOString();
        await this.persist();
      };
      const created = await create(checkpoint, markStep);
      if (validCommunityId.test(created?.communityId ?? '')) {
        entry.communityId = created.communityId;
        entry.warnings = Array.isArray(created.warnings) ? created.warnings.filter((warning) => typeof warning === 'string') : [];
        entry.groupCreationPermission = created.groupCreationPermission ?? null;
        // A provider acknowledgement is not proof that follow-up configuration
        // succeeded. Keep the external ID for reconciliation without claiming
        // completion or triggering another create request.
        entry.status = creationSteps.every((step) => ['confirmed', 'not_required'].includes(entry.steps[step]))
          ? 'created' : 'external_created';
      } else if (entry.status !== 'external_created') {
        entry.status = 'uncertain';
      }
    } catch {
      // A transport or follow-up configuration failure does not prove that
      // WhatsApp did not create the community. Never retry the POST blindly.
      if (entry.phase === 'preflight') entry.status = 'rejected';
      else if (entry.status !== 'external_created') entry.status = 'uncertain';
      for (const step of creationSteps) {
        if (entry.steps[step] === 'in_flight') entry.steps[step] = 'uncertain';
      }
    }
    entry.updatedAt = new Date().toISOString();
    await this.persist();
    return this.result(entry);
  }
}
