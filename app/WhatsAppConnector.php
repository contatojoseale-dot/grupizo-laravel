<?php

declare(strict_types=1);

final class WhatsAppConnector
{
    /** @var array{code:string,message:string,retryable:bool,status_code:int,retry_after_ms:?int}|null */
    private static ?array $lastError = null;
    /** Community calls wait in the connector's paced queue and retry rate limits (2s, 4s, 8s). */
    private const COMMUNITY_PACED_TIMEOUT = 60;
    /** Listing every group or Community queries WhatsApp per item; through an external worker it takes 10-20 s. */
    private const LISTING_TIMEOUT = 45;

    /** @return array{code:string,message:string,retryable:bool,status_code:int,retry_after_ms:?int}|null */
    public static function lastError(): ?array
    {
        return self::$lastError;
    }

    /** @return array<string, mixed>|null */
    /** $reassignWorker: the user asked to connect, so a number whose worker is offline moves to an online one. */
    public static function startConnection(string $connectionId, bool $reassignWorker = false): ?array
    {
        return self::request('POST', '/connections', ['connectionId' => $connectionId] + ($reassignWorker ? ['reassignWorker' => true] : []));
    }

    /** WhatsApp tunnels of external workers and which worker carries each number. @return array<string,mixed>|null */
    public static function workerTunnels(): ?array
    {
        return self::request('GET', '/worker-tunnels');
    }

    /** Moves a number to another worker (it reconnects through it). @return array<string,mixed>|null */
    public static function assignWorker(string $connectionId, int $workerId): ?array
    {
        return self::request('POST', '/worker-tunnels/assignments', ['connectionId' => $connectionId, 'workerId' => $workerId]);
    }

    /** @return array<string, mixed>|null */
    public static function connectionStatus(string $connectionId): ?array
    {
        return self::request('GET', '/connections/' . rawurlencode($connectionId));
    }

    /** @return array<string,mixed>|null */
    public static function connectionDiagnostics(string $connectionId): ?array
    {
        return self::request('GET', '/connections/' . rawurlencode($connectionId) . '/diagnostics');
    }

    /**
     * Consulta várias sessões em uma única chamada. Durante a atualização do
     * conector, o fallback individual mantém compatibilidade sem derrubar status.
     *
     * @param list<string> $connectionIds
     * @return array<string,array<string,mixed>>|null
     */
    public static function connectionStatuses(array $connectionIds): ?array
    {
        $connectionIds = array_values(array_unique(array_filter(
            $connectionIds,
            static fn (mixed $connectionId): bool => is_string($connectionId)
                && preg_match('/^[A-Za-z0-9_-]{1,64}$/', $connectionId) === 1
        )));
        $connectionIds = array_slice($connectionIds, 0, 100);
        if ($connectionIds === []) {
            return [];
        }

        $response = self::request('POST', '/connections/statuses', ['connectionIds' => $connectionIds], 8);
        if (is_array($response['connections'] ?? null)) {
            return $response['connections'];
        }

        $statuses = [];
        foreach ($connectionIds as $connectionId) {
            $status = self::connectionStatus($connectionId);
            if (is_array($status)) {
                $statuses[$connectionId] = $status;
            }
        }

        return $statuses === [] ? null : $statuses;
    }

    public static function deleteConnection(string $connectionId): bool
    {
        return self::request('DELETE', '/connections/' . rawurlencode($connectionId)) !== null;
    }

    /** @return array<string, mixed>|null */
    public static function refreshConnectionQr(string $connectionId): ?array
    {
        return self::request('POST', '/connections/' . rawurlencode($connectionId) . '/refresh');
    }

    public static function updateProfile(string $connectionId, string $name, ?string $picturePath, bool $removePicture = false): ?array
    {
        $payload = [];
        if ($name !== '') {
            $payload['name'] = $name;
        }
        if ($picturePath !== null) {
            $payload['picturePath'] = $picturePath;
        }
        if ($removePicture) {
            $payload['removePicture'] = true;
        }

        return self::request('POST', '/connections/' . rawurlencode($connectionId) . '/profile', $payload);
    }

