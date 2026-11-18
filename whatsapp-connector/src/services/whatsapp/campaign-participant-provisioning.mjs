const defaultWait = (milliseconds) => new Promise((resolve) => setTimeout(resolve, milliseconds));

const normalizedMessage = (error) => String(error?.message ?? error ?? '').toLowerCase();

export const isCampaignProvisioningRateLimit = (error) => {
  const statusCode = Number(error?.statusCode ?? error?.output?.statusCode ?? error?.response?.status ?? 0);
  const message = normalizedMessage(error);
  return statusCode === 429
    || message.includes('rate-overlimit')
    || message.includes('rate limit')
    || message.includes('too many requests')
    || /(^|\D)429(\D|$)/u.test(message);
};

export const campaignInviteCode = (inviteUrl) => {
  if (typeof inviteUrl !== 'string') return null;
  const match = inviteUrl.trim().match(/^https:\/\/chat\.whatsapp\.com\/([A-Za-z0-9_-]{8,64})$/u);
  return match?.[1] ?? null;
};

const errorCode = (error) => {
  if (isCampaignProvisioningRateLimit(error)) return 'rate_limit';
  const message = normalizedMessage(error);
  if (message.includes('forbidden') || message.includes('not-authorized')) return 'destination_inaccessible';
  if (message.includes('full') || message.includes('capacity')) return 'capacity_reached';
  if (message.includes('invite')) return 'invite_unavailable';
  if (message.includes('bad-request')) return 'provider_rejected';
  return 'not_confirmed';
};

const attemptWithRateLimitWait = async (operation, wait, retryDelayMs) => {
  try {
    return await operation();
  } catch (error) {
    if (!isCampaignProvisioningRateLimit(error)) throw error;
    await wait(retryDelayMs);
    return operation();
  }
};

/**
 * Provision one participant across multiple WhatsApp destinations without
 * bursting provider mutations. A failed administrator add falls back to the
 * participant accepting the stored invite, followed by administrator promotion.
 */
export const provisionCampaignParticipantTargets = async ({
  targets,
  provisionByAdministrator,
  joinByParticipant,
  promoteByAdministrator,
  verifyParticipant = null,
  wait = defaultWait,
  targetIntervalMs = 4_000,
  retryDelayMs = 8_000,
  joinPropagationMs = 2_000,
}) => {
  if (!Array.isArray(targets)
    || typeof provisionByAdministrator !== 'function'
    || typeof joinByParticipant !== 'function'
    || typeof promoteByAdministrator !== 'function'
    || (verifyParticipant !== null && typeof verifyParticipant !== 'function')
    || typeof wait !== 'function') {
    throw new TypeError('Invalid campaign participant provisioning dependencies.');
  }

  const results = [];
  for (let index = 0; index < targets.length; index += 1) {
    const target = targets[index];
    let administratorError = null;
    try {
      await attemptWithRateLimitWait(
        () => provisionByAdministrator(target),
        wait,
        retryDelayMs,
      );
      if (verifyParticipant) await verifyParticipant(target);
      results.push({ type: target.type, id: target.id, status: 'confirmed', method: 'administrator' });
    } catch (error) {
      administratorError = error;
      try {
        const inviteCode = campaignInviteCode(target.inviteUrl);
        if (!inviteCode) {
          const inviteError = new Error('Campaign destination invite is unavailable.');
          inviteError.code = 'CAMPAIGN_INVITE_UNAVAILABLE';
          throw inviteError;
        }
        await attemptWithRateLimitWait(
          () => joinByParticipant(target, inviteCode),
          wait,
          retryDelayMs,
        );
        await wait(joinPropagationMs);
        await attemptWithRateLimitWait(
          () => promoteByAdministrator(target),
          wait,
          retryDelayMs,
        );
        if (verifyParticipant) await verifyParticipant(target);
        results.push({ type: target.type, id: target.id, status: 'confirmed', method: 'participant_invite' });
      } catch (fallbackError) {
        results.push({
          type: target.type,
          id: target.id,
          status: 'failed',
          errorCode: errorCode(fallbackError),
          administratorErrorCode: errorCode(administratorError),
        });
      }
    }

    if (index < targets.length - 1) await wait(targetIntervalMs);
  }

  return {
    targetCount: targets.length,
    confirmed: results.filter((result) => result.status === 'confirmed').length,
    failed: results.filter((result) => result.status === 'failed').length,
    results,
  };
};
