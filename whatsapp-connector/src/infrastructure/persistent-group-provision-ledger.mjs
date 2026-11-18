import { createHash, randomUUID } from 'node:crypto';
import { mkdir, open, readFile, rename } from 'node:fs/promises';
import { dirname } from 'node:path';
import { platform } from 'node:os';

const keyPattern = /^[a-f0-9]{32}$/;
const jidPattern = /^[0-9-]{8,96}@g\.us$/;
const stepNames = ['external', 'subject', 'description', 'locked', 'announce', 'picture', 'metadata'];
const stepStates = ['pending', 'in_flight', 'confirmed', 'uncertain', 'not_required'];
const stable = (value) => Array.isArray(value) ? value.map(stable)
  : value && typeof value === 'object'
    ? Object.fromEntries(Object.keys(value).sort().map((name) => [name, stable(value[name])])) : value;

/** Durable coordinator for the existing ordinary-group service; status never runs provider writes. */
export class PersistentGroupProvisionLedger {
  constructor(path) {
    this.path = path;
    this.entries = new Map();
    this.persistPromise = Promise.resolve();
    this.running = new Map();
  }

  async restore() {
    let rows;
    try { rows = JSON.parse(await readFile(this.path, 'utf8')); }
    catch (error) { if (error?.code === 'ENOENT') return; throw error; }
    if (!Array.isArray(rows)) throw new Error('Invalid group provisioning ledger.');
    for (const row of rows) {
      if (!row || !keyPattern.test(row.operationKey ?? '')
        || !['create', 'import', 'child', 'model'].includes(row.kind) || typeof row.connectionId !== 'string'
        || !/^[a-f0-9]{64}$/.test(row.hash ?? '')
        || row.key !== `${row.connectionId}:${row.operationKey}`
        || !row.payload || row.hash !== createHash('sha256').update(JSON.stringify(stable({
          connectionId: row.connectionId, kind: row.kind, payload: row.payload,
        }))).digest('hex')
        || this.entries.has(row.key)
        || !row.steps || stepNames.some((step) => !stepStates.includes(row.steps[step]))
        || (row.groupId !== null && !jidPattern.test(row.groupId ?? '')))
        throw new Error('Invalid persisted group provisioning entry.');
      for (const step of stepNames) if (row.steps[step] === 'in_flight') row.steps[step] = 'uncertain';
      this.entries.set(row.key, row);
    }
    await this.persist();
  }

  persist() {
    this.persistPromise = this.persistPromise.catch(() => {}).then(async () => {
      await mkdir(dirname(this.path), { recursive: true });
      const temporary = `${this.path}.${process.pid}.${randomUUID()}.tmp`;
      const handle = await open(temporary, 'w', 0o600);
      try { await handle.writeFile(JSON.stringify([...this.entries.values()])); await handle.sync(); }
      finally { await handle.close(); }
      await rename(temporary, this.path);
      if (platform() !== 'win32') {
        const directory = await open(dirname(this.path), 'r');
        try { await directory.sync(); } finally { await directory.close(); }
      }
    });
    return this.persistPromise;
  }

  result(row) {
    const complete = stepNames.every((step) => ['confirmed', 'not_required'].includes(row.steps[step]));
    return { operationKey: row.operationKey, kind: row.kind, groupId: row.groupId,
      status: complete ? 'completed'
        : stepNames.some((step) => ['in_flight', 'uncertain'].includes(row.steps[step])) ? 'uncertain' : 'pending',
      steps: { ...row.steps }, inviteUrl: row.inviteUrl ?? null, memberCount: row.memberCount ?? null };
  }

  get(connectionId, operationKey) {
    if (!keyPattern.test(operationKey)) return null;
    const row = this.entries.get(`${connectionId}:${operationKey}`);
    return row ? this.result(row) : null;
  }