    /** @param array{groupName: string, description: string, accessMode: string, adminOnly: bool, picturePath: ?string, creationKey: string} $group */
    public static function createGroup(string $connectionId, array $group): ?array
    {
        return self::request('POST', '/connections/' . rawurlencode($connectionId) . '/groups', $group);
    }

    public static function groupProvision(string $connectionId, string $operationKey, string $kind, array $payload): ?array
    {
        return self::request(
            'POST',
            '/connections/'.rawurlencode($connectionId).'/group-provisions/'.rawurlencode($operationKey),
            ['kind' => $kind,'payload' => $payload],
            30
        );
    }

    public static function groupProvisionStatus(string $connectionId, string $operationKey): ?array
    {
        return self::request('GET', '/connections/'.rawurlencode($connectionId).'/group-provisions/'.rawurlencode($operationKey));
    }

    /** @return list<array{groupId: string, name: string, description: string, memberCount: int}>|null */
    public static function availableGroups(string $connectionId): ?array
    {
        $response = self::request('GET', '/connections/' . rawurlencode($connectionId) . '/groups', null, self::LISTING_TIMEOUT);
        return is_array($response['groups'] ?? null) ? $response['groups'] : null;
    }

    /** @return array{groups:list<array<string,mixed>>,communities:list<array<string,mixed>>,operation?:array<string,mixed>}|null */
    public static function availableGroupEntities(string $connectionId): ?array
    {
        $response = self::request('GET', '/connections/' . rawurlencode($connectionId) . '/entities', null, self::LISTING_TIMEOUT);
        if (!is_array($response['groups'] ?? null) || !is_array($response['communities'] ?? null)) {
            return null;
        }
        $entities = ['groups' => $response['groups'], 'communities' => $response['communities']];
        if (is_array($response['operation'] ?? null)) {
            $entities['operation'] = $response['operation'];
        }
        return $entities;
    }

    /** @return array<string, mixed>|null */
    public static function applyGroupTemplate(string $connectionId, string $groupId, string $groupName, string $description, ?string $picturePath, bool $includeInvite = true): ?array
    {
        $payload = ['groupName' => $groupName, 'description' => $description, 'includeInvite' => $includeInvite];
        if ($picturePath !== null) {
            $payload['picturePath'] = $picturePath;
        }
        return self::request(
            'POST',
            '/connections/' . rawurlencode($connectionId) . '/groups/' . rawurlencode($groupId),
            $payload,
            30
        );
    }

    /** @return array<string,mixed>|null */
    public static function leaveGroup(string $connectionId, string $groupId): ?array
    {
        return self::request(
            'POST',
            '/connections/' . rawurlencode($connectionId) . '/groups/' . rawurlencode($groupId) . '/leave',
            [],
            30
        );
    }

    /** Consulta o convite atual sem revogá-lo ou gerar uma substituição. @return array{inviteUrl:string}|null */
    public static function groupInvite(string $connectionId, string $groupId): ?array
    {
        return self::request(
            'GET',
            '/connections/' . rawurlencode($connectionId) . '/groups/' . rawurlencode($groupId) . '/invite'
        );
    }

    /** @return array<string,mixed>|null */
    public static function sendGroupMessage(string $connectionId, string $groupId, string $message, ?string $media, string $messageType, ?string $filename, string $operationId): ?array
    {
        $media = EgressHttp::localizeMedia($media, $messageType);
        return self::request(
            'POST',
            '/connections/' . rawurlencode($connectionId) . '/groups/' . rawurlencode($groupId) . '/messages',
            ['message' => $message, 'media' => $media, 'imagePath' => $messageType === 'image' ? $media : null, 'messageType' => $messageType, 'filename' => $filename, 'operationId' => $operationId],
            60
        );
    }

    /**
     * @param array{communityName: string, communityDescription: string, picturePath: ?string, creationKey: string, generalChatEnabled: bool, settings?: array{announce: bool, locked: bool, memberAddMode: string, joinApproval: string, generalChatEnabled: bool, groupCreationMode: string}} $community
     * @return array<string, mixed>|null
     */
    public static function createCommunity(string $connectionId, array $community): ?array
    {
        return self::request('POST', '/connections/' . rawurlencode($connectionId) . '/communities', $community);
    }

