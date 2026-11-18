const validConnectionId = (value) => typeof value === 'string' && /^[A-Za-z0-9_-]{1,64}$/.test(value);

export const broadcastRequestPayload = (body) => ({
  communityIds: body?.communityIds,
  message: body?.message,
  imagePath: body?.imagePath,
  audioPath: body?.audioPath,
  scheduledAt: body?.scheduledAt,
  disableReplies: body?.disableReplies,
  poll: body?.poll,
  routes: body?.routes,
  operationId: body?.operationId,
  ...(body?.mediaSha256 == null ? {} : { mediaSha256: body.mediaSha256 }),
});

export const broadcastConnectionCandidates = (routeConnectionId, fallbackConnectionIds, coordinatorConnectionId, strictSender = false) => {
  if (!validConnectionId(routeConnectionId) || !Array.isArray(fallbackConnectionIds)
    || fallbackConnectionIds.length > 20 || fallbackConnectionIds.some((value) => !validConnectionId(value))
    || !validConnectionId(coordinatorConnectionId)) {
    const error = new Error('Invalid broadcast sender.');
    error.statusCode = 422;
    throw error;
  }
  return [...new Set(strictSender
    ? [routeConnectionId]
    : [routeConnectionId, ...fallbackConnectionIds, coordinatorConnectionId])];
};

/**
 * Returns one stable sender route per destination. Old jobs without routes keep
 * using their coordinator connection for backwards-compatible restoration.
 */
export const normalizeBroadcastRoutes = (communityIds, routes, coordinatorConnectionId) => {
  if (!Array.isArray(routes) || routes.length === 0) {
    if (!validConnectionId(coordinatorConnectionId)) {
      const error = new Error('Invalid broadcast sender.');
      error.statusCode = 422;
      throw error;
    }
    return communityIds.map((communityId) => ({ communityId, connectionId: coordinatorConnectionId }));
  }

  if (routes.length !== communityIds.length) {
    const error = new Error('Invalid broadcast routes.');
    error.statusCode = 422;
    throw error;
  }
  const allowed = new Set(communityIds);
  const byCommunity = new Map();
  for (const route of routes) {
    const communityId = typeof route?.communityId === 'string' ? route.communityId : '';
    const connectionId = typeof route?.connectionId === 'string' ? route.connectionId : '';
    const fallbackConnectionIds = route?.fallbackConnectionIds === undefined
      ? []
      : route.fallbackConnectionIds;
    const strictSender = route?.strictSender === true;
    if (!allowed.has(communityId) || byCommunity.has(communityId) || !validConnectionId(connectionId)
      || !Array.isArray(fallbackConnectionIds) || fallbackConnectionIds.length > 20
      || (route?.strictSender !== undefined && typeof route.strictSender !== 'boolean')
      || (strictSender && fallbackConnectionIds.length > 0)
      || fallbackConnectionIds.some((value) => !validConnectionId(value))) {
      const error = new Error('Invalid broadcast routes.');
      error.statusCode = 422;
      throw error;
    }
    byCommunity.set(communityId, {
      communityId,
      connectionId,
      ...(strictSender ? { strictSender: true } : {}),
      ...(fallbackConnectionIds.length > 0
        ? { fallbackConnectionIds: [...new Set(fallbackConnectionIds.filter((value) => value !== connectionId))] }
        : {}),
    });
  }
  if (byCommunity.size !== communityIds.length) {
    const error = new Error('Invalid broadcast routes.');
    error.statusCode = 422;
    throw error;
  }
  return communityIds.map((communityId) => byCommunity.get(communityId));
};
