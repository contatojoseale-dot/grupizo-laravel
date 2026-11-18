// HTTP response helpers, API authentication and identifier validation (moved verbatim from server.mjs).
import { timingSafeEqual } from 'node:crypto';
import { apiToken } from './config.mjs';

export const sendJson = (response, statusCode, payload) => {
  response.writeHead(statusCode, {
    'Content-Type': 'application/json; charset=utf-8',
    'Cache-Control': 'no-store',
    'X-Content-Type-Options': 'nosniff',
  });
  response.end(JSON.stringify(payload));
};
export const isAuthorized = (request) => {
  const authorization = request.headers.authorization ?? '';
  const suppliedToken = authorization.startsWith('Bearer ') ? authorization.slice(7) : '';
  if (suppliedToken.length !== apiToken.length) return false;
  return timingSafeEqual(Buffer.from(suppliedToken), Buffer.from(apiToken));
};
export const isValidConnectionId = (connectionId) => /^[A-Za-z0-9_-]{1,64}$/.test(connectionId);
export const isValidGroupId = (groupId) => /^[0-9-]{8,96}@g\.us$/.test(groupId);
export const isValidCommunityId = (communityId) => isValidGroupId(communityId);
export const isValidDirectJid = (jid) => /^[0-9A-Za-z._-]{1,128}@(s\.whatsapp\.net|lid)$/.test(jid);
export const isValidCreationKey = (value) => /^[a-f0-9]{32}$/.test(value);
