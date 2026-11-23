import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { createServer } from 'node:http';
import { cp, mkdir, mkdtemp, readFile, rm, symlink, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
if(process.env.MCP_ISOLATED_CONNECTOR_TEST!=='1')throw new Error('Isolated connector test only');
const dependencies=process.env.MCP_CONNECTOR_DEPENDENCIES;
if(!dependencies)throw new Error('Missing isolated connector dependencies');
const root=await mkdtemp(join(tmpdir(),'grupizo-blacklist-restart-'));
const connector=join(root,'whatsapp-connector');
const token='blacklist-test-'+ 'a'.repeat(48);
const connection='blacklist-fixture';const group='123456789012@g.us';const participant='5511999999999@s.whatsapp.net';
const id='mcp-blocklist-'+ 'b'.repeat(48);
let child;let stub;let posts=0;let absent=false;let release;let allowed=true;
const wait=async check=>{const end=Date.now()+15000;while(Date.now()<end){try{if(await check())return;}catch{}await new Promise(r=>setTimeout(r,25));}throw new Error('Checkpoint timed out');};
const listen=async server=>{await new Promise(r=>server.listen(0,'127.0.0.1',r));return server.address().port;};
const stop=async()=>{if(!child)return;const exited=new Promise(r=>child.once('exit',r));child.kill('SIGKILL');await exited;child=undefined;};
try {
  await mkdir(connector,{recursive:true});
  await cp(resolve(dirname(fileURLToPath(import.meta.url)),'../src'),join(connector,'src'),{recursive:true});
  await symlink(dependencies,join(connector,'node_modules'),'dir');await writeFile(join(connector,'package.json'),'{"type":"module"}');
  stub=createServer(async(request,response)=>{
    response.setHeader('Content-Type','application/json');
    if(request.url==='/guard'){response.end(JSON.stringify({allowed}));return;}
    if(request.url==='/remove'){posts++;await new Promise(r=>{release=r;});response.end('[{"status":"200"}]');return;}
    response.end(JSON.stringify({id:group,participants:absent?[]:[{id:participant}]}));
  });
  const stubPort=await listen(stub);
  const probe=createServer();const port=await listen(probe);await new Promise(r=>probe.close(r));
  const file=join(connector,'src/connector/state.mjs');const source=await readFile(file,'utf8');const anchor='const sessions = new Map();';
  assert.equal(source.split(anchor).length,2);
  // Provider writes only reach a local controlled barrier. No real WhatsApp session.
  await writeFile(file,source.replace(anchor,`${anchor}\nsessions.set(${JSON.stringify(connection)},{status:'connected',socket:{
    groupFetchAllParticipating:async()=>({${JSON.stringify(group)}:await (await fetch('http://127.0.0.1:${stubPort}/metadata')).json()}),
    groupMetadata:async()=>await (await fetch('http://127.0.0.1:${stubPort}/metadata')).json(),
    groupParticipantsUpdate:async()=>await (await fetch('http://127.0.0.1:${stubPort}/remove',{method:'POST'})).json()
  }});`));
  const start=()=>spawn(process.execPath,['src/server.mjs'],{cwd:connector,stdio:'ignore',env:{...process.env,
    WHATSAPP_AUTH_DIR:join(root,'auth'),WHATSAPP_CONNECTOR_API_TOKEN:token,WHATSAPP_CONNECTOR_CALLBACK_TOKEN:token,
    WHATSAPP_CONNECTOR_PORT:String(port),WHATSAPP_CONNECTOR_HOST:'127.0.0.1',REDIS_URL:'',WHATSAPP_REQUIRE_REDIS_LOCKS:'false',
    WHATSAPP_CONNECTOR_DISPATCH_GUARD_URL:`http://127.0.0.1:${stubPort}/guard`}});
  const call=(method='GET',operation=id)=>fetch(`http://127.0.0.1:${port}/blacklist/enforcements${method==='GET'?'/'+operation:''}`,{
    method,headers:{Authorization:`Bearer ${token}`,'Content-Type':'application/json'},signal:AbortSignal.timeout(5000),
    body:method==='GET'?undefined:JSON.stringify({operationId:operation,connectionIds:[connection],participantJid:participant})});
  child=start();await wait(async()=> (await call()).status===404);
  const responses=await Promise.all([call('POST'),call('POST')]);assert.deepEqual(responses.map(r=>r.status),[202,202]);
  await wait(()=>posts===1);
  assert.equal((await (await call()).json()).uncertainGroups,1);
  await stop();if(release)release();
  child=start();await wait(async()=> (await call()).ok);
  const restored=await (await call()).json();assert.equal(restored.status,'uncertain');assert.equal(posts,1);
  await call('POST');await new Promise(r=>setTimeout(r,100));assert.equal(posts,1,'Restart/replay repeated removal');
  absent=true;
  // O POST repetido dispara uma execução em segundo plano; enquanto ela roda, o GET não reconcilia (por segurança).
  // Espera a reconciliação em vez de supor que 100 ms bastam num runner lento.
  await wait(async()=> (await (await call()).json()).status==='completed');assert.equal(posts,1,'Status performed another removal');
  allowed=false;const denied='mcp-blocklist-'+ 'c'.repeat(48);await call('POST',denied);
  await wait(async()=> (await (await call('GET',denied)).json()).status==='held');assert.equal(posts,1);
  console.log('Blacklist connector: two requests, process kill, persistent target, GET-only evidence and disabled guard OK');
} finally {
  if(release)release();await stop();if(stub)await new Promise(r=>stub.close(r));
  if(!root.startsWith(join(tmpdir(),'grupizo-blacklist-restart-')))throw new Error('Unsafe cleanup');
  await rm(root,{recursive:true,force:true});
}