    /** Reads the durable connector ledger; never initiates another creation. @return array<string,mixed>|null */
    public static function communityCreationStatus(string $connectionId, string $creationKey): ?array
    {
        return self::request('GET', '/connections/' . rawurlencode($connectionId)
            . '/communities/operations/' . rawurlencode($creationKey));
    }

    /** Fresh metadata reconciliation only; never initiates another creation. @return array<string,mixed>|null */
    public static function communityCreationReconcile(string $connectionId, string $creationKey): ?array
    {
        return self::request('GET', '/connections/' . rawurlencode($connectionId)
            . '/communities/operations/' . rawurlencode($creationKey) . '/reconcile');
    }

    /** @return list<array{communityId: string, name: string, description: string, memberCount: int, pictureUrl: ?string}>|null */
    public static function availableCommunities(string $connectionId): ?array
    {
        $response = self::request('GET', '/connections/' . rawurlencode($connectionId) . '/communities', null, self::LISTING_TIMEOUT);
        return is_array($response['communities'] ?? null) ? $response['communities'] : null;
    }

    /** @return array<string, mixed>|null */
    public static function updateCommunity(string $connectionId, string $communityId, string $communityName, string $communityDescription, ?string $picturePath): ?array
    {
        $payload = ['communityName' => $communityName, 'communityDescription' => $communityDescription];
        if ($picturePath !== null) {
            $payload['picturePath'] = $picturePath;
        }
        return self::request(
            'POST',
            '/connections/' . rawurlencode($connectionId) . '/communities/' . rawurlencode($communityId),
            $payload
        );
    }

    public static function updateEntityPhoto(
        string $connectionId,
        string $entityId,
        string $entityType,
        string $picturePath,
        string $imageSha256,
        string $operationKey
    ): ?array {
        return self::request(
            'POST',
            '/connections/' . rawurlencode($connectionId) . '/photos/' . rawurlencode($operationKey),
            compact('entityId', 'entityType', 'picturePath', 'imageSha256')
        );
    }

    public static function entityPhotoStatus(string $connectionId, string $operationKey): ?array
    {
        return self::request('GET', '/connections/' . rawurlencode($connectionId) . '/photos/' . rawurlencode($operationKey));
    }

    /** Durable import metadata operation; replay with the same key never repeats a remote update. @return array<string,mixed>|null */
    public static function importCommunityUpdate(
        string $connectionId,
        string $communityId,
        string $operationKey,
        string $communityName,
        string $communityDescription,
        ?string $picturePath
    ): ?array {
        $payload = ['communityName' => $communityName, 'communityDescription' => $communityDescription];
        if ($picturePath !== null) {
            $payload['picturePath'] = $picturePath;
        }
        return self::request(
            'POST',
            '/connections/' . rawurlencode($connectionId) . '/communities/'
            . rawurlencode($communityId) . '/imports/' . rawurlencode($operationKey),
            $payload,
            self::COMMUNITY_PACED_TIMEOUT
        );
    }

    /** Status-only, never starts or repeats an import mutation. @return array<string,mixed>|null */
    public static function communityImportStatus(
        string $connectionId,
        string $communityId,
        string $operationKey,
        bool $reconcile = false
    ): ?array {
        return self::request('GET', '/connections/' . rawurlencode($connectionId) . '/communities/'
            . rawurlencode($communityId) . '/imports/' . rawurlencode($operationKey)
            . ($reconcile ? '/reconcile' : ''), null, self::COMMUNITY_PACED_TIMEOUT);
    }

    /** Envia diretamente ao canal nativo de avisos de uma Comunidade. @return array<string,mixed>|null */
    public static function sendCommunityAnnouncement(string $connectionId, string $communityId, string $message, ?string $media, string $messageType, ?string $filename, string $operationId): ?array
    {
        $media = EgressHttp::localizeMedia($media, $messageType);
        return self::request(
            'POST',
            '/connections/' . rawurlencode($connectionId) . '/community-announcements',
            ['communityId' => $communityId, 'text' => $message, 'media' => $media, 'imagePath' => $messageType === 'image' ? $media : null, 'messageType' => $messageType, 'filename' => $filename, 'disableReplies' => false, 'operationId' => $operationId],
            60
        );
    }

