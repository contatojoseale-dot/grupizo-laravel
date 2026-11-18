import assert from 'node:assert/strict';
import { mkdtemp, readdir, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { storeProfilePicture } from '../src/services/whatsapp/profile-picture-cache.mjs';

const directory = await mkdtemp(join(tmpdir(), 'grupizo-profile-picture-'));
const connectionId = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
const firstPicture = Buffer.concat([Buffer.from([0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a]), Buffer.from('first')]);
const secondPicture = Buffer.concat([Buffer.from([0xff, 0xd8, 0xff, 0xe0]), Buffer.from('second')]);

try {
  const first = await storeProfilePicture({ directory, connectionId, bytes: firstPicture });
  assert.equal(first.changed, true);
  assert.deepEqual(await readdir(directory), [first.filename]);

  const repeated = await storeProfilePicture({ directory, connectionId, bytes: firstPicture });
  assert.equal(repeated.changed, false);
  assert.deepEqual(await readdir(directory), [first.filename]);

  const second = await storeProfilePicture({ directory, connectionId, bytes: secondPicture });
  assert.equal(second.changed, true);
  assert.notEqual(second.filename, first.filename);
  assert.deepEqual(await readdir(directory), [second.filename]);

  await assert.rejects(
    storeProfilePicture({ directory, connectionId, bytes: Buffer.from('not-an-image') }),
    /Unsupported profile picture type/,
  );
  console.log('WHATSAPP_PROFILE_PICTURE_CACHE=PASS');
} finally {
  await rm(directory, { recursive: true, force: true });
}
