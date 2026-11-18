import assert from 'node:assert/strict';
import { mkdtemp, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { spawnSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import { PersistentDirectSendLedger } from '../src/infrastructure/persistent-direct-send-ledger.mjs';
import { PersistentContactBroadcastLedger } from '../src/infrastructure/persistent-contact-broadcast-ledger.mjs';

const phones=['5511999999999','5511888888888'];
const id='a'.repeat(32),connection='test-contact';
if(process.argv[2]==='--crash') {
  const direct=new PersistentDirectSendLedger(process.argv[3]);
  const batch=new PersistentContactBroadcastLedger(process.argv[4],direct);
  await batch.enqueue(connection,id,phones,'Controlled text');
  await batch.run(connection,id,async phone=>({jid:`${phone}@s.whatsapp.net`}),async()=>{process.exit(0)});
  throw new Error('Expected process exit during provider effect');
}
const directory=await mkdtemp(join(tmpdir(),'contact-batch-'));
try {
  const directPath=join(directory,'direct.json'),batchPath=join(directory,'batch.json');
  const child=spawnSync(process.execPath,[fileURLToPath(import.meta.url),'--crash',directPath,batchPath],{encoding:'utf8'});
  assert.equal(child.status,0,child.stderr);
  const direct=new PersistentDirectSendLedger(directPath);await direct.restore();
  const batch=new PersistentContactBroadcastLedger(batchPath,direct);await batch.restore();
  assert.equal(batch.get(connection,id).status,'queued');
  let sends=0;
  const resolve=async phone=>({jid:`${phone}@s.whatsapp.net`});
  const send=async()=>{sends++;return {messageId:`message-${sends}`}};
  const results=await Promise.all([batch.run(connection,id,resolve,send),batch.run(connection,id,resolve,send)]);
  assert.equal(sends,1); // First destination was ambiguous before the actual process exit.
  assert.equal(results[0].unconfirmed,1);
  assert.equal(batch.get(connection,id).status,'unconfirmed');
  await batch.enqueue(connection,id,phones,'Controlled text');
  await assert.rejects(batch.enqueue(connection,id,phones,'Changed'),/identity changed/);
  const newDirect=new PersistentDirectSendLedger(directPath);await newDirect.restore();
  const newBatch=new PersistentContactBroadcastLedger(batchPath,newDirect);await newBatch.restore();
  await newBatch.run(connection,id,resolve,send);
  assert.equal(sends,1);
  assert.equal(newBatch.get(connection,id).unconfirmed,1);
  console.log('Contact batch: committed operation, process exit during send, concurrent recovery and no repeat of uncertain destination OK');
} finally {await rm(directory,{recursive:true,force:true});}