    /** @param array{groupName: string, description: string, accessMode: string, adminOnly: bool, picturePath: ?string, creationKey: string} $group */
    public static function createCommunityGroup(string $connectionId, string $communityId, array $group): ?array
    {
        return self::request(
            'POST',
            '/connections/' . rawurlencode($connectionId) . '/communities/' . rawurlencode($communityId) . '/groups',
            $group
        );
    }

    /** @return array<string, mixed>|null */
    public static function communityMetadata(string $connectionId, string $communityId): ?array
    {
        return self::request(
            'GET',
            '/connections/' . rawurlencode($connectionId) . '/communities/' . rawurlencode($communityId)
        );
    }

    /** @return array{communityId:string,memberCount:int,members:list<array{phone:string,name:?string}>}|null */
    public static function communityMembers(string $connectionId, string $communityId): ?array
    {
        return self::request(
            'GET',
            '/connections/' . rawurlencode($connectionId) . '/communities/' . rawurlencode($communityId) . '/members',
            null,
            45
        );
    }

    /** @return array<string, mixed>|null */
    public static function communityInvite(string $connectionId, string $communityId): ?array
    {
        return self::request(
            'GET',
            '/connections/' . rawurlencode($connectionId) . '/communities/' . rawurlencode($communityId) . '/invite',
            null,
            self::COMMUNITY_PACED_TIMEOUT
        );
    }

    /** @return array<string,mixed>|null */
    public static function communityPermissionState(string $connectionId, string $communityId): ?array
    {
        return self::request('GET', '/connections/' . rawurlencode($connectionId) . '/communities/' . rawurlencode($communityId) . '/permissions');
    }

    public static function applyCommunityPermissions(string $connectionId, string $entityId, string $operation, array $expected, array $desired): ?array
    {
        return self::request('POST', '/connections/' . rawurlencode($connectionId) . '/permissions/' . rawurlencode($operation), compact('entityId', 'expected', 'desired'), 45);
    }

    public static function communityPermissionOperation(string $connectionId, string $operation): ?array
    {
        return self::request('GET', '/connections/' . rawurlencode($connectionId) . '/permissions/' . rawurlencode($operation));
    }
    /** Internal durable fence only: never calls WhatsApp or applies permissions. */
    public static function fenceAbsentCommunityPermission(string $connectionId, string $operation, string $entityId, string $payloadHash): ?array
    {
        return self::request(
            'POST',
            '/connections/'.rawurlencode($connectionId).'/permission-fences/'.rawurlencode($operation),
            ['entityId' => $entityId,'payloadSha256' => $payloadHash]
        );
    }

    /** @param array{announce: bool, locked: bool, memberAddMode: string, joinApproval: string, generalChatEnabled: bool, groupCreationMode: string} $settings */
    public static function updateCommunitySettings(string $connectionId, string $communityId, array $settings): ?array
    {
        require_once APP_ROOT . '/app/Mcp/McpCommunityPermissionTools.php';
        if (McpCommunityPermissionTools::hasBlockingJid($communityId)) {
            throw new DomainException('Permissões desta comunidade aguardam confirmação de uma operação MCP.');
        }
        return self::request('POST', '/connections/' . rawurlencode($connectionId) . '/communities/' . rawurlencode($communityId) . '/settings', $settings, 45);
    }

    /**
     * Adds one connected campaign number to every requested Community/group and promotes it to administrator.
     *
     * @param list<array{type:string,id:string,inviteUrl:?string}> $targets
     * @return array<string,mixed>|null
     */
    public static function provisionCampaignNumber(
        string $administratorConnectionId,
        string $participantConnectionId,
        string $participantPhone,
        array $targets,
    ): ?array {
        return self::request(
            'POST',
            '/connections/' . rawurlencode($administratorConnectionId) . '/campaign-participants',
            [
                'participantConnectionId' => $participantConnectionId,
                'participantPhone' => $participantPhone,
                'targets' => array_values($targets),
            ],
            120,
        );
    }

