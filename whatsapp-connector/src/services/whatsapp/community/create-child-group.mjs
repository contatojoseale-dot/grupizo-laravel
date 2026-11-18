import { getBinaryNodeChild, jidEncode } from '@whiskeysockets/baileys';

const groupJid = /^[0-9-]{8,96}@g\.us$/;

/** Single transport, following Baileys' communityCreateGroup wire contract.
 * The caller's durable ledger owns uncertainty and all subsequent provisioning.
 */
export async function createChildGroup(socket, payload) {
  if (!groupJid.test(payload.communityId || '')
      || !/^[a-f0-9]{32}$/.test(payload.creationKey || '')
      || typeof payload.groupName !== 'string' || !payload.groupName.trim()) {
    throw new Error('Invalid durable child-group creation identity or parent.');
  }
  const result = await socket.query({
    tag: 'iq', attrs: { type: 'set', xmlns: 'w:g2', to: '@g.us' },
    content: [{ tag: 'create', attrs: { subject: payload.groupName, key: payload.creationKey },
      content: [{ tag: 'linked_parent', attrs: { jid: payload.communityId } }] }],
  });
  const rawId = getBinaryNodeChild(result, 'group')?.attrs?.id;
  const id = typeof rawId === 'string' ? (rawId.includes('@') ? rawId : jidEncode(rawId, 'g.us')) : '';
  if (!groupJid.test(id)) throw new Error('WhatsApp did not return an observable child-group identity.');
  // Do not fetch metadata here: persist the returned identity before later GETs.
  return { id };
}