  /** Provider metadata is evidence, not a command. Picture uncertainty is never inferred away. */
  async reconcile(connectionId, operationKey, live) {
    const row = this.entries.get(`${connectionId}:${operationKey}`);
    if (!row || !row.groupId || live?.id !== row.groupId) return row ? this.result(row) : null;
    const evidence = { external: (row.kind === 'create' && live.id === row.groupId)
        || (row.kind === 'child' && live.id === row.groupId && live.linkedParent === row.payload.communityId),
      subject: live.subject === row.payload.groupName,
      description: String(live.desc ?? '') === row.payload.description,
      locked: typeof live.restrict === 'boolean' && live.restrict === (row.payload.accessMode === 'private'),
      announce: typeof live.announce === 'boolean' && live.announce === row.payload.adminOnly };
    let changed = false;
    for (const [step, confirmed] of Object.entries(evidence)) {
      // Never approve a step that was not yet attempted: it still needs fresh authorization.
      if (confirmed && ['in_flight', 'uncertain'].includes(row.steps[step])) {
        row.steps[step] = 'confirmed'; changed = true;
      }
    }
    if (['in_flight', 'uncertain'].includes(row.steps.metadata)
      && typeof live.inviteUrl === 'string' && /^https:\/\/chat\.whatsapp\.com\/[A-Za-z0-9_-]{8,64}$/.test(live.inviteUrl)
      && Array.isArray(live.participants)) {
      row.inviteUrl = live.inviteUrl; row.memberCount = live.participants.length;
      row.steps.metadata = 'confirmed'; changed = true;
    }
    if (changed) await this.persist();
    return this.result(row);
  }

  /** Explicit authorized execution alone may start a pending step. Unknown steps are never retried. */
  async execute(connectionId, operationKey, kind, payload, actions, allowed = async () => true) {
    if (!keyPattern.test(operationKey) || !['create', 'import', 'child', 'model'].includes(kind)
      || (['import', 'model'].includes(kind) && !jidPattern.test(payload.groupId ?? ''))
      || (kind === 'child' && !jidPattern.test(payload.communityId ?? '')))
      throw Object.assign(new Error('Invalid group provisioning identity.'), { statusCode: 422 });
    const key = `${connectionId}:${operationKey}`;
    const hash = createHash('sha256').update(JSON.stringify(stable({ connectionId, kind, payload }))).digest('hex');
    let row = this.entries.get(key);
    if (row && row.hash !== hash)
      throw Object.assign(new Error('Group operation identity has different parameters.'), { statusCode: 409 });
    if (this.running.has(key)) {
      if (this.running.get(key) !== hash)
        throw Object.assign(new Error('Concurrent group operation has different parameters.'), { statusCode: 409 });
      return row ? this.result(row) : { operationKey, kind, groupId: null, status: 'pending', steps: null,
        inviteUrl: null, memberCount: null };
    }
    this.running.set(key, hash);
    try {
      if (!row) {
        if (!await allowed()) throw Object.assign(new Error('Group operation is no longer authorized.'), { statusCode: 403 });
        row = { key, connectionId, operationKey, kind, hash, payload,
          groupId: ['import', 'model'].includes(kind) ? payload.groupId : null,
          steps: Object.fromEntries(stepNames.map((step) => [step,
            (['import', 'model'].includes(kind) && ['locked', 'announce'].includes(step))
              || (kind === 'model' && step === 'metadata') ? 'not_required'
              : (step === 'external' && ['import', 'model'].includes(kind)) || (step === 'subject' && ['create', 'child'].includes(kind))
              ? 'confirmed' : step === 'picture' && !payload.picturePath ? 'not_required' : 'pending'])) };
        this.entries.set(key, row);
        try { await this.persist(); } catch (error) { this.entries.delete(key); throw error; }
      }
      for (const step of stepNames) {
        if (['confirmed', 'not_required'].includes(row.steps[step])) continue;
        if (row.steps[step] !== 'pending') break;
        if (step !== 'external' && !row.groupId) break;
        if (!await allowed()) break;
        if (typeof actions[step] !== 'function') throw new Error(`Missing group service step: ${step}`);
        row.steps[step] = 'in_flight';
        await this.persist(); // Before the first provider call, including metadata reads.
        try {
          const answer = await actions[step](row.groupId);
          if (step === 'external') {
            if (!jidPattern.test(answer?.groupId ?? '')) throw new Error('Unconfirmed group creation.');
            row.groupId = answer.groupId;
          } else if (step === 'metadata') {
            if (typeof answer?.inviteUrl !== 'string'
              || !/^https:\/\/chat\.whatsapp\.com\/[A-Za-z0-9_-]{8,64}$/.test(answer.inviteUrl)
              || !Number.isSafeInteger(answer.memberCount) || answer.memberCount < 0)
              throw new Error('Unconfirmed group metadata.');
            row.inviteUrl = answer.inviteUrl; row.memberCount = answer.memberCount;
          }
          row.steps[step] = 'confirmed';
          await this.persist();
        } catch {
          row.steps[step] = 'uncertain';
          await this.persist();
          break;
        }
      }
      return this.result(row);
    } finally { this.running.delete(key); }
  }
}