    /** Provider metadata only; never adds or promotes a secondary account. @return array<string,mixed>|null */
    public static function campaignParticipantStatus(
        string $administratorConnectionId,
        string $participantConnectionId,
        string $participantPhone,
        string $targetType,
        string $targetId
    ): ?array {
        return self::request('GET', '/connections/' . rawurlencode($administratorConnectionId)
            . '/campaign-participants/status?' . http_build_query([
                'participantConnectionId' => $participantConnectionId,
                'participantPhone' => $participantPhone,
                'targetType' => $targetType,
                'targetId' => $targetId,
            ], '', '&', PHP_QUERY_RFC3986));
    }

    /** @param list<string> $communityIds @param list<array{communityId:string,connectionId:string,whatsappAccountId?:int}> $routes @return array<string, mixed>|null */
    public static function sendCommunityBroadcast(string $connectionId, array $communityIds, string $message, ?string $imagePath = null, bool $disableReplies = false, ?string $audioPath = null, array $routes = []): ?array
    {
        throw new LogicException('Envio direto sem identidade persistente indisponível; utilize queueCommunityBroadcast.');
    }

    /**
     * @param list<array{campaignId: int, privateMessage: string, fullMessage: string, privateImagePath: ?string, fullImagePath: ?string, sendPrivate: bool, sendOnFull: bool, disableFullReplies: bool, capacity: int, communityIds: list<string>}> $automations
     * @return array<string, mixed>|null
     */
    public static function configureWelcomeAutomations(string $connectionId, array $automations, ?string $mcpApprovalId = null, ?string $configurationOperationId = null): ?array
    {
        $revision = WelcomeConfigurationGate::reserve($connectionId, $automations, $mcpApprovalId, $configurationOperationId);
        return self::request('PUT', '/connections/' . rawurlencode($connectionId) . '/welcome-automations', [
            'automations' => WelcomeConfigurationGate::normalize($automations),
            'configurationRevision' => $revision,
            'configurationHash' => WelcomeConfigurationGate::fingerprint($automations),
        ], 30);
    }

    /** Read-only connector state for reconciling a lost welcome-configuration response. @return array<string,mixed>|null */
    public static function welcomeAutomationsStatus(string $connectionId): ?array
    {
        return self::request('GET', '/connections/' . rawurlencode($connectionId) . '/welcome-automations');
    }

    /** @param list<string> $communityIds @param list<array{communityId:string,connectionId:string,whatsappAccountId?:int}> $routes @return array<string, mixed>|null */
    public static function scheduleCommunityBroadcast(string $connectionId, array $communityIds, string $message, ?string $imagePath, string $scheduledAt, bool $disableReplies = false, ?string $audioPath = null, array $routes = [], ?string $operationId = null, ?string $mediaSha256 = null): ?array
    {
        return self::request('POST', '/connections/' . rawurlencode($connectionId) . '/broadcasts/schedule', [
            'communityIds' => $communityIds,
            'message' => $message,
            'imagePath' => $imagePath,
            'audioPath' => $audioPath,
            'scheduledAt' => $scheduledAt,
            'disableReplies' => $disableReplies,
            'routes' => $routes,
            'operationId' => $operationId,
            'mediaSha256' => $mediaSha256,
        ]);
    }

    /** @param list<string> $communityIds @param list<string> $options @param list<array{communityId:string,connectionId:string,whatsappAccountId?:int}> $routes @return array<string, mixed>|null */
    public static function scheduleCommunityPoll(string $connectionId, array $communityIds, string $question, array $options, int $selectableCount, string $scheduledAt, array $routes = [], ?string $operationId = null): ?array
    {
        return self::request('POST', '/connections/' . rawurlencode($connectionId) . '/broadcasts/schedule', [
            'communityIds' => $communityIds,
            'message' => $question,
            'poll' => [
                'question' => $question,
                'options' => array_values($options),
                'selectableCount' => $selectableCount,
            ],
            'scheduledAt' => $scheduledAt,
            'routes' => $routes,
            'operationId' => $operationId,
        ]);
    }

