import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { runInNewContext } from 'node:vm';
import {
  buildCommunityCreateContent,
  buildCommunityGroupCreationUpdateContent,
} from '../src/services/whatsapp/community/community-group-permissions.mjs';

const childTags = (content) => content[0].content.map((node) => node.tag);
const adminsCreate = childTags(buildCommunityCreateContent({
  subject: 'Teste admins',
  descriptionId: 'TESTADMINS01',
  groupCreationMode: 'admins',
}));
const anyoneCreate = childTags(buildCommunityCreateContent({
  subject: 'Teste anyone',
  descriptionId: 'TESTANYONE01',
  groupCreationMode: 'anyone',
}));

assert.equal(adminsCreate.includes('description'), false, 'empty description must omit the node');
assert.equal(childTags(buildCommunityCreateContent({ subject: 'Teste', body: '   ' })).includes('description'), false);
const described = buildCommunityCreateContent({ subject: 'Teste', body: 'Bem-vindo', descriptionId: 'TESTDESC0001' })[0].content;
assert.equal(described[0].tag, 'description');
assert.equal(described[0].content[0].content.toString('utf8'), 'Bem-vindo');
assert.equal(adminsCreate.includes('allow_non_admin_sub_group_creation'), false);
assert.equal(anyoneCreate.includes('allow_non_admin_sub_group_creation'), true);
assert.deepEqual(buildCommunityGroupCreationUpdateContent('admins'), [
  { tag: 'not_allow_non_admin_sub_group_creation', attrs: {} },
]);
assert.deepEqual(buildCommunityGroupCreationUpdateContent('anyone'), [
  { tag: 'allow_non_admin_sub_group_creation', attrs: {} },
]);

console.log('Community group permission builders: ok');
const source=await readFile(new URL('../src/connector/communities.mjs',import.meta.url),'utf8');
// A declaration ends where the next top-level one starts, exported or not.
const declarationEnd=(name,from)=>{const match=new RegExp(`\\n(?:export )?const ${name} =`).exec(source.slice(from));return match?from+match.index:-1;};
const begin=source.indexOf('const dispatchCommunityBaseSettings =');
const end=declarationEnd('updateWhatsAppCommunitySettings',begin);
const apply=runInNewContext(source.slice(begin,end)+'\ndispatchCommunityBaseSettings;', {readCommunityPermissionState:async()=>({locked:true,joinApproval:'on'})});
const calls=[];
await apply({socket:{query:async node=>{calls.push(node);},sendNode:()=>{throw new Error('Unacknowledged transport forbidden');}}},'120363400000000000@g.us',{announce:true,locked:false,joinApproval:'off'});
assert.equal(calls.length,2);
assert.ok(calls.every(node=>node.content.length===1));
assert.equal(calls[1].content[0].content[0].attrs.state,'off');
assert.equal(calls[1].content[0].content[0].tag,'community_join');
assert.ok(calls.every(node=>!Object.hasOwn(node.attrs,'id')),'SDK query assigns transport IDs');
assert.ok(calls.every(node=>!['announcement','not_announcement','create'].includes(node.content[0].tag)));
await apply({socket:{query:async()=>{throw new Error('Unchanged parent settings must not be transported');}}},'120363400000000000@g.us',{announce:true,locked:true,joinApproval:'on'});
await assert.rejects(apply({socket:{query:async()=>{throw new Error('Must not transport');}}},'120363400000000000@g.us',{announce:false,locked:false,joinApproval:'off'}),/policy is fixed/);
let attempts=0;
await assert.rejects(apply({socket:{query:async()=>{attempts++;throw new Error('uncertain');}}},'120363400000000000@g.us',{announce:true,locked:false,joinApproval:'off'}),/uncertain/);
assert.equal(attempts,1,'Uncertain setting must not be repeated or advance to the next setting');
const updateBegin=source.indexOf('const updateWhatsAppCommunitySettings =');
const updateEnd=declarationEnd('getWhatsAppGroupMetadata',updateBegin);
const update=runInNewContext(source.slice(updateBegin,updateEnd)+'\nupdateWhatsAppCommunitySettings;',{
  connectedSession:()=>({socket:{}}), assertCommunitySupport:()=>{},isValidCommunityId:()=>true,
});
await assert.rejects(update('controlled','120363400000000000@g.us',{
  announce:false,locked:false,memberAddMode:'admin_add',joinApproval:'off',groupCreationMode:'admins',
}),error=>error.statusCode===422);
const memberCalls=[];
const memberUpdate=runInNewContext(source.slice(updateBegin,updateEnd)+'\nupdateWhatsAppCommunitySettings;',{
  connectedSession:()=>({socket:{query:async node=>{memberCalls.push(node);return {attrs:{type:'result'}};}}}),
  assertCommunitySupport:()=>{},isValidCommunityId:()=>true,
  readCommunityPermissionState:async()=>({memberAddMode:'admin_add'}),
  dispatchCommunityBaseSettings:async()=>{},updateCommunityGroupCreationMode:async()=>({metadataConfirmed:true}),
  logger:{warn:()=>{throw new Error('Unexpected setting warning');}},setTimeout,clearTimeout,
});
await memberUpdate('controlled','120363400000000000@g.us',{
  announce:true,locked:false,memberAddMode:'all_member_add',joinApproval:'off',groupCreationMode:'admins',
});
assert.equal(memberCalls.length,0,'Group-chat member controls must not be sent to the Community parent');
await memberUpdate('controlled','120363400000000000@g.us',{
  announce:true,locked:false,memberAddMode:'admin_add',joinApproval:'off',groupCreationMode:'admins',
});
assert.equal(memberCalls.length,0,'No implicit child group or announcement mutations');
