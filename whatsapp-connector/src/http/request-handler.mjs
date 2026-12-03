// HTTP API of the WhatsApp connector: every route the PHP app (and the worker tunnel's companion endpoints)
// calls. Built by server.mjs, which passes in everything the routes use; the routes themselves hold no state.
export const createRequestHandler = ({
  CONNECTOR_VERSION,
  applyManagedPhoto,
  areJidsSameUser,
  automationMessageContent,
  blacklistLedger,
  broadcastCallbackPayload,
  broadcastCallbackToken,
  broadcastErrorMessage,
  broadcastRequestPayload,
  campaignCommunityUploadDirectory,
  campaignGroupUploadDirectory,
  campaignParticipantProvisioningStatus,
  cancelCommunityBroadcast,
  cancelCommunityModelUpdate,
  clearScheduledReconnect,
  communityCreationLedger,
  communityImportLedger,
  configureWelcomeAutomations,
  connectedSession,
  contactBroadcastLedger,
  createHash,
  createWhatsAppCommunity,
  createWhatsAppCommunityGroup,
  createWhatsAppGroup,
  currentProfileName,
  directSendLedger,
  dispatchGuardUrl,
  editScheduledBroadcast,
  executeGroupProvision,
  findCampaignParticipantSnapshot,
  getWhatsAppCommunityInvite,
  getWhatsAppCommunityMembers,
  getWhatsAppCommunityMetadata,
  getWhatsAppGroupInvite,
  getWhatsAppGroupMetadata,
  hasAuthenticatedSession,
  hydrateProfilePicture,
  inspectGroupProvision,
  isAuthorized,
  isValidCommunityId,
  isValidConnectionId,
  isValidGroupId,
  leaveWhatsAppGroup,
  listWhatsAppCommunities,
  listWhatsAppEntities,
  listWhatsAppGroups,
  logger,
  managedUploadPath,
  matchedParticipantJid,
  modelUpdateCallbackPayload,
  normalizeCampaignMessageImagePath,
  normalizeCommunityPermissionState,
  operationResponse,
  ownSessionJids,
  permissionLedger,
  photoLedger,
  provisionCampaignParticipant,
  queueBlacklistEnforcement,
  queueCommunityBroadcast,
  queueDirectContactBroadcast,
  queueWhatsAppOperation,
  readCommunityPermissionState,
  readJson,
  reconcileScheduledModelUpdate,
  refreshConnectionQr,
  removeConnection,
  rescheduleCommunityBroadcast,
  rescheduleCommunityModelUpdate,
  resolveCommunityAnnouncementDestination,
  resolveParticipantPhoneJid,
  sameCommunityPermissions,
  scheduleCommunityBroadcast,
  scheduleCommunityModelUpdate,
  scheduleConnectionRestart,
  scheduledBroadcasts,
  scheduledDispatchAllowed,
  scheduledModelUpdates,
  sendCommunityAnnouncement,
  sendJson,
  sendWhatsAppDirectMessage,
  sendWhatsAppGroupMessage,
  sessionStatus,
  sessions,
  startConnection,
  updateExistingWhatsAppGroup,
  updateWhatsAppCommunity,
  updateWhatsAppCommunitySettings,
  updateWhatsAppProfile,
  validateCommunityConfiguration,
  welcomeAutomationState,
  welcomeAutomations,
  whatsappOperationErrorResponse,
  whatsappOperationQueue,
  whatsappRuntime,
  workerTunnels,
}) => async (request, response) => {
  const url = new URL(request.url ?? '/', 'http://127.0.0.1');
  if (request.method === 'GET' && url.pathname === '/health') {
    sendJson(response, 200, { status: 'ok' });
    return;
  }

  if (!isAuthorized(request)) {
    sendJson(response, 401, { error: 'Unauthorized.' });
    return;
  }

  try {
    if (request.method === 'POST' && url.pathname === '/blacklist/enforcements') {
      const body = await readJson(request);
      const job = await queueBlacklistEnforcement(body);
      sendJson(response, 202, job);
      return;
    }

    const blacklistJobMatch = url.pathname.match(/^\/blacklist\/enforcements\/([A-Za-z0-9:._-]{8,128})$/);
    if (request.method === 'GET' && blacklistJobMatch) {
      let job = blacklistLedger.get(blacklistJobMatch[1]);
      if (!job) {
        sendJson(response, 404, { error: 'Blacklist enforcement job not found.' });
        return;
      }
      job = await blacklistLedger.reconcile(blacklistJobMatch[1], async (target) => {
        try {
          const session = connectedSession(target.connectionId);
          const metadata = await session.socket.groupMetadata(target.groupId);
          if (metadata?.id !== target.groupId || !Array.isArray(metadata.participants)) return false;
          return await matchedParticipantJid(session, metadata.participants, target.participantJid) === null;
        } catch { return false; }
      });
      sendJson(response, 200, job);
      return;
    }

    if (request.method === 'POST' && url.pathname === '/connections') {
      const body = await readJson(request);
      const connectionId = typeof body.connectionId === 'string' ? body.connectionId : '';
      if (!isValidConnectionId(connectionId)) {
        sendJson(response, 422, { error: 'Invalid connectionId.' });
        return;
      }
      const session = await startConnection(connectionId, { reassignWorker: body.reassignWorker === true });
      sendJson(response, 202, sessionStatus(session));
      return;
    }

    if (request.method === 'GET' && url.pathname === '/worker-tunnels') {
      sendJson(response, 200, await workerTunnels.status());
      return;
    }

    if (request.method === 'POST' && url.pathname === '/worker-tunnels/assignments') {
      const body = await readJson(request);
      const connectionId = typeof body.connectionId === 'string' ? body.connectionId : '';
      if (!isValidConnectionId(connectionId) || !Number.isInteger(body.workerId)) {
        sendJson(response, 422, { error: 'Invalid assignment.' });
        return;
      }
      await workerTunnels.assign(connectionId, body.workerId);
      // Reconnect through the new worker; the stored session needs no new QR code.
      const current = sessions.get(connectionId);
      if (current?.socket) {
        try { current.socket.end(new Error('Número movido para outro worker externo.')); } catch {}
      } else if (current) {
        clearScheduledReconnect(connectionId);
        scheduleConnectionRestart(connectionId, current, 200);
      }
      sendJson(response, 200, { connectionId, workerId: body.workerId });
      return;
    }

    if (request.method === 'POST' && url.pathname === '/connections/statuses') {
      const body = await readJson(request);
      const connectionIds = Array.isArray(body.connectionIds)
        ? [...new Set(body.connectionIds.filter((connectionId) => typeof connectionId === 'string' && isValidConnectionId(connectionId)))].slice(0, 100)
        : [];
      const statuses = {};
      for (const connectionId of connectionIds) {
        const session = sessions.get(connectionId);
        if (session) statuses[connectionId] = sessionStatus(session);
      }
      sendJson(response, 200, { connections: statuses });
      return;
    }

    const refreshMatch = url.pathname.match(/^\/connections\/([A-Za-z0-9_-]{1,64})\/refresh$/);
    if (request.method === 'POST' && refreshMatch) {
      const session = await refreshConnectionQr(refreshMatch[1]);
      sendJson(response, 202, sessionStatus(session));
      return;
    }

    const profileMatch = url.pathname.match(/^\/connections\/([A-Za-z0-9_-]{1,64})\/profile$/);
    if (request.method === 'POST' && profileMatch) {
      const body = await readJson(request);
      const name = typeof body.name === 'string' ? body.name.trim() : '';
      const picturePath = typeof body.picturePath === 'string' && body.picturePath !== '' ? body.picturePath : null;
      const removePicture = body.removePicture === true;
      const queued = await queueWhatsAppOperation(profileMatch[1], {
        operation: 'update_profile', priority: 'high', idempotent: false,
      }, async () => sessionStatus(await updateWhatsAppProfile(profileMatch[1], { name, picturePath, removePicture })));
      sendJson(response, 200, operationResponse(queued));
      return;
    }

    const campaignParticipantsMatch = url.pathname.match(/^\/connections\/([A-Za-z0-9_-]{1,64})\/campaign-participants$/);
    const campaignParticipantStatusMatch = url.pathname.match(/^\/connections\/([A-Za-z0-9_-]{1,64})\/campaign-participants\/status$/);
    if (request.method === 'GET' && campaignParticipantStatusMatch) {
      const connectionId = campaignParticipantStatusMatch[1];
      const payload = {
        participantConnectionId: url.searchParams.get('participantConnectionId'),
        participantPhone: url.searchParams.get('participantPhone'),
        targetType: url.searchParams.get('targetType'),
        targetId: url.searchParams.get('targetId'),
      };
      const queued = await queueWhatsAppOperation(connectionId, {
        operation: 'campaign_participant_status', priority: 'high', idempotent: true,
      }, () => campaignParticipantProvisioningStatus(connectionId, payload));
      sendJson(response, 200, operationResponse(queued));
      return;
    }
    if (request.method === 'POST' && campaignParticipantsMatch) {
      const body = await readJson(request);
      const participantPhone = typeof body.participantPhone === 'string' ? body.participantPhone.replace(/\D+/gu, '') : '';
      const participantConnectionId = typeof body.participantConnectionId === 'string' ? body.participantConnectionId : '';
      const targetFingerprint = Array.isArray(body.targets)
        ? body.targets.map((target) => `${target?.type ?? ''}:${target?.id ?? ''}:${target?.inviteUrl ?? ''}`).sort().join('|')
        : '';
      const fingerprint = createHash('sha256').update(`${participantConnectionId}|${participantPhone}|${targetFingerprint}`).digest('hex');
      const queued = await queueWhatsAppOperation(campaignParticipantsMatch[1], {
        operation: 'provision_campaign_participant', priority: 'high', idempotent: true,
        cacheKey: `campaign-participant:${fingerprint}`,
      }, () => provisionCampaignParticipant(campaignParticipantsMatch[1], body));
      sendJson(response, 200, operationResponse(queued));
      return;
    }

    const welcomeAutomationsMatch = url.pathname.match(/^\/connections\/([A-Za-z0-9_-]{1,64})\/welcome-automations$/);
    if (request.method === 'GET' && welcomeAutomationsMatch) {
      sendJson(response, 200, { ...welcomeAutomationState(welcomeAutomationsMatch[1]),
        automations: welcomeAutomations.get(welcomeAutomationsMatch[1]) ?? [] });
      return;
    }
    if (request.method === 'PUT' && welcomeAutomationsMatch) {
      const body = await readJson(request);
      const result = await configureWelcomeAutomations(welcomeAutomationsMatch[1], body);
      sendJson(response, 200, result);
      return;
    }

    const entitiesMatch = url.pathname.match(/^\/connections\/([A-Za-z0-9_-]{1,64})\/entities$/);
    if (request.method === 'GET' && entitiesMatch) {
      const queued = await queueWhatsAppOperation(entitiesMatch[1], {
        operation: 'synchronize_entities', priority: 'low', idempotent: true, cacheKey: 'entities', allowStale: true,
      }, () => listWhatsAppEntities(entitiesMatch[1]));
      sendJson(response, 200, operationResponse(queued));
      return;
    }

    const permissionStateMatch = url.pathname.match(/^\/connections\/([A-Za-z0-9_-]{1,64})\/communities\/([^/]+)\/permissions$/);
    if (request.method === 'GET' && permissionStateMatch) {
      const entityId = decodeURIComponent(permissionStateMatch[2]);
      const session = connectedSession(permissionStateMatch[1]);
      const state = await readCommunityPermissionState(session.socket, entityId);
      sendJson(response, 200, { entityId, state, writableSettings: ['groupCreationMode'] }); return;
    }
    const permissionFenceMatch = url.pathname.match(/^\/connections\/([A-Za-z0-9_-]{1,64})\/permission-fences\/([a-f0-9]{48})$/);
    if (request.method === 'POST' && permissionFenceMatch) {
      const body = await readJson(request);
      const result = await permissionLedger.fenceAbsent(permissionFenceMatch[1], body.entityId, permissionFenceMatch[2], body.payloadSha256);
      sendJson(response, 200, result); return;
    }
    const permissionMatch = url.pathname.match(/^\/connections\/([A-Za-z0-9_-]{1,64})\/permissions\/([a-f0-9]{48})$/);
    if (request.method === 'GET' && permissionMatch) {
      const result = permissionLedger.get(permissionMatch[1], permissionMatch[2]);
      sendJson(response, result ? 200 : 404, result ?? { error: 'Permission operation not found.' }); return;
    }
    if (request.method === 'POST' && permissionMatch) {
      const body = await readJson(request);
      const entityId = body.entityId;
      if (!isValidCommunityId(entityId)) throw new Error('Invalid Community.');
      const expected = normalizeCommunityPermissionState(body.expected);
      const desired = normalizeCommunityPermissionState(body.desired);
      if (desired.announce !== true) throw new Error('Announcement policy cannot be disabled.');
      const payloadHash = createHash('sha256').update(JSON.stringify({ expected, desired })).digest('hex');
      const result = await permissionLedger.execute(permissionMatch[1], entityId, 'community', permissionMatch[2], payloadHash,
        async (markExternalStarted) => queueWhatsAppOperation(permissionMatch[1], {
        operation: 'update_community_permissions', priority: 'high', idempotent: false,
      }, async () => {
        if (['announce','locked','memberAddMode','joinApproval'].some(field => desired[field] !== expected[field])) {
          throw new Error('Group permissions require an explicit group destination, not a Community parent.');
        }
        const session = connectedSession(permissionMatch[1]);
        const privileges = await findCampaignParticipantSnapshot({ metadataSources: [await session.socket.groupMetadata(entityId)],
          identityJids: ownSessionJids(session), resolvePhoneJid: (participant) => resolveParticipantPhoneJid(session, participant), sameUser: areJidsSameUser });
        if (!privileges.administrator) throw new Error('Verified administrator required.');
        const current = await readCommunityPermissionState(session.socket, entityId);
        if (!sameCommunityPermissions(current, expected)) throw new Error('Community permissions changed.');
        if (!await scheduledDispatchAllowed({ url: dispatchGuardUrl, token: broadcastCallbackToken,
          kind: 'mcp_permissions', connectionId: permissionMatch[1], jobId: permissionMatch[2] })) {
          throw new Error('Permission dispatch denied.');
        }
        await markExternalStarted();
        await updateWhatsAppCommunitySettings(permissionMatch[1], entityId, { ...desired, generalChatEnabled: false });
        if (!sameCommunityPermissions(await readCommunityPermissionState(session.socket, entityId), desired)) {
          throw new Error('Permission outcome requires reconciliation.');
        }
      }), true);
      sendJson(response, 200, result); return;
    }

    const photoMatch = url.pathname.match(/^\/connections\/([A-Za-z0-9_-]{1,64})\/photos\/([a-f0-9]{48})$/);
    if (request.method === 'GET' && photoMatch) {
      const result = photoLedger.get(photoMatch[1], photoMatch[2]);
      sendJson(response, result ? 200 : 404, result ?? { error: 'Photo operation not found.' });
      return;
    }
    if (request.method === 'POST' && photoMatch) {
      const body = await readJson(request);
      const { entityId, entityType, picturePath, imageSha256 } = body;
      if (!isValidGroupId(entityId) || !['group', 'community'].includes(entityType)
        || typeof picturePath !== 'string' || !/^[a-f0-9]{64}$/.test(imageSha256 ?? '')) {
        sendJson(response, 422, { error: 'Invalid photo request.' }); return;
      }
      const directory = entityType === 'community' ? campaignCommunityUploadDirectory : campaignGroupUploadDirectory;
      managedUploadPath(directory, picturePath, 'Invalid picture path.');
      const queued = await queueWhatsAppOperation(photoMatch[1], {
        operation: 'update_photo', priority: 'high', idempotent: false,
      }, () => photoLedger.execute(photoMatch[1], entityId, entityType, photoMatch[2], imageSha256,
        async (markExternalStarted) => {
          const session = connectedSession(photoMatch[1]);
          const privileges = await findCampaignParticipantSnapshot({
            metadataSources: [await session.socket.groupMetadata(entityId)],
            identityJids: ownSessionJids(session),
            resolvePhoneJid: (participant) => resolveParticipantPhoneJid(session, participant),
            sameUser: areJidsSameUser,
          });
          if (!privileges.administrator) throw new Error('Photo update requires verified administrator privileges.');
          const allowed = await scheduledDispatchAllowed({ url: dispatchGuardUrl, token: broadcastCallbackToken,
            kind: 'mcp_photo', connectionId: photoMatch[1], jobId: photoMatch[2] });
          if (!allowed) throw new Error('Photo dispatch authorization unavailable or revoked.');
          await applyManagedPhoto(session, entityId, picturePath, directory, imageSha256, markExternalStarted);
        }, true));
      sendJson(response, 200, operationResponse(queued));
      return;
    }

    const communitiesMatch = url.pathname.match(/^\/connections\/([A-Za-z0-9_-]{1,64})\/communities$/);
    const communityCreationStatusMatch = url.pathname.match(/^\/connections\/([A-Za-z0-9_-]{1,64})\/communities\/operations\/([a-f0-9]{32})$/);
    const communityCreationReconcileMatch = url.pathname.match(/^\/connections\/([A-Za-z0-9_-]{1,64})\/communities\/operations\/([a-f0-9]{32})\/reconcile$/);
    const communityImportMatch = url.pathname.match(/^\/connections\/([A-Za-z0-9_-]{1,64})\/communities\/([^/]+)\/imports\/([a-f0-9]{32})$/);
    const communityImportReconcileMatch = url.pathname.match(/^\/connections\/([A-Za-z0-9_-]{1,64})\/communities\/([^/]+)\/imports\/([a-f0-9]{32})\/reconcile$/);
    if (request.method === 'GET' && communityImportReconcileMatch) {
      const [connectionId, encodedId, operationKey] = communityImportReconcileMatch.slice(1);
      const communityId = decodeURIComponent(encodedId);
      const prior = communityImportLedger.get(connectionId, operationKey);
      if (prior === null || prior.communityId !== communityId) {
        sendJson(response, 404, { error: 'Community import operation not found.' }); return;
      }
      if (prior.status === 'completed') { sendJson(response, 200, prior); return; }
      const queued = await queueWhatsAppOperation(connectionId, {
        operation: 'reconcile_community_import', priority: 'high', idempotent: true,
      }, () => getWhatsAppCommunityMetadata(connectionId, communityId));
      const reconciled = await communityImportLedger.reconcileMetadata(connectionId, operationKey, operationResponse(queued));
      sendJson(response, 200, reconciled);
      return;
    }
    if (request.method === 'GET' && communityImportMatch) {
      const [connectionId, encodedId, operationKey] = communityImportMatch.slice(1);
      const communityId = decodeURIComponent(encodedId);
      const result = communityImportLedger.get(connectionId, operationKey);
      sendJson(response, result !== null && result.communityId === communityId ? 200 : 404,
        result !== null && result.communityId === communityId ? result : { error: 'Community import operation not found.' });
      return;
    }
    if (request.method === 'POST' && communityImportMatch) {
      const [connectionId, encodedId, operationKey] = communityImportMatch.slice(1);
      const communityId = decodeURIComponent(encodedId);
      const body = await readJson(request);
      const communityName = typeof body.communityName === 'string' ? body.communityName.trim() : '';
      const communityDescription = typeof body.communityDescription === 'string' ? body.communityDescription.trim() : '';
      const picturePath = typeof body.picturePath === 'string' && body.picturePath !== '' ? body.picturePath : null;
      validateCommunityConfiguration({ communityName, communityDescription, picturePath, creationKey: null }, false);
      const queued = await queueWhatsAppOperation(connectionId, {
        operation: 'import_community', priority: 'high', idempotent: false,
      }, () => communityImportLedger.execute(connectionId, communityId, operationKey,
        { communityName, communityDescription, picturePath },
        (markStep) => updateWhatsAppCommunity(connectionId, communityId,
          { communityName, communityDescription, picturePath }, markStep)));
      sendJson(response, 200, operationResponse(queued));
      return;
    }
    if (request.method === 'GET' && communityCreationReconcileMatch) {
      const [connectionId, creationKey] = communityCreationReconcileMatch.slice(1);
      const prior = communityCreationLedger.get(connectionId, creationKey);
      if (prior === null) {
        sendJson(response, 404, { error: 'Community creation operation not found.' });
        return;
      }
      if (prior.status !== 'external_created' || !isValidCommunityId(prior.externalCommunityId)) {
        sendJson(response, 200, prior);
        return;
      }
      // This queue entry has no cache and performs only a fresh metadata GET.
      const queued = await queueWhatsAppOperation(connectionId, {
        operation: 'reconcile_community_creation', priority: 'high', idempotent: true,
      }, () => getWhatsAppCommunityMetadata(connectionId, prior.externalCommunityId));
      const live = operationResponse(queued);
      const reconciled = await communityCreationLedger.reconcileMetadata(connectionId, creationKey, live);
      sendJson(response, 200, reconciled);
      return;
    }
    if (request.method === 'GET' && communityCreationStatusMatch) {
      const result = communityCreationLedger.get(communityCreationStatusMatch[1], communityCreationStatusMatch[2]);
      sendJson(response, result === null ? 404 : 200, result ?? { error: 'Community creation operation not found.' });
      return;
    }
    if (request.method === 'GET' && communitiesMatch) {
      const queued = await queueWhatsAppOperation(communitiesMatch[1], {
        operation: 'list_communities', priority: 'low', idempotent: true, cacheKey: 'communities', allowStale: true,
      }, () => listWhatsAppCommunities(communitiesMatch[1]));
      sendJson(response, 200, operationResponse(queued));
      return;
    }
    if (request.method === 'POST' && communitiesMatch) {
      const body = await readJson(request);
      const communityName = typeof body.communityName === 'string' ? body.communityName.trim() : '';
      const communityDescription = typeof body.communityDescription === 'string' ? body.communityDescription.trim() : '';
      const picturePath = typeof body.picturePath === 'string' && body.picturePath !== '' ? body.picturePath : null;
      const creationKey = typeof body.creationKey === 'string' ? body.creationKey : '';
      const generalChatEnabled = body.generalChatEnabled === true;
      const settings = body.settings && typeof body.settings === 'object' && !Array.isArray(body.settings) ? body.settings : null;
      const queued = await queueWhatsAppOperation(communitiesMatch[1], {
        operation: 'create_community', priority: 'high', idempotent: false,
      }, () => createWhatsAppCommunity(communitiesMatch[1], {
        communityName, communityDescription, picturePath, creationKey, generalChatEnabled, settings,
      }));
      sendJson(response, 201, operationResponse(queued));
      return;
    }

    const scheduledModelUpdateMatch = url.pathname.match(/^\/connections\/([A-Za-z0-9_-]{1,64})\/community-template-updates\/schedule$/);
    if (request.method === 'POST' && scheduledModelUpdateMatch) {
      const body = await readJson(request);
      const update = await scheduleCommunityModelUpdate(scheduledModelUpdateMatch[1], {
        targets: body.targets,
        communityDescription: body.communityDescription,
        picturePath: body.picturePath,
        scheduledAt: body.scheduledAt,
        operationId: body.operationId,
        pictureSha256: body.pictureSha256,
      });
      sendJson(response, 202, update);
      return;
    }

    const modelOperationMatch = url.pathname.match(/^\/connections\/([A-Za-z0-9_-]{1,64})\/community-template-operations\/([A-Za-z0-9:._-]{8,128})$/);
    if (request.method === 'GET' && modelOperationMatch) {
      const job = [...scheduledModelUpdates.values()].find(item => item.connectionId === modelOperationMatch[1]
        && item.operationId === modelOperationMatch[2]);
      if (!job) { sendJson(response, 404, { error: 'Model operation not found.', code: 'MODEL_OPERATION_NOT_FOUND' }); return; }
      sendJson(response, 200, { ...modelUpdateCallbackPayload(job).job, jobId: job.id });
      return;
    }

    const scheduledModelUpdateJobMatch = url.pathname.match(/^\/connections\/([A-Za-z0-9_-]{1,64})\/community-template-updates\/([0-9a-f-]{36})$/i);
    if (request.method === 'PATCH' && scheduledModelUpdateJobMatch) {
      const body = await readJson(request);
      const update = await rescheduleCommunityModelUpdate(scheduledModelUpdateJobMatch[1], scheduledModelUpdateJobMatch[2], body.scheduledAt, body.expectedScheduledAt ?? null, body.rescheduleOperationId ?? null);
      sendJson(response, 200, update);
      return;
    }
    if (request.method === 'GET' && scheduledModelUpdateJobMatch) {
      const job = scheduledModelUpdates.get(scheduledModelUpdateJobMatch[2]);
      if (!job || job.connectionId !== scheduledModelUpdateJobMatch[1]) {
        sendJson(response, 404, { error: 'Community model update not found.' });
        return;
      }
      await reconcileScheduledModelUpdate(job);
      sendJson(response, 200, modelUpdateCallbackPayload(job).job);
      return;
    }
    if (request.method === 'DELETE' && scheduledModelUpdateJobMatch) {
      const update = await cancelCommunityModelUpdate(scheduledModelUpdateJobMatch[1], scheduledModelUpdateJobMatch[2]);
      sendJson(response, 200, update);
      return;
    }

    const broadcastScheduleMatch = url.pathname.match(/^\/connections\/([A-Za-z0-9_-]{1,64})\/broadcasts\/schedule$/);
    if (request.method === 'POST' && broadcastScheduleMatch) {
      const body = await readJson(request);
      const broadcast = await scheduleCommunityBroadcast(broadcastScheduleMatch[1], broadcastRequestPayload(body));
      sendJson(response, 202, broadcast);
      return;
    }

    const broadcastQueueMatch = url.pathname.match(/^\/connections\/([A-Za-z0-9_-]{1,64})\/broadcasts\/queue$/);
    if (request.method === 'POST' && broadcastQueueMatch) {
      const body = await readJson(request);
      const broadcast = await queueCommunityBroadcast(broadcastQueueMatch[1], broadcastRequestPayload(body));
      sendJson(response, 202, broadcast);
      return;
    }

    const broadcastJobMatch = url.pathname.match(/^\/connections\/([A-Za-z0-9_-]{1,64})\/broadcasts\/([0-9a-f-]{36})$/i);
    // "Delete for everyone" of messages this number sent (e.g. a campaign broadcast in each
    // Community announcement group). WhatsApp only honours it within its own time window.
    const revokeMessagesMatch = url.pathname.match(/^\/connections\/([A-Za-z0-9_-]{1,64})\/messages\/revoke$/);
    if (request.method === 'POST' && revokeMessagesMatch) {
      const [connectionId] = revokeMessagesMatch.slice(1);
      const body = await readJson(request);
      const targets = Array.isArray(body.targets) ? body.targets : [];
      if (targets.length === 0 || targets.length > 100 || targets.some((target) => !isValidGroupId(String(target?.chatId ?? ''))
        || !/^[A-Za-z0-9]{8,64}$/.test(String(target?.messageId ?? '')))) {
        sendJson(response, 422, { error: 'Invalid revoke targets.' });
        return;
      }
      const session = connectedSession(connectionId);
      const results = [];
      for (const target of targets) {
        const chatId = String(target.chatId);
        const messageId = String(target.messageId);
        try {
          await queueWhatsAppOperation(connectionId, { operation: 'revoke_message', priority: 'high', idempotent: true },
            () => session.socket.sendMessage(chatId, { delete: { remoteJid: chatId, fromMe: true, id: messageId } }));
          results.push({ chatId, messageId, status: 'revoked' });
        } catch (error) {
          logger.warn({ err: error, connectionId, chatId }, 'Unable to revoke message');
          results.push({ chatId, messageId, status: 'failed', error: broadcastErrorMessage(error, 'O WhatsApp não aceitou apagar esta mensagem.') });
        }
      }
      sendJson(response, 200, { results });
      return;
    }

    const broadcastOperationMatch = url.pathname.match(/^\/connections\/([A-Za-z0-9_-]{1,64})\/broadcast-operations\/([A-Za-z0-9:._-]{8,128})$/);
    if (request.method === 'GET' && broadcastOperationMatch) {
      const job = [...scheduledBroadcasts.values()].find((item) => item.connectionId === broadcastOperationMatch[1] && item.operationId === broadcastOperationMatch[2]);
      if (!job) {
        sendJson(response, 404, { error: 'Broadcast operation not found.' });
        return;
      }
      sendJson(response, 200, broadcastCallbackPayload(job).job);
      return;
    }
    if (request.method === 'PATCH' && broadcastJobMatch) {
      const body = await readJson(request);
      const broadcast = body.editOperationId !== undefined
        ? await editScheduledBroadcast(broadcastJobMatch[1], broadcastJobMatch[2], body)
        : await rescheduleCommunityBroadcast(broadcastJobMatch[1], broadcastJobMatch[2], body.scheduledAt, body.expectedScheduledAt ?? null, body.rescheduleOperationId ?? null);
      sendJson(response, 200, broadcast);
      return;
    }
    if (request.method === 'DELETE' && broadcastJobMatch) {
      const broadcast = await cancelCommunityBroadcast(broadcastJobMatch[1], broadcastJobMatch[2]);
      sendJson(response, 200, broadcast);
      return;
    }
    if (request.method === 'GET' && broadcastJobMatch) {
      const job = scheduledBroadcasts.get(broadcastJobMatch[2]);
      if (!job || job.connectionId !== broadcastJobMatch[1]) {
        sendJson(response, 404, { error: 'Broadcast job not found.' });
        return;
      }
      sendJson(response, 200, broadcastCallbackPayload(job).job);
      return;
    }

    const broadcastsMatch = url.pathname.match(/^\/connections\/([A-Za-z0-9_-]{1,64})\/broadcasts$/);
    if (request.method === 'POST' && broadcastsMatch) {
      sendJson(response, 410, { error: 'Direct broadcast without a persistent operation identity is unavailable; use the durable queue.' });
      return;
    }

    const directMessageMatch = url.pathname.match(/^\/connections\/([A-Za-z0-9_-]{1,64})\/direct-messages$/);
    if (request.method === 'POST' && directMessageMatch) {
      const body = await readJson(request);
      const result = await directSendLedger.execute(directMessageMatch[1], 'direct', body.operationId, {
        recipient: body.recipient, caption: body.caption, imagePath: body.imagePath,
        media: body.media, messageType: body.messageType, filename: body.filename,
      }, () => sendWhatsAppDirectMessage(directMessageMatch[1], body));
      sendJson(response, result.status === 'sent' ? 201 : 202, result);
      return;
    }

    const directSendOperationMatch = url.pathname.match(/^\/connections\/([A-Za-z0-9_-]{1,64})\/direct-send-operations\/([A-Za-z0-9:._-]{8,128})$/);
    if (request.method === 'GET' && directSendOperationMatch) {
      const result = directSendLedger.get(directSendOperationMatch[1], directSendOperationMatch[2]);
      sendJson(response, result ? 200 : 404, result ?? { error: 'Direct send operation not found.' });
      return;
    }

    const directBroadcastsMatch = url.pathname.match(/^\/connections\/([A-Za-z0-9_-]{1,64})\/direct-broadcasts$/);
    if (request.method === 'POST' && directBroadcastsMatch) {
      const body = await readJson(request);
      const broadcast = await queueDirectContactBroadcast(directBroadcastsMatch[1], body);
      sendJson(response, 202, broadcast);
      return;
    }

    const directBroadcastQueueMatch = url.pathname.match(/^\/connections\/([A-Za-z0-9_-]{1,64})\/direct-broadcasts\/queue$/);
    if (request.method === 'POST' && directBroadcastQueueMatch) {
      const body = await readJson(request);
      const job = await queueDirectContactBroadcast(directBroadcastQueueMatch[1], body);
      sendJson(response, 202, job);
      return;
    }

    const directBroadcastJobMatch = url.pathname.match(/^\/connections\/([A-Za-z0-9_-]{1,64})\/direct-broadcasts\/([a-f0-9]{32})$/);
    if (request.method === 'GET' && directBroadcastJobMatch) {
      const job = contactBroadcastLedger.get(directBroadcastJobMatch[1],directBroadcastJobMatch[2]);
      if (!job) {
        sendJson(response, 404, { error: 'Contact broadcast job not found.' });
        return;
      }
      sendJson(response, 200, job);
      return;
    }

    const communityAnnouncementMatch = url.pathname.match(/^\/connections\/([A-Za-z0-9_-]{1,64})\/community-announcements$/);
    if (request.method === 'POST' && communityAnnouncementMatch) {
      const body = await readJson(request);
      const result = await directSendLedger.execute(communityAnnouncementMatch[1], 'community', body.operationId, {
        jid: body.jid, communityId: body.communityId, text: body.text, imagePath: body.imagePath,
        media: body.media, messageType: body.messageType, filename: body.filename,
        disableReplies: body.disableReplies === true,
      }, async () => {
        const session = connectedSession(communityAnnouncementMatch[1]);
        const requestedJid = typeof body.jid === 'string' ? body.jid : '';
        const requestedCommunityId = typeof body.communityId === 'string' ? body.communityId : '';
        const destination = isValidGroupId(requestedJid)
          ? requestedJid
          : (await resolveCommunityAnnouncementDestination(session, requestedCommunityId)).groupId;
        const legacyImage = body.imagePath ? normalizeCampaignMessageImagePath(body.imagePath) : null;
        const payload = await automationMessageContent({
          messageType: body.messageType || (legacyImage ? 'image' : 'text'),
          message: body.text,
          media: body.media || legacyImage,
          filename: body.filename,
        });
        const sent = ['text', 'image'].includes(payload.type)
          ? await sendCommunityAnnouncement({
            sock: session.socket, jid: destination, text: body.text,
            image: payload.type === 'image' ? payload.media.buffer : null,
            disableReplies: body.disableReplies === true, logger,
          })
          : await session.socket.sendMessage(destination, payload.content);
        return ['text', 'image'].includes(payload.type)
          ? sent
          : { messageId: typeof sent?.key?.id === 'string' ? sent.key.id : null };
      });
      sendJson(response, result.status === 'sent' ? 201 : 202, result);
      return;
    }

    const communityGroupMatch = url.pathname.match(/^\/connections\/([A-Za-z0-9_-]{1,64})\/communities\/([^/]+)\/groups$/);
    if (request.method === 'POST' && communityGroupMatch) {
      const body = await readJson(request);
      const communityId = decodeURIComponent(communityGroupMatch[2]);
      const groupName = typeof body.groupName === 'string' ? body.groupName.trim() : '';
      const description = typeof body.description === 'string' ? body.description.trim() : '';
      const accessMode = typeof body.accessMode === 'string' ? body.accessMode : '';
      const adminOnly = body.adminOnly === true;
      const picturePath = typeof body.picturePath === 'string' && body.picturePath !== '' ? body.picturePath : null;
      const creationKey = typeof body.creationKey === 'string' ? body.creationKey : '';
      const queued = await queueWhatsAppOperation(communityGroupMatch[1], {
        operation: 'create_community_group', priority: 'high', idempotent: false,
      }, () => createWhatsAppCommunityGroup(communityGroupMatch[1], communityId, {
        groupName, description, accessMode, adminOnly, picturePath, creationKey,
      }));
      sendJson(response, 201, operationResponse(queued));
      return;
    }

    const communityMetadataMatch = url.pathname.match(/^\/connections\/([A-Za-z0-9_-]{1,64})\/communities\/([^/]+)$/);
    const communityMembersMatch = url.pathname.match(/^\/connections\/([A-Za-z0-9_-]{1,64})\/communities\/([^/]+)\/members$/);
    const communityInviteMatch = url.pathname.match(/^\/connections\/([A-Za-z0-9_-]{1,64})\/communities\/([^/]+)\/invite$/);
    if (request.method === 'GET' && communityInviteMatch) {
      const communityId = decodeURIComponent(communityInviteMatch[2]);
      const queued = await queueWhatsAppOperation(communityInviteMatch[1], {
        operation: 'community_invite', priority: 'high', idempotent: true, cacheKey: `community-invite:${communityId}`, allowStale: true,
      }, () => getWhatsAppCommunityInvite(communityInviteMatch[1], communityId));
      sendJson(response, 200, operationResponse(queued));
      return;
    }
    if (request.method === 'GET' && communityMembersMatch) {
      const communityId = decodeURIComponent(communityMembersMatch[2]);
      const queued = await queueWhatsAppOperation(communityMembersMatch[1], {
        operation: 'community_members', priority: 'medium', idempotent: true, cacheKey: `community-members:${communityId}`, allowStale: true,
      }, () => getWhatsAppCommunityMembers(communityMembersMatch[1], communityId));
      sendJson(response, 200, operationResponse(queued));
      return;
    }
    const communitySettingsMatch = url.pathname.match(/^\/connections\/([A-Za-z0-9_-]{1,64})\/communities\/([^/]+)\/settings$/);
    if (request.method === 'POST' && communitySettingsMatch) {
      const body = await readJson(request);
      const communityId = decodeURIComponent(communitySettingsMatch[2]);
      const queued = await queueWhatsAppOperation(communitySettingsMatch[1], {
        operation: 'update_community_settings', priority: 'high', idempotent: false,
      }, () => updateWhatsAppCommunitySettings(communitySettingsMatch[1], communityId, body));
      sendJson(response, 200, operationResponse(queued));
      return;
    }
    if (request.method === 'POST' && communityMetadataMatch) {
      const body = await readJson(request);
      const communityId = decodeURIComponent(communityMetadataMatch[2]);
      const communityName = typeof body.communityName === 'string' ? body.communityName.trim() : '';
      const communityDescription = typeof body.communityDescription === 'string' ? body.communityDescription.trim() : '';
      const picturePath = typeof body.picturePath === 'string' && body.picturePath !== '' ? body.picturePath : null;
      const queued = await queueWhatsAppOperation(communityMetadataMatch[1], {
        operation: 'update_community', priority: 'high', idempotent: false,
      }, () => updateWhatsAppCommunity(communityMetadataMatch[1], communityId, {
        communityName, communityDescription, picturePath,
      }));
      sendJson(response, 200, operationResponse(queued));
      return;
    }
    if (request.method === 'GET' && communityMetadataMatch) {
      const communityId = decodeURIComponent(communityMetadataMatch[2]);
      const queued = await queueWhatsAppOperation(communityMetadataMatch[1], {
        operation: 'community_metadata', priority: 'high', idempotent: true, cacheKey: `community-metadata:${communityId}`, allowStale: true,
      }, () => getWhatsAppCommunityMetadata(communityMetadataMatch[1], communityId));
      sendJson(response, 200, operationResponse(queued));
      return;
    }

    const groupProvisionMatch = url.pathname.match(/^\/connections\/([A-Za-z0-9_-]{1,64})\/group-provisions\/([a-f0-9]{32})$/);
    if (request.method === 'GET' && groupProvisionMatch) {
      const receipt = await inspectGroupProvision(groupProvisionMatch[1], groupProvisionMatch[2]);
      sendJson(response, receipt ? 200 : 404, receipt ?? { error: 'Group operation not found.' }); return;
    }
    if (request.method === 'POST' && groupProvisionMatch) {
      const body = await readJson(request);
      if (!['create', 'child', 'import'].includes(body.kind)) throw new Error('Invalid group operation kind.');
      const queued = await queueWhatsAppOperation(groupProvisionMatch[1], {
        operation: 'group_provision', priority: 'high', idempotent: false,
      }, () => executeGroupProvision(groupProvisionMatch[1], body.kind,
        { ...body.payload, creationKey: groupProvisionMatch[2] }));
      const result = operationResponse(queued);
      sendJson(response, result.status === 'completed' ? 200 : 202, result); return;
    }
    const groupsMatch = url.pathname.match(/^\/connections\/([A-Za-z0-9_-]{1,64})\/groups$/);
    if (request.method === 'GET' && groupsMatch) {
      const queued = await queueWhatsAppOperation(groupsMatch[1], {
        operation: 'list_groups', priority: 'low', idempotent: true, cacheKey: 'groups', allowStale: true,
      }, () => listWhatsAppGroups(groupsMatch[1]));
      sendJson(response, 200, operationResponse(queued));
      return;
    }
    if (request.method === 'POST' && groupsMatch) {
      const body = await readJson(request);
      const groupName = typeof body.groupName === 'string' ? body.groupName.trim() : '';
      const description = typeof body.description === 'string' ? body.description.trim() : '';
      const accessMode = typeof body.accessMode === 'string' ? body.accessMode : '';
      const adminOnly = body.adminOnly === true;
      const picturePath = typeof body.picturePath === 'string' && body.picturePath !== '' ? body.picturePath : null;
      const creationKey = typeof body.creationKey === 'string' ? body.creationKey : '';
      const queued = await queueWhatsAppOperation(groupsMatch[1], {
        operation: 'create_group', priority: 'high', idempotent: false,
      }, () => createWhatsAppGroup(groupsMatch[1], { groupName, description, accessMode, adminOnly, picturePath, creationKey }));
      sendJson(response, 201, operationResponse(queued));
      return;
    }

    const groupLeaveMatch = url.pathname.match(/^\/connections\/([A-Za-z0-9_-]{1,64})\/groups\/([^/]+)\/leave$/);
    if (request.method === 'POST' && groupLeaveMatch) {
      const groupId = decodeURIComponent(groupLeaveMatch[2]);
      const queued = await queueWhatsAppOperation(groupLeaveMatch[1], {
        operation: 'leave_group', priority: 'high', idempotent: false,
      }, () => leaveWhatsAppGroup(groupLeaveMatch[1], groupId));
      sendJson(response, 200, operationResponse(queued));
      return;
    }

    const groupInviteMatch = url.pathname.match(/^\/connections\/([A-Za-z0-9_-]{1,64})\/groups\/([^/]+)\/invite$/);
    if (request.method === 'GET' && groupInviteMatch) {
      const groupId = decodeURIComponent(groupInviteMatch[2]);
      const queued = await queueWhatsAppOperation(groupInviteMatch[1], {
        operation: 'group_invite', priority: 'high', idempotent: true, cacheKey: `group-invite:${groupId}`, allowStale: true,
      }, () => getWhatsAppGroupInvite(groupInviteMatch[1], groupId));
      sendJson(response, 200, operationResponse(queued));
      return;
    }

    const groupMessageMatch = url.pathname.match(/^\/connections\/([A-Za-z0-9_-]{1,64})\/groups\/([^/]+)\/messages$/);
    if (request.method === 'POST' && groupMessageMatch) {
      const body = await readJson(request);
      const groupId = decodeURIComponent(groupMessageMatch[2]);
      const result = await directSendLedger.execute(groupMessageMatch[1], 'group', body.operationId, { groupId,
        message: body.message,
        imagePath: body.imagePath,
        media: body.media,
        messageType: body.messageType,
        filename: body.filename,
      }, () => sendWhatsAppGroupMessage(groupMessageMatch[1], groupId, body));
      sendJson(response, result.status === 'sent' ? 201 : 202, result);
      return;
    }

    const groupMetadataMatch = url.pathname.match(/^\/connections\/([A-Za-z0-9_-]{1,64})\/groups\/([^/]+)$/);
    if (request.method === 'POST' && groupMetadataMatch) {
      const body = await readJson(request);
      const groupId = decodeURIComponent(groupMetadataMatch[2]);
      const groupName = typeof body.groupName === 'string' ? body.groupName.trim() : '';
      const description = typeof body.description === 'string' ? body.description.trim() : '';
      const picturePath = typeof body.picturePath === 'string' && body.picturePath !== '' ? body.picturePath : null;
      const queued = await queueWhatsAppOperation(groupMetadataMatch[1], {
        operation: 'update_group', priority: 'high', idempotent: false,
      }, () => updateExistingWhatsAppGroup(groupMetadataMatch[1], groupId, {
        groupName, description, picturePath, includeInvite: body.includeInvite !== false,
      }));
      sendJson(response, 200, operationResponse(queued));
      return;
    }
    if (request.method === 'GET' && groupMetadataMatch) {
      const groupId = decodeURIComponent(groupMetadataMatch[2]);
      const queued = await queueWhatsAppOperation(groupMetadataMatch[1], {
        operation: 'group_metadata', priority: 'high', idempotent: true, cacheKey: `group-metadata:${groupId}`, allowStale: true,
      }, () => getWhatsAppGroupMetadata(groupMetadataMatch[1], groupId));
      sendJson(response, 200, operationResponse(queued));
      return;
    }

    const diagnosticsMatch = url.pathname.match(/^\/connections\/([A-Za-z0-9_-]{1,64})\/diagnostics$/);
    if (request.method === 'GET' && diagnosticsMatch) {
      const session = sessions.get(diagnosticsMatch[1]);
      if (!session) {
        sendJson(response, 404, { error: 'Connection not found.', code: 'WHATSAPP_DISCONNECTED' });
        return;
      }
      const queue = whatsappOperationQueue.diagnostics(diagnosticsMatch[1]);
      sendJson(response, 200, {
        connectionId: session.connectionId,
        connectorVersion: CONNECTOR_VERSION,
        workerId: whatsappRuntime.workerId,
        status: session.status,
        authenticated: hasAuthenticatedSession(session),
        phoneNumber: session.phoneNumber,
        profileName: currentProfileName(session),
        lastConnectedAt: session.lastConnectedAt,
        lastDisconnectedAt: session.lastDisconnectedAt,
        lastDisconnectCode: session.lastDisconnectCode,
        lastError: queue.lastError ?? (session.lastDisconnectMessage ? {
          code: 'WHATSAPP_DISCONNECTED', message: session.lastDisconnectMessage, retryable: true,
        } : null),
        queue,
      });
      return;
    }

    const statusMatch = url.pathname.match(/^\/connections\/([A-Za-z0-9_-]{1,64})$/);
    if (request.method === 'DELETE' && statusMatch) {
      await removeConnection(statusMatch[1]);
      whatsappOperationQueue.forget(statusMatch[1]);
      sendJson(response, 200, { status: 'deleted' });
      return;
    }
    if (request.method === 'GET' && statusMatch) {
      const session = sessions.get(statusMatch[1]);
      if (!session) {
        sendJson(response, 404, { error: 'Connection not found.' });
        return;
      }
      await hydrateProfilePicture(session);
      sendJson(response, 200, sessionStatus(session));
      return;
    }

    sendJson(response, 404, { error: 'Not found.' });
  } catch (error) {
    const operational = whatsappOperationErrorResponse(error);
    logger.warn({
      err: error,
      event: 'whatsapp_connector_request_failed',
      errorCode: operational.body.code,
      upstreamStatus: error?.output?.statusCode ?? error?.statusCode ?? null,
      retryable: operational.body.retryable,
    }, 'WhatsApp connector request failed');
    sendJson(response, operational.statusCode, operational.body);
  }
};
