import { createHash, randomUUID } from 'node:crypto';
import { mkdir, open, readFile, rename } from 'node:fs/promises';
import { dirname } from 'node:path';
import { platform } from 'node:os';

/** Durable panel batch. Each delivery is independently fenced by the direct-send ledger. */
export class PersistentContactBroadcastLedger {
  constructor(path, directLedger) {
    this.path = path; this.directLedger = directLedger;
    this.entries = new Map(); this.persistPromise = Promise.resolve(); this.running = new Set();
  }

  async restore() {
    let rows;
    try { rows = JSON.parse(await readFile(this.path, 'utf8')); }
    catch (error) { if (error?.code === 'ENOENT') return; throw error; }
    if (!Array.isArray(rows)) throw new Error('Invalid contact batch ledger.');
    for (const row of rows) {
      if (!row || !/^[a-f0-9]{32}$/.test(row.id ?? '') || typeof row.connectionId !== 'string'
        || !Array.isArray(row.recipients) || typeof row.message !== 'string'
        || row.hash !== createHash('sha256').update(JSON.stringify([row.connectionId,row.recipients,row.message])).digest('hex')
        || !Array.isArray(row.results) || row.results.some(result => !row.recipients.includes(result.phone))
        || new Set(row.results.map(result=>result.phone)).size!==row.results.length
        || this.entries.has(`${row.connectionId}:${row.id}`))
        throw new Error('Invalid persisted contact batch.');
      if (row.status === 'sending') row.status = 'queued';
      this.entries.set(`${row.connectionId}:${row.id}`, row);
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

  summary(row) {
    return { id: row.id, connectionId: row.connectionId, status: row.status,
      requested: row.recipients.length, sent: row.results.filter(result => result.status === 'sent').length,
      failed: row.results.filter(result => ['failed','unavailable'].includes(result.status)).length,
      unconfirmed: row.results.filter(result => result.status === 'unconfirmed').length,
      createdAt: row.createdAt, completedAt: row.completedAt };
  }

  get(connectionId,id) {
    const row = this.entries.get(`${connectionId}:${id}`);
    return row ? this.summary(row) : null;
  }

  async enqueue(connectionId,id,recipients,message) {
    if (!/^[a-f0-9]{32}$/.test(id) || !Array.isArray(recipients) || recipients.length<1 || recipients.length>1000
      || !recipients.every(phone => typeof phone === 'string' && /^[0-9]{10,15}$/.test(phone))
      || new Set(recipients).size!==recipients.length
      || typeof message !== 'string' || message.length<1 || message.length>4000)
      throw Object.assign(new Error('Invalid contact batch identity or parameters.'),{statusCode:422});
    const key=`${connectionId}:${id}`;
    const hash=createHash('sha256').update(JSON.stringify([connectionId,recipients,message])).digest('hex');
    const existing=this.entries.get(key);
    if (existing) {
      if (existing.hash!==hash) throw Object.assign(new Error('Contact batch identity changed.'),{statusCode:409});
      return this.summary(existing);
    }
    const row={id,connectionId,recipients,message,hash,status:'queued',results:[],
      createdAt:new Date().toISOString(),completedAt:null};
    this.entries.set(key,row);
    try { await this.persist(); } catch(error) { this.entries.delete(key); throw error; }
    return this.summary(row);
  }

  async run(connectionId,id,resolveRecipient,send) {
    const key=`${connectionId}:${id}`,row=this.entries.get(key);
    if (!row) throw new Error('Contact batch missing.');
    if (this.running.has(key) || !['queued','sending'].includes(row.status)) return this.summary(row);
    this.running.add(key);
    try {
      row.status='sending'; await this.persist();
      const results=new Map(row.results.map(result=>[result.phone,result]));
      for (const phone of row.recipients) {
        if (results.has(phone)) continue;
        let result;
        try {
          const recipient=await resolveRecipient(phone);
          if (!recipient?.jid) result={phone,status:'unavailable'};
          else {
            const operationId=`contact-${createHash('sha256').update(JSON.stringify([id,phone])).digest('hex').slice(0,48)}`;
            const receipt=await this.directLedger.execute(connectionId,'contact_batch',operationId,
              {jid:recipient.jid,phone,message:row.message},() => send(recipient.jid,row.message));
            result={phone,status:receipt.status==='sent'?'sent':'unconfirmed',messageId:receipt.messageId};
          }
        } catch { result={phone,status:'unconfirmed'}; }
        row.results.push(result); results.set(phone,result); await this.persist();
      }
      row.status=row.results.some(result=>result.status==='unconfirmed')?'unconfirmed'
        :row.results.some(result=>result.status==='unavailable')?'partially_completed':'completed';
      row.completedAt=new Date().toISOString();await this.persist();
      return this.summary(row);
    } finally { this.running.delete(key); }
  }
}