    /** @return array<string, mixed>|null */
    public static function rescheduleCommunityBroadcast(string $connectionId, string $jobId, string $scheduledAt, ?string $expectedScheduledAt = null, ?string $rescheduleOperationId = null): ?array
    {
        return self::request('PATCH', '/connections/' . rawurlencode($connectionId) . '/broadcasts/' . rawurlencode($jobId), [
            'scheduledAt' => $scheduledAt,
            'expectedScheduledAt' => $expectedScheduledAt,
            'rescheduleOperationId' => $rescheduleOperationId,
        ]);
    }

    /** @return array<string,mixed>|null */
    public static function editScheduledCommunityBroadcast(
        string $connectionId,
        string $jobId,
        string $operationId,
        int $expectedRevision,
        string $scheduledAt,
        string $message,
        bool $disableReplies,
        ?array $communityIds = null,
        ?array $routes = null,
        ?array $content = null,
        ?string $expectedContentRevision = null
    ): ?array {
        $payload = [
            'editOperationId' => $operationId, 'expectedRevision' => $expectedRevision,
            'scheduledAt' => $scheduledAt, 'message' => $message, 'disableReplies' => $disableReplies,
        ];
        if ($communityIds !== null || $routes !== null) {
            if ($communityIds === null || $routes === null) {
                throw new InvalidArgumentException('Destinos e rotas devem ser alterados juntos.');
            }
            $payload['communityIds'] = $communityIds;
            $payload['routes'] = $routes;
        }
        if ($content !== null) {
            $payload['content'] = $content;
            $payload['expectedContentRevision'] = $expectedContentRevision;
        }
        return self::request('PATCH', '/connections/' . rawurlencode($connectionId) . '/broadcasts/' . rawurlencode($jobId), $payload);
    }

    /** @return array<string, mixed>|null */
    public static function cancelCommunityBroadcast(string $connectionId, string $jobId): ?array
    {
        return self::request('DELETE', '/connections/' . rawurlencode($connectionId) . '/broadcasts/' . rawurlencode($jobId));
    }

    /** @param list<string> $communityIds @param list<array{communityId:string,connectionId:string,whatsappAccountId?:int}> $routes @return array<string, mixed>|null */
    public static function queueCommunityBroadcast(string $connectionId, array $communityIds, string $message, ?string $imagePath = null, bool $disableReplies = false, ?string $audioPath = null, array $routes = [], ?string $operationId = null, ?string $mediaSha256 = null): ?array
    {
        return self::request('POST', '/connections/' . rawurlencode($connectionId) . '/broadcasts/queue', [
            'communityIds' => $communityIds,
            'message' => $message,
            'imagePath' => $imagePath,
            'audioPath' => $audioPath,
            'disableReplies' => $disableReplies,
            'routes' => $routes,
            'operationId' => $operationId,
            'mediaSha256' => $mediaSha256,
        ]);
    }

    /** @param list<string> $communityIds @param list<string> $options @param list<array{communityId:string,connectionId:string,whatsappAccountId?:int}> $routes @return array<string, mixed>|null */
    public static function queueCommunityPoll(string $connectionId, array $communityIds, string $question, array $options, int $selectableCount, array $routes = [], ?string $operationId = null): ?array
    {
        return self::request('POST', '/connections/' . rawurlencode($connectionId) . '/broadcasts/queue', [
            'communityIds' => $communityIds,
            'message' => $question,
            'poll' => [
                'question' => $question,
                'options' => array_values($options),
                'selectableCount' => $selectableCount,
            ],
            'routes' => $routes,
            'operationId' => $operationId,
        ]);
    }

    /** @param list<string> $recipients @return array<string,mixed>|null */
    public static function sendContactBroadcast(string $connectionId, array $recipients, string $message, string $operationId): ?array
    {
        return self::request('POST', '/connections/' . rawurlencode($connectionId) . '/direct-broadcasts', [
            'recipients' => array_values(array_unique($recipients)),
            'message' => $message,
            'operationId' => $operationId,
        ], 120);
    }

