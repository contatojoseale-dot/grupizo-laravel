const connectionId = process.env.WHATSAPP_CONNECTION_ID ?? '';
const announcementJid = process.env.COMMUNITY_ANNOUNCEMENT_JID ?? '';
const communityJid = process.env.COMMUNITY_JID ?? '';
const imagePath = process.env.CAMPAIGN_MESSAGE_IMAGE_PATH ?? '';
const apiToken = process.env.WHATSAPP_CONNECTOR_API_TOKEN ?? '';
const port = process.env.WHATSAPP_CONNECTOR_PORT ?? '3333';
const text = process.argv.slice(2).join(' ').trim() || 'Teste de anúncio experimental';

if (!/^[A-Za-z0-9_-]{1,64}$/.test(connectionId)) throw new Error('Set WHATSAPP_CONNECTION_ID before running this diagnostic.');
if (!/^[0-9-]{8,96}@g\.us$/.test(announcementJid) && !/^[0-9-]{8,96}@g\.us$/.test(communityJid)) {
  throw new Error('Set COMMUNITY_ANNOUNCEMENT_JID or COMMUNITY_JID before running this diagnostic.');
}
if (apiToken.length < 32) throw new Error('WHATSAPP_CONNECTOR_API_TOKEN is missing or invalid.');

const response = await fetch(`http://127.0.0.1:${port}/connections/${encodeURIComponent(connectionId)}/community-announcements`, {
  method: 'POST',
  headers: {
    Authorization: `Bearer ${apiToken}`,
    'Content-Type': 'application/json',
  },
  body: JSON.stringify({
    ...(announcementJid !== '' ? { jid: announcementJid } : { communityId: communityJid }),
    text,
    ...(imagePath !== '' ? { imagePath } : {}),
    disableReplies: true,
  }),
});

const payload = await response.json().catch(() => ({}));
if (!response.ok) throw new Error(typeof payload.error === 'string' ? payload.error : `Connector returned HTTP ${response.status}.`);

// Intentionally print only the safe diagnostic fields returned by the service.
console.log(JSON.stringify(payload, null, 2));
