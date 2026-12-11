import assert from 'node:assert/strict';

process.env.WHATSAPP_CONNECTOR_MEMBER_EVENT_CALLBACK_URL = 'http://127.0.0.1:1/callback';
process.env.WHATSAPP_CONNECTOR_API_TOKEN = 'fixture-api-token-used-only-by-this-test';
process.env.WHATSAPP_CONNECTOR_CALLBACK_TOKEN = 'fixture-callback-token-used-only-by-this-test';
const { processAutomationIncomingMessage } = await import('../src/connector/incoming.mjs');
const callbacks = [];
globalThis.fetch = async (_url, { body }) => {
  callbacks.push(JSON.parse(body).event);
  return new Response(null, { status: 204 });
};

const session = {
  connectionId: 'fixture',
  socket: {
    signalRepository: { lidMapping: { getPNForLID: async (lid) => lid === '1002@lid' ? '5511999990002:2@s.whatsapp.net' : null } },
    groupMetadata: async (jid) => jid === '1005@g.us' ? { linkedParent: '1006@g.us' } : {},
  },
};
for (const key of [
  { remoteJid: '1001@lid', remoteJidAlt: '5511999990001@s.whatsapp.net' },
  { remoteJid: '1002@lid' },
  { remoteJid: '1003@lid' },
  { remoteJid: '1004@g.us', participant: '1003@lid' },
  { remoteJid: '1005@g.us', participant: '1003@lid' },
  { remoteJid: 'status@broadcast' },
]) {
  await processAutomationIncomingMessage(session, { key: { ...key, id: 'fixture' }, message: { conversation: 'Fixture' } });
}

assert.deepEqual(callbacks.map(({ origin, targetJid, participantJid, communityId }) => [origin, targetJid, participantJid, communityId]), [
  ['private', '5511999990001@s.whatsapp.net', '5511999990001@s.whatsapp.net', null],
  ['private', '5511999990002@s.whatsapp.net', '5511999990002@s.whatsapp.net', null],
  ['private', '1003@lid', '1003@lid', null],
  ['groups', '1004@g.us', '1003@lid', null],
  ['communities', '1005@g.us', '1003@lid', '1006@g.us'],
]);