    /** Envia uma mídia diretamente para um contato. @return array<string,mixed>|null */
    public static function sendDirectMessage(string $connectionId, string $recipient, string $caption, string $media, string $messageType, ?string $filename, string $operationId): ?array
    {
        $media = (string) EgressHttp::localizeMedia($media, $messageType);
        return self::request('POST', '/connections/' . rawurlencode($connectionId) . '/direct-messages', [
            'recipient' => $recipient,
            'caption' => $caption,
            'media' => $media,
            'imagePath' => $messageType === 'image' ? $media : null,
            'messageType' => $messageType,
            'filename' => $filename,
            'operationId' => $operationId,
        ], 60);
    }

    /** Consulta o resultado persistido sem repetir um envio incerto. @return array<string,mixed>|null */
    public static function directSendOperationStatus(string $connectionId, string $operationId): ?array
    {
        if (preg_match('/^[A-Za-z0-9:._-]{8,128}$/D', $operationId) !== 1) {
            throw new InvalidArgumentException('Identificador de operação inválido.');
        }
        return self::request('GET', '/connections/' . rawurlencode($connectionId) . '/direct-send-operations/' . rawurlencode($operationId));
    }

    /** @param list<string> $recipients @return array<string,mixed>|null */
    public static function queueContactBroadcast(string $connectionId, array $recipients, string $message, string $operationId): ?array
    {
        return self::request('POST', '/connections/' . rawurlencode($connectionId) . '/direct-broadcasts/queue', [
            'recipients' => array_values(array_unique($recipients)),
            'message' => $message,
            'operationId' => $operationId,
        ], 20);
    }

    /** @param list<string> $connectionIds @return array<string,mixed>|null */
    public static function queueBlacklistEnforcement(array $connectionIds, string $participantJid, ?string $operationId = null): ?array
    {
        return self::request('POST', '/blacklist/enforcements', [
            'connectionIds' => array_values(array_unique($connectionIds)),
            'participantJid' => $participantJid,
            'operationId' => $operationId,
        ], 20);
    }

    public static function blacklistEnforcementStatus(string $operationId): ?array
    {
        return self::request('GET', '/blacklist/enforcements/' . rawurlencode($operationId));
    }

    /** @return array<string, mixed>|null */
    public static function broadcastStatus(string $connectionId, string $jobId): ?array
    {
        return self::request('GET', '/connections/' . rawurlencode($connectionId) . '/broadcasts/' . rawurlencode($jobId));
    }

    /** @return array<string,mixed>|null */
    public static function communityModelUpdateStatus(string $connectionId, string $jobId): ?array
    {
        return self::request('GET', '/connections/' . rawurlencode($connectionId) . '/community-template-updates/' . rawurlencode($jobId));
    }

    /** "Delete for everyone" of messages this connection sent. @param list<array{chatId:string,messageId:string}> $targets @return array<string,mixed>|null */
    public static function revokeMessages(string $connectionId, array $targets): ?array
    {
        return self::request('POST', '/connections/' . rawurlencode($connectionId) . '/messages/revoke', ['targets' => array_values($targets)], 60);
    }

    /** Consulta pelo ID estável quando a resposta de criação do job se perdeu. @return array<string,mixed>|null */
    public static function broadcastOperationStatus(string $connectionId, string $operationId): ?array
    {
        if (preg_match('/^[A-Za-z0-9:._-]{8,128}$/D', $operationId) !== 1) {
            throw new InvalidArgumentException('Identificador de operação inválido.');
        }
        return self::request('GET', '/connections/' . rawurlencode($connectionId) . '/broadcast-operations/' . rawurlencode($operationId));
    }

