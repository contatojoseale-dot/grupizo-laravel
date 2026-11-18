/**
 * Delivery failures are retryable only while no send was attempted. Once the
 * provider call starts, a timeout is ambiguous: WhatsApp may already have
 * accepted the message, so an automatic retry could duplicate it.
 */
export const broadcastFailureStatus = ({ deliveryAttempted, retryable }) => {
  if (deliveryAttempted) return 'unconfirmed';
  return retryable ? 'retrying' : 'failed';
};

export const pendingBroadcastTargetIds = (targetIds, previousResults = []) => {
  const results = new Map(
    previousResults
      .filter((entry) => entry && typeof entry.communityId === 'string')
      .map((entry) => [entry.communityId, entry]),
  );
  return targetIds.filter((targetId) => {
    const result = results.get(targetId);
    return !result || result.status === 'retrying';
  });
};

export const settleAmbiguousTargetResults = (results = [], reason) => results.map((entry) => entry?.status === 'in_flight'
  ? { ...entry, status: 'unconfirmed', error: reason } : entry);

// A restart after the send boundary cannot prove whether WhatsApp accepted
// the message. Preserve the ambiguity instead of sending the target again.
export const recoverInterruptedTargetResults = (targetIds, previousResults = [], reason) => {
  const byTarget = new Map(previousResults
    .filter((entry) => entry && typeof entry.communityId === 'string')
    .map((entry) => [entry.communityId, entry]));
  for (const targetId of targetIds) {
    const entry = byTarget.get(targetId);
    if (!entry || entry.status === 'in_flight') {
      byTarget.set(targetId, {
        ...entry,
        communityId: targetId,
        status: 'unconfirmed',
        error: reason,
      });
    }
  }
  return targetIds.map((targetId) => byTarget.get(targetId));
};
