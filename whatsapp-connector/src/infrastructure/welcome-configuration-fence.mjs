import { createHash } from 'node:crypto';
import { basename } from 'node:path';

// PHP and Node mount the shared storage volume at different absolute roots;
// hash only the unique managed basename for image paths so both sides agree.
const canonical = (value, parentKey = null) => Array.isArray(value) ? value.map((item) => canonical(item))
  : value && typeof value === 'object' ? Object.fromEntries(Object.keys(value).sort().map((key) => [key, canonical(value[key], key)]))
    : (typeof value === 'string' && (parentKey === 'privateImagePath' || parentKey === 'fullImagePath') ? basename(value) : value);
export const welcomeConfigurationFingerprint = (rules) => createHash('sha256').update(JSON.stringify(canonical(rules))).digest('hex');
const refused = (message, code = 409) => Object.assign(new Error(message), { statusCode: code });

/** Configuration is never replayed by GET. The generation is persisted with the rules. */
export class WelcomeConfigurationFence {
  constructor({ read, write, persist, allowed }) {
    this.read = read; this.write = write; this.persist = persist; this.allowed = allowed;
    this.revisions = new Map(); this.pending = new Set(); this.uncertain = new Set();
    this.queue = Promise.resolve();
  }
  snapshot() { return [...this.revisions.entries()]; }
  restore(entries) {
    for (const [connection, revision] of entries ?? []) {
      if (typeof connection === 'string' && Number.isSafeInteger(revision) && revision > 0) this.revisions.set(connection, revision);
    }
  }
  state(connection) {
    return { configurationRevision: this.revisions.get(connection) ?? 0,
      configurationPending: this.pending.has(connection), configurationUncertain: this.uncertain.has(connection) };
  }
  apply(connection, rules, revision, hash) {
    const work = this.queue.catch(() => {}).then(async () => {
      if (!Number.isSafeInteger(revision) || revision < 1 || typeof hash !== 'string'
        || hash !== welcomeConfigurationFingerprint(rules)) throw refused('Invalid welcome configuration fence.', 422);
      // Check the current database generation even after restart with an older disk snapshot.
      if (!await this.allowed(connection, revision, hash)) throw refused('Welcome configuration no longer authorized.');
      const current = this.revisions.get(connection) ?? 0;
      if (revision < current) throw refused('Stale welcome configuration.');
      if (revision === current) {
        if (this.uncertain.has(connection) || hash !== welcomeConfigurationFingerprint(this.read(connection))) {
          throw refused('Welcome configuration requires reconciliation.');
        }
        return this.state(connection);
      }
      this.pending.add(connection);
      this.revisions.set(connection, revision);
      this.write(connection, rules);
      try {
        await this.persist();
        this.uncertain.delete(connection);
      } catch (error) {
        // The atomic rename may have completed. Do not repeat the write or claim durability.
        this.uncertain.add(connection);
        throw error;
      } finally { this.pending.delete(connection); }
      return this.state(connection);
    });
    this.queue = work;
    return work;
  }
}