    /**
     * @param list<array{communityId: string, communityName: string}> $targets
     * @return array<string, mixed>|null
     */
    public static function scheduleCommunityModelUpdate(
        string $connectionId,
        array $targets,
        string $communityDescription,
        ?string $picturePath,
        string $scheduledAt,
        ?string $operationId = null,
        ?string $pictureSha256 = null
    ): ?array {
        return self::request('POST', '/connections/' . rawurlencode($connectionId) . '/community-template-updates/schedule', [
            'targets' => $targets,
            'communityDescription' => $communityDescription,
            'picturePath' => $picturePath,
            'scheduledAt' => $scheduledAt,
            'operationId' => $operationId,
            'pictureSha256' => $pictureSha256,
        ]);
    }

    public static function communityModelOperationStatus(string $connectionId, string $operationId): ?array
    {
        return self::request('GET', '/connections/' . rawurlencode($connectionId)
            . '/community-template-operations/' . rawurlencode($operationId));
    }

    /** @return array<string, mixed>|null */
    public static function rescheduleCommunityModelUpdate(string $connectionId, string $jobId, string $scheduledAt, ?string $expectedScheduledAt = null, ?string $rescheduleOperationId = null): ?array
    {
        return self::request('PATCH', '/connections/' . rawurlencode($connectionId) . '/community-template-updates/' . rawurlencode($jobId), [
            'scheduledAt' => $scheduledAt,
            'expectedScheduledAt' => $expectedScheduledAt,
            'rescheduleOperationId' => $rescheduleOperationId,
        ]);
    }

    /** @return array<string, mixed>|null */
    public static function cancelCommunityModelUpdate(string $connectionId, string $jobId): ?array
    {
        return self::request('DELETE', '/connections/' . rawurlencode($connectionId) . '/community-template-updates/' . rawurlencode($jobId));
    }

    /** @return array<string, mixed>|null */
    public static function groupMetadata(string $connectionId, string $groupId): ?array
    {
        return self::request('GET', '/connections/' . rawurlencode($connectionId) . '/groups/' . rawurlencode($groupId));
    }

    /** @param array<string, mixed>|null $payload @return array<string, mixed>|null */
    private static function request(string $method, string $path, ?array $payload = null, int $timeout = 12): ?array
    {
        self::$lastError = null;
        $baseUrl = rtrim((string) Config::get('WHATSAPP_CONNECTOR_URL', ''), '/');
        $token = (string) Config::get('WHATSAPP_CONNECTOR_API_TOKEN', '');
        if ($baseUrl === '' || $token === '' || !function_exists('curl_init')) {
            return null;
        }

        $handle = curl_init($baseUrl . $path);
        $headers = [
            'Accept: application/json',
            'Authorization: Bearer ' . $token,
        ];
        if ($payload !== null) {
            $headers[] = 'Content-Type: application/json';
        }
        curl_setopt_array($handle, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => max(3, min(90, $timeout)),
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_POSTFIELDS => $payload === null ? null : json_encode($payload, JSON_THROW_ON_ERROR),
        ]);
        $body = curl_exec($handle);
        $statusCode = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        curl_close($handle);

        if ($statusCode < 200 || $statusCode >= 300 || !is_string($body)) {
            $decoded = is_string($body) ? json_decode($body, true) : null;
            $code = is_array($decoded) && is_string($decoded['code'] ?? null)
                ? mb_substr((string) $decoded['code'], 0, 80)
                : ($statusCode === 429 ? 'WHATSAPP_RATE_LIMIT' : 'WHATSAPP_OPERATION_FAILED');
            $message = is_array($decoded) && is_string($decoded['error'] ?? null)
                ? mb_substr(trim(preg_replace('/[\p{C}]+/u', ' ', (string) $decoded['error']) ?? ''), 0, 300)
                : 'Não foi possível concluir a operação no WhatsApp.';
            self::$lastError = [
                'code' => $code,
                'message' => $message !== '' ? $message : 'Não foi possível concluir a operação no WhatsApp.',
                'retryable' => is_array($decoded) && ($decoded['retryable'] ?? false) === true,
                'status_code' => $statusCode,
                'retry_after_ms' => is_array($decoded) && is_int($decoded['retryAfterMs'] ?? null) ? $decoded['retryAfterMs'] : null,
            ];
            return null;
        }
        $decoded = json_decode($body, true);
        return is_array($decoded) ? $decoded : null;
    }
}
