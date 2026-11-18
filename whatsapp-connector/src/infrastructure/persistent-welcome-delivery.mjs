import { createHash } from 'node:crypto';

/** Reuses the send ledger. Unknown deliveries never expire into a new attempt. */
export class PersistentWelcomeDelivery {
  constructor(ledger, retentionMs) { this.ledger = ledger; this.retentionMs = retentionMs; }

  async execute(connectionId, deliveryKey, payload, send, now = Date.now()) {
    const prefix = `welcome-${createHash('sha256').update(deliveryKey).digest('hex')}-`;
    const previous = [...this.ledger.entries.values()].filter(entry => entry.connectionId === connectionId
      && entry.kind === 'welcome' && entry.operationId.startsWith(prefix));
    // A transport failure or crash is not evidence that the previous send failed.
    if (previous.some(entry => entry.status !== 'sent'
      || Date.parse(entry.updatedAt) >= now - this.retentionMs)) return { sent: false, status: 'suppressed' };
    const generation = previous.reduce((maximum, entry) => Math.max(maximum,
      Number(entry.operationId.slice(prefix.length)) || 0), 0) + 1;
    const operationId = `${prefix}${generation}`;
    const entry = await this.ledger.execute(connectionId, 'welcome', operationId, payload, send);
    return { sent: entry.status === 'sent', status: entry.status, operationId };
  }
}
