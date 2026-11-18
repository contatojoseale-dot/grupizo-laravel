import assert from 'node:assert/strict';
import { sendCommunityAnnouncement } from '../src/services/whatsapp/community/send-community-announcement.mjs';

const jid = '120363400000000000@g.us';

const makeSocket = () => {
  const calls = { normal: [], relayed: [] };
  return {
    calls,
    user: { id: '5511999999999@s.whatsapp.net' },
    async groupMetadata() {
      return { isCommunityAnnounce: true };
    },
    async sendMessage(destination, content) {
      calls.normal.push({ destination, content });
      return {
        key: { id: 'NORMAL_TEST_MESSAGE' },
        message: { messageContextInfo: { messageSecret: Buffer.alloc(32) } },
      };
    },
    async relayMessage(destination, message, options) {
      calls.relayed.push({ destination, message, options });
      return options.messageId;
    },
  };
};

process.env.EXPERIMENTAL_DISABLE_COMMUNITY_REPLIES = 'false';
const normalSocket = makeSocket();
const normal = await sendCommunityAnnouncement({ sock: normalSocket, jid, text: 'Diagnóstico normal', disableReplies: true });
assert.equal(normal.mode, 'normal');
assert.equal(normal.hasMessageSecret, true);
assert.equal(normalSocket.calls.normal.length, 1);
assert.equal(normalSocket.calls.relayed.length, 0);

const checkpointSocket = makeSocket();
let checkpointPersisted = false;
checkpointSocket.sendMessage = async () => {
  assert.equal(checkpointPersisted, true, 'WhatsApp foi chamado antes do checkpoint persistente.');
  return { key: { id: 'CHECKPOINT_TEST_MESSAGE' }, message: {} };
};
await sendCommunityAnnouncement({ sock: checkpointSocket, jid, text: 'Teste de checkpoint',
  onBeforeSend: async () => { await Promise.resolve(); checkpointPersisted = true; } });
await assert.rejects(sendCommunityAnnouncement({ sock: checkpointSocket, jid, text: 'Não enviar',
  onBeforeSend: async () => { throw new Error('Falha de persistência'); } }), /Falha de persistência/);

const voiceBuffer = Buffer.from('OggSvoice-note-test');
const voiceSocket = makeSocket();
const voice = await sendCommunityAnnouncement({ sock: voiceSocket, jid, audio: voiceBuffer });
assert.equal(voice.mode, 'normal');
assert.equal(voiceSocket.calls.normal.length, 1);
assert.deepEqual(voiceSocket.calls.normal[0].content.audio, voiceBuffer);
assert.equal(voiceSocket.calls.normal[0].content.ptt, true);
assert.equal(voiceSocket.calls.normal[0].content.mimetype, 'audio/ogg; codecs=opus');

await assert.rejects(
  sendCommunityAnnouncement({ sock: makeSocket(), jid, text: 'Legenda proibida', audio: voiceBuffer }),
  /standalone voice note/i,
);

process.env.EXPERIMENTAL_DISABLE_COMMUNITY_REPLIES = 'true';
const experimentalSocket = makeSocket();
const experimental = await sendCommunityAnnouncement({ sock: experimentalSocket, jid, text: 'Diagnóstico experimental', disableReplies: true });
assert.equal(experimental.mode, 'experimental');
assert.equal(experimental.hasMessageSecret, false);
assert.equal(experimental.repliesProbablyDisabled, true);
assert.equal(experimentalSocket.calls.normal.length, 0);
assert.equal(experimentalSocket.calls.relayed.length, 1);
assert.equal(Boolean(experimentalSocket.calls.relayed[0].message.messageContextInfo?.messageSecret), false);

const onePixelPng = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Y9J6wAAAABJRU5ErkJggg==', 'base64');
const imageSocket = makeSocket();
imageSocket.waUploadToServer = async () => ({ mediaUrl: 'https://example.invalid/media', directPath: '/media' });
const image = await sendCommunityAnnouncement({
  sock: imageSocket,
  jid,
  text: 'Legenda experimental',
  image: onePixelPng,
  disableReplies: true,
});
assert.equal(image.mode, 'experimental');
assert.equal(image.hasMessageSecret, false);
assert.equal(image.repliesProbablyDisabled, true);
assert.equal(imageSocket.calls.relayed.length, 1);
assert.equal(imageSocket.calls.relayed[0].message.imageMessage?.caption, 'Legenda experimental');
assert.equal(Boolean(imageSocket.calls.relayed[0].message.messageContextInfo?.messageSecret), false);

const experimentalVoiceSocket = makeSocket();
experimentalVoiceSocket.waUploadToServer = async () => ({ mediaUrl: 'https://example.invalid/voice', directPath: '/voice' });
const experimentalVoice = await sendCommunityAnnouncement({
  sock: experimentalVoiceSocket,
  jid,
  audio: voiceBuffer,
  disableReplies: true,
});
assert.equal(experimentalVoice.mode, 'experimental');
assert.equal(experimentalVoice.hasMessageSecret, false);
assert.equal(experimentalVoiceSocket.calls.relayed.length, 1);
assert.equal(experimentalVoiceSocket.calls.relayed[0].message.audioMessage?.ptt, true);
assert.match(experimentalVoiceSocket.calls.relayed[0].message.audioMessage?.mimetype || '', /^audio\/ogg/);

const ordinaryGroupSocket = makeSocket();
ordinaryGroupSocket.groupMetadata = async () => ({ isCommunityAnnounce: false });
await assert.rejects(
  sendCommunityAnnouncement({ sock: ordinaryGroupSocket, jid, text: 'Não deve enviar' }),
  /not the native announcement group/i,
);

console.log('Community announcement sender checks passed.');
