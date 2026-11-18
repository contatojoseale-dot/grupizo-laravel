import assert from 'node:assert/strict';
import {assertCommunitySocketSupport} from '../src/services/whatsapp/community/community-group-permissions.mjs';
let calls=0;
assert.doesNotThrow(()=>assertCommunitySocketSupport({query:()=>{calls++;},groupMetadata:()=>{calls++;}}));
assert.throws(()=>assertCommunitySocketSupport({communityCreate(){},communityCreateGroup(){},communityMetadata(){}}));
assert.throws(()=>assertCommunitySocketSupport({query(){}}));
assert.equal(calls,0);
console.log('Community capabilities: shared query/metadata support accepted; incomplete sockets denied without transport');
