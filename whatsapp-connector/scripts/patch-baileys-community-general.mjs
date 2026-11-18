/**
 * Keeps our small Baileys compatibility patches after `npm install`.
 *
 * Baileys currently always emits both `create_general_chat` and
 * `allow_non_admin_sub_group_creation` when creating a Community. Grupizo needs
 * opt-in versions of those presence-based fields. This script patches only the
 * installed build and declarations; it is intentionally idempotent.
 *
 * Baileys 7 also drops the notification `notify` value before emitting some
 * participant events. That value is the remote user's WhatsApp push name, so
 * preserve it only when the actor and affected participant are the same user
 * (a person joining by link). This avoids attributing an admin's name to a
 * member that the admin added.
 *
 * The legacy `libsignal` dependency logs complete SessionEntry objects while
 * rotating sessions. Those objects contain ratchet material, so keep only
 * non-sensitive lifecycle text in stdout.
 */
import { readFile, writeFile } from 'node:fs/promises';
import { resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const connectorRoot = resolve(fileURLToPath(new URL('..', import.meta.url)));
const baileysLibRoot = resolve(connectorRoot, 'node_modules', '@whiskeysockets', 'baileys', 'lib');
const baileysRoot = resolve(baileysLibRoot, 'Socket');
const libsignalRoot = resolve(connectorRoot, 'node_modules', 'libsignal', 'src');

const replaceOnce = async (relativePath, before, after) => {
  const path = resolve(baileysRoot, relativePath);
  const source = await readFile(path, 'utf8');
  if (source.includes(after)) return;
  if (!source.includes(before)) {
    throw new Error(`Unexpected Baileys source in ${relativePath}; review the Community patch before updating Baileys.`);
  }
  await writeFile(path, source.replace(before, after), 'utf8');
};

const replaceLibOnce = async (relativePath, before, after) => {
  const path = resolve(baileysLibRoot, relativePath);
  const source = await readFile(path, 'utf8');
  if (source.includes(after)) return;
  if (!source.includes(before)) {
    throw new Error(`Unexpected Baileys source in ${relativePath}; review the contact-name patch before updating Baileys.`);
  }
  await writeFile(path, source.replace(before, after), 'utf8');
};

const replaceSignalOnce = async (relativePath, before, after) => {
  const path = resolve(libsignalRoot, relativePath);
  const source = await readFile(path, 'utf8');
  if (source.includes(after)) return;
  if (!source.includes(before)) {
    throw new Error(`Unexpected libsignal source in ${relativePath}; review the session-log patch before updating dependencies.`);
  }
  await writeFile(path, source.replace(before, after), 'utf8');
};

await replaceOnce(
  'communities.js',
  `communityCreate: async (subject, body) => {`,
  `communityCreate: async (subject, body, options = {}) => {`,
);
await replaceOnce(
  'communities.js',
  `                        {
                            tag: 'allow_non_admin_sub_group_creation',
                            attrs: {}
                        },`,
  `                        ...(options.allowNonAdminSubGroupCreation === true ? [{
                                tag: 'allow_non_admin_sub_group_creation',
                                attrs: {}
                            }] : []),`,
);
await replaceOnce(
  'communities.js',
  `                        {\n                            tag: 'create_general_chat',\n                            attrs: {}\n                        }`,
  `                        ...(options.createGeneralChat !== false ? [{\n                                tag: 'create_general_chat',\n                                attrs: {}\n                            }] : [])`,
);
await replaceOnce(
  'communities.d.ts',
  'communityCreate: (subject: string, body: string) => Promise<GroupMetadata | null>;',
  'communityCreate: (subject: string, body: string, options?: { createGeneralChat?: boolean; allowNonAdminSubGroupCreation?: boolean; }) => Promise<GroupMetadata | null>;',
);
await replaceOnce(
  'index.d.ts',
  'communityCreate: (subject: string, body: string) => Promise<import("../index.js").GroupMetadata | null>;',
  'communityCreate: (subject: string, body: string, options?: { createGeneralChat?: boolean; allowNonAdminSubGroupCreation?: boolean; }) => Promise<import("../index.js").GroupMetadata | null>;',
);

await replaceOnce(
  'messages-recv.js',
  `                    const msg = await processNotification(node);
                    if (msg) {`,
  `                    const msg = await processNotification(node);
                    if (msg) {
                        // Preserve the WhatsApp push name carried by group/join notifications.
                        msg.pushName ||= node.attrs.notify;`,
);

await replaceLibOnce(
  'Utils/process-message.js',
  `            case WAMessageStubType.GROUP_PARTICIPANT_ADD_REQUEST_JOIN:
                participants = message.messageStubParameters.map((a) => JSON.parse(a)) || [];
                if (participantsIncludesMe()) {`,
  `            case WAMessageStubType.GROUP_PARTICIPANT_ADD_REQUEST_JOIN:
                participants = message.messageStubParameters.map((a) => JSON.parse(a)) || [];
                if (participants.length === 1 && message.pushName) {
                    const affectedJids = [participants[0].id, participants[0].phoneNumber, participants[0].lid].filter(Boolean);
                    const actorJids = [message.key.participant, message.key.participantAlt].filter(Boolean);
                    if (affectedJids.some((affected) => actorJids.some((actor) => areJidsSameUser(affected, actor)))) {
                        participants[0].notify = message.pushName;
                    }
                }
                if (participantsIncludesMe()) {`,
);

await replaceSignalOnce(
  'session_record.js',
  `        const baseKey = this.indexInfo && this.indexInfo.baseKey &&
            this.indexInfo.baseKey.toString('base64');
        return \`<SessionEntry [baseKey=\${baseKey}]>\`;`,
  `        return '<SessionEntry [redacted]>';`,
);
await replaceSignalOnce(
  'session_record.js',
  `            console.warn("Session already closed", session);`,
  `            console.warn("Signal session already closed");`,
);
await replaceSignalOnce(
  'session_record.js',
  `        console.info("Closing session:", session);`,
  `        console.info("Closing Signal session");`,
);
await replaceSignalOnce(
  'session_record.js',
  `        console.info("Opening session:", session);`,
  `        console.info("Opening Signal session");`,
);
await replaceSignalOnce(
  'session_record.js',
  `                console.info("Removing old closed session:", oldestSession);`,
  `                console.info("Removing old closed Signal session");`,
);
