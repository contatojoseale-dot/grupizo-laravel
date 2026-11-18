// Validation of broadcast and poll payloads (moved verbatim from server.mjs).
import { resolve } from 'node:path';
import { MAX_BROADCAST_RECIPIENTS } from './config.mjs';
import { isValidCommunityId } from './util.mjs';
import { normalizeCampaignMessageImagePath, normalizeCampaignVoiceNotePath, sanitizeCampaignMessage } from './media.mjs';

export const broadcastPause = (milliseconds) => new Promise((resolve) => setTimeout(resolve, milliseconds));
const validatePoll = (poll) => {
  if (poll === undefined || poll === null) return null;
  if (!poll || typeof poll !== 'object' || Array.isArray(poll)) {
    const error = new Error('Invalid poll.');
    error.statusCode = 422;
    throw error;
  }
  const question = typeof poll.question === 'string' ? poll.question.trim() : '';
  const options = Array.isArray(poll.options)
    ? poll.options.map((option) => typeof option === 'string' ? option.trim() : '')
    : [];
  const selectableCount = Number(poll.selectableCount);
  const normalizedKeys = options.map((option) => option.toLocaleLowerCase());
  if (question === '' || [...question].length > 255 || /[\u0000-\u0008\u000B\u000C\u000E-\u001F\u007F]/u.test(question)
      || options.length < 2 || options.length > 12
      || options.some((option) => option === '' || [...option].length > 100 || /[\u0000-\u0008\u000B\u000C\u000E-\u001F\u007F]/u.test(option))
      || new Set(normalizedKeys).size !== options.length
      || !Number.isInteger(selectableCount) || selectableCount < 1 || selectableCount > options.length) {
    const error = new Error('Invalid poll.');
    error.statusCode = 422;
    throw error;
  }
  return { question, options, selectableCount };
};
export const validateBroadcast = ({ communityIds, message, imagePath, audioPath, disableReplies, poll, routes }) => {
  if (!Array.isArray(communityIds)) {
    const error = new Error('Invalid broadcast recipients.');
    error.statusCode = 422;
    throw error;
  }
  const uniqueCommunityIds = [...new Set(communityIds.filter((communityId) => typeof communityId === 'string' && isValidCommunityId(communityId)))];
  if (uniqueCommunityIds.length === 0 || uniqueCommunityIds.length !== communityIds.length || uniqueCommunityIds.length > MAX_BROADCAST_RECIPIENTS) {
    const error = new Error('Invalid broadcast recipients.');
    error.statusCode = 422;
    throw error;
  }
  const normalizedPoll = validatePoll(poll);
  const normalizedImagePath = normalizeCampaignMessageImagePath(imagePath);
  const normalizedAudioPath = normalizeCampaignVoiceNotePath(audioPath);
  const normalizedMessage = typeof message === 'string' ? message.trim() : '';
  if (normalizedPoll && (normalizedImagePath !== null || normalizedAudioPath !== null)) {
    const error = new Error('Polls do not support media.');
    error.statusCode = 422;
    throw error;
  }
  if (normalizedAudioPath !== null && (normalizedImagePath !== null || normalizedMessage !== '')) {
    const error = new Error('A campaign voice note must be sent without text or image.');
    error.statusCode = 422;
    throw error;
  }
  return {
    communityIds: uniqueCommunityIds,
    message: normalizedPoll?.question ?? (normalizedAudioPath === null
      ? sanitizeCampaignMessage(message, normalizedImagePath, 'Invalid broadcast message.')
      : ''),
    imagePath: normalizedImagePath,
    audioPath: normalizedAudioPath,
    disableReplies: normalizedPoll ? false : disableReplies === true,
    poll: normalizedPoll,
    routes,
  };
};
