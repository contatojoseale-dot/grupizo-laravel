import { DisconnectReason } from '@whiskeysockets/baileys';

/**
 * Motivos que invalidam de fato a sessão e exigem intervenção do usuário.
 * Quedas de rede, timeout e indisponibilidade do WhatsApp são recuperáveis.
 */
const terminalDisconnectCodes = new Set([
  DisconnectReason.loggedOut,
  DisconnectReason.badSession,
  DisconnectReason.connectionReplaced,
  DisconnectReason.multideviceMismatch,
  DisconnectReason.forbidden,
]);

export const shouldReconnectWhatsApp = ({ disconnectCode, registered }) => {
  if (disconnectCode === DisconnectReason.restartRequired) return true;
  return registered === true && !terminalDisconnectCodes.has(disconnectCode);
};

export const isTerminalWhatsAppDisconnect = ({ disconnectCode, registered }) => (
  !shouldReconnectWhatsApp({ disconnectCode, registered })
);
