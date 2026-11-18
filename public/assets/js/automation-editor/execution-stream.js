const eventTypes = ['execution.queued', 'execution.started', 'execution.finished', 'execution.failed', 'execution.waiting', 'execution.resumed', 'execution.cancelled', 'node.started', 'node.finished', 'node.failed', 'node.waiting', 'node.skipped'];

/** Stream SSE reconectável. eventId torna os updates idempotentes. */
export class ExecutionStream {
  constructor(meta, onEvent) { this.meta = meta; this.onEvent = onEvent; this.source = null; this.seen = new Set(); }
  start(executionId) {
    this.stop(); this.seen.clear();
    const url = `/api/automation-execution-stream.php?automation_id=${encodeURIComponent(this.meta.automationId)}&execution_id=${encodeURIComponent(executionId)}`;
    this.source = new EventSource(url, { withCredentials: true });
    eventTypes.forEach((type) => this.source.addEventListener(type, (message) => {
      let payload; try { payload = JSON.parse(message.data); } catch { return; }
      const eventId = String(message.lastEventId || payload.eventId || ''); if (eventId && this.seen.has(eventId)) return;
      if (eventId) { this.seen.add(eventId); if (this.seen.size > 1500) this.seen.delete(this.seen.values().next().value); }
      this.onEvent?.({ ...payload, type });
    }));
    return this;
  }
  stop() { this.source?.close(); this.source = null; }
}
