<?php

declare(strict_types=1);

namespace App\Domain\WhatsApp;

use App\Domain\WhatsApp\Contracts\CommunityPermissionGuardInterface;
use App\Domain\WhatsApp\Contracts\WelcomeConfigurationGateInterface;
use App\Domain\Workers\EgressHttp;
use DomainException;
use Illuminate\Http\Client\Factory as HttpFactory;
use InvalidArgumentException;
use LogicException;
use Throwable;

final class WhatsAppConnector
{
    /** Community calls wait in the connector's paced queue and retry rate limits (2s, 4s, 8s). */
    private const COMMUNITY_PACED_TIMEOUT = 60;

    /** Listing every group or Community queries WhatsApp per item; through an external worker it takes 10-20s. */
    private const LISTING_TIMEOUT = 45;

    /** @var array{code: string, message: string, retryable: bool, status_code: int, retry_after_ms: ?int}|null */
    private ?array $lastError = null;

    public const MODEL_REJECTED_BEFORE_RESERVATION = 'MODEL_REJECTED_BEFORE_RESERVATION';

    public function modelOperationIsMissing(): bool
    {
        return ($this->lastError['status_code'] ?? null) === 404
            && ($this->lastError['code'] ?? null) === 'MODEL_OPERATION_NOT_FOUND';
    }

    public function __construct(
        private readonly HttpFactory $http,
        private readonly EgressHttp $egressHttp,
        private readonly CommunityPermissionGuardInterface $permissionGuard = new NullCommunityPermissionGuard(),
        private readonly ?WelcomeConfigurationGateInterface $welcomeGate = null,
        private readonly ?string $baseUrl = null,
        private readonly ?string $apiToken = null,
    ) {
    }

    /**
     * @return array{code: string, message: string, retryable: bool, status_code: int, retry_after_ms: ?int}|null
     */
    public function lastError(): ?array
    {
        return $this->lastError;
    }

    /**
     * $reassignWorker: the user asked to connect, so a number whose worker is offline moves to an online one.
     *
     * @return array<string, mixed>|null
     */
    public function startConnection(string $connectionId, bool $reassignWorker = false): ?array
    {
        return $this->request(
            'POST',
            '/connections',
            ['connectionId' => $connectionId] + ($reassignWorker ? ['reassignWorker' => true] : []),
        );
    }

    /**
     * WhatsApp tunnels of external workers and which worker carries each number.
     *
     * @return array<string, mixed>|null
     */
    public function workerTunnels(): ?array
    {
        return $this->request('GET', '/worker-tunnels');
    }

    /**
     * Moves a number to another worker (it reconnects through it).
     *
     * @return array<string, mixed>|null
     */
    public function assignWorker(string $connectionId, int $workerId): ?array
    {
        return $this->request('POST', '/worker-tunnels/assignments', [
            'connectionId' => $connectionId,
            'workerId' => $workerId,
        ]);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function connectionStatus(string $connectionId): ?array
    {
        return $this->request('GET', '/connections/' . rawurlencode($connectionId));
    }

    /**
     * @return array<string, mixed>|null
     */
    public function connectionDiagnostics(string $connectionId): ?array
    {
        return $this->request('GET', '/connections/' . rawurlencode($connectionId) . '/diagnostics');
    }

    /**
     * Queries multiple sessions in a single call, falling back to per-connection status during rolling upgrades.
     *
     * @param list<string> $connectionIds
     * @return array<string, array<string, mixed>>|null
     */
    public function connectionStatuses(array $connectionIds): ?array
    {
        $filtered = array_values(array_unique(array_filter(
            $connectionIds,
            static fn (mixed $connectionId): bool => is_string($connectionId)
                && preg_match('/^[A-Za-z0-9_-]{1,64}$/', $connectionId) === 1,
        )));
        $bounded = array_slice($filtered, 0, 100);
        if ($bounded === []) {
            return [];
        }

        $response = $this->request('POST', '/connections/statuses', ['connectionIds' => $bounded], 8);
        if (is_array($response['connections'] ?? null)) {
            /** @var array<string, array<string, mixed>> $connections */
            $connections = $response['connections'];

            return $connections;
        }

        /** @var array<string, array<string, mixed>> $statuses */
        $statuses = [];
        foreach ($bounded as $connectionId) {
            $status = $this->connectionStatus($connectionId);
            if (is_array($status)) {
                $statuses[$connectionId] = $status;
            }
        }

        return $statuses === [] ? null : $statuses;
    }

    public function deleteConnection(string $connectionId): bool
    {
        return $this->request('DELETE', '/connections/' . rawurlencode($connectionId)) !== null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function refreshConnectionQr(string $connectionId): ?array
    {
        return $this->request('POST', '/connections/' . rawurlencode($connectionId) . '/refresh');
    }

    /**
     * @return array<string, mixed>|null
     */
    public function updateProfile(
        string $connectionId,
        string $name,
        ?string $picturePath,
        bool $removePicture = false,
    ): ?array {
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

        return $this->request('POST', '/connections/' . rawurlencode($connectionId) . '/profile', $payload);
    }

    /**
     * @param array{groupName: string, description: string, accessMode: string, adminOnly: bool, picturePath: ?string, creationKey: string} $group
     * @return array<string, mixed>|null
     */
    public function createGroup(string $connectionId, array $group): ?array
    {
        return $this->request('POST', '/connections/' . rawurlencode($connectionId) . '/groups', $group);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>|null
     */
    public function groupProvision(string $connectionId, string $operationKey, string $kind, array $payload): ?array
    {
        return $this->request(
            'POST',
            '/connections/' . rawurlencode($connectionId) . '/group-provisions/' . rawurlencode($operationKey),
            ['kind' => $kind, 'payload' => $payload],
            30,
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    public function groupProvisionStatus(string $connectionId, string $operationKey): ?array
    {
        return $this->request(
            'GET',
            '/connections/' . rawurlencode($connectionId) . '/group-provisions/' . rawurlencode($operationKey),
        );
    }

    /**
     * @return list<array{groupId: string, name: string, description: string, memberCount: int}>|null
     */
    public function availableGroups(string $connectionId): ?array
    {
        $response = $this->request(
            'GET',
            '/connections/' . rawurlencode($connectionId) . '/groups',
            null,
            self::LISTING_TIMEOUT,
        );
        if (!is_array($response['groups'] ?? null)) {
            return null;
        }

        /** @var list<array{groupId: string, name: string, description: string, memberCount: int}> $groups */
        $groups = $response['groups'];

        return $groups;
    }

    /**
     * @return array{groups: list<array<string, mixed>>, communities: list<array<string, mixed>>, operation?: array<string, mixed>}|null
     */
    public function availableGroupEntities(string $connectionId): ?array
    {
        $response = $this->request(
            'GET',
            '/connections/' . rawurlencode($connectionId) . '/entities',
            null,
            self::LISTING_TIMEOUT,
        );
        if (!is_array($response['groups'] ?? null) || !is_array($response['communities'] ?? null)) {
            return null;
        }

        /** @var list<array<string, mixed>> $groups */
        $groups = $response['groups'];
        /** @var list<array<string, mixed>> $communities */
        $communities = $response['communities'];

        $entities = ['groups' => $groups, 'communities' => $communities];
        if (is_array($response['operation'] ?? null)) {
            /** @var array<string, mixed> $operation */
            $operation = $response['operation'];
            $entities['operation'] = $operation;
        }

        return $entities;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function applyGroupTemplate(
        string $connectionId,
        string $groupId,
        string $groupName,
        string $description,
        ?string $picturePath,
        bool $includeInvite = true,
    ): ?array {
        $payload = [
            'groupName' => $groupName,
            'description' => $description,
            'includeInvite' => $includeInvite,
        ];
        if ($picturePath !== null) {
            $payload['picturePath'] = $picturePath;
        }

        return $this->request(
            'POST',
            '/connections/' . rawurlencode($connectionId) . '/groups/' . rawurlencode($groupId),
            $payload,
            30,
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    public function leaveGroup(string $connectionId, string $groupId): ?array
    {
        return $this->request(
            'POST',
            '/connections/' . rawurlencode($connectionId) . '/groups/' . rawurlencode($groupId) . '/leave',
            [],
            30,
        );
    }

    /**
     * Reads the active group invite link without revoking or rotating it.
     *
     * @return array{inviteUrl: string}|null
     */
    public function groupInvite(string $connectionId, string $groupId): ?array
    {
        /** @var array{inviteUrl: string}|null $response */
        $response = $this->request(
            'GET',
            '/connections/' . rawurlencode($connectionId) . '/groups/' . rawurlencode($groupId) . '/invite',
        );

        return $response;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function sendGroupMessage(
        string $connectionId,
        string $groupId,
        string $message,
        ?string $media,
        string $messageType,
        ?string $filename,
        string $operationId,
    ): ?array {
        $localizedMedia = $this->egressHttp->localizeMedia($media, $messageType);

        return $this->request(
            'POST',
            '/connections/' . rawurlencode($connectionId) . '/groups/' . rawurlencode($groupId) . '/messages',
            [
                'message' => $message,
                'media' => $localizedMedia,
                'imagePath' => $messageType === 'image' ? $localizedMedia : null,
                'messageType' => $messageType,
                'filename' => $filename,
                'operationId' => $operationId,
            ],
            60,
        );
    }

    /**
     * @param array<string, mixed> $community
     * @return array<string, mixed>|null
     */
    public function createCommunity(string $connectionId, array $community): ?array
    {
        return $this->request('POST', '/connections/' . rawurlencode($connectionId) . '/communities', $community);
    }

    /**
     * Reads the durable connector ledger; never initiates another creation.
     *
     * @return array<string, mixed>|null
     */
    public function communityCreationStatus(string $connectionId, string $creationKey): ?array
    {
        return $this->request(
            'GET',
            '/connections/' . rawurlencode($connectionId) . '/communities/operations/' . rawurlencode($creationKey),
        );
    }

    /**
     * Fresh metadata reconciliation only; never initiates another creation.
     *
     * @return array<string, mixed>|null
     */
    public function communityCreationReconcile(string $connectionId, string $creationKey): ?array
    {
        return $this->request(
            'GET',
            '/connections/' . rawurlencode($connectionId) . '/communities/operations/' . rawurlencode($creationKey) . '/reconcile',
        );
    }

    /**
     * @return list<array{communityId: string, name: string, description: string, memberCount: int, pictureUrl: ?string}>|null
     */
    public function availableCommunities(string $connectionId): ?array
    {
        $response = $this->request(
            'GET',
            '/connections/' . rawurlencode($connectionId) . '/communities',
            null,
            self::LISTING_TIMEOUT,
        );
        if (!is_array($response['communities'] ?? null)) {
            return null;
        }

        /** @var list<array{communityId: string, name: string, description: string, memberCount: int, pictureUrl: ?string}> $communities */
        $communities = $response['communities'];

        return $communities;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function updateCommunity(
        string $connectionId,
        string $communityId,
        string $communityName,
        string $communityDescription,
        ?string $picturePath,
    ): ?array {
        $payload = ['communityName' => $communityName, 'communityDescription' => $communityDescription];
        if ($picturePath !== null) {
            $payload['picturePath'] = $picturePath;
        }

        return $this->request(
            'POST',
            '/connections/' . rawurlencode($connectionId) . '/communities/' . rawurlencode($communityId),
            $payload,
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    public function updateEntityPhoto(
        string $connectionId,
        string $entityId,
        string $entityType,
        string $picturePath,
        string $imageSha256,
        string $operationKey,
    ): ?array {
        return $this->request(
            'POST',
            '/connections/' . rawurlencode($connectionId) . '/photos/' . rawurlencode($operationKey),
            compact('entityId', 'entityType', 'picturePath', 'imageSha256'),
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    public function entityPhotoStatus(string $connectionId, string $operationKey): ?array
    {
        return $this->request(
            'GET',
            '/connections/' . rawurlencode($connectionId) . '/photos/' . rawurlencode($operationKey),
        );
    }

    /**
     * Durable import metadata operation; replay with the same key never repeats a remote update.
     *
     * @return array<string, mixed>|null
     */
    public function importCommunityUpdate(
        string $connectionId,
        string $communityId,
        string $operationKey,
        string $communityName,
        string $communityDescription,
        ?string $picturePath,
    ): ?array {
        $payload = ['communityName' => $communityName, 'communityDescription' => $communityDescription];
        if ($picturePath !== null) {
            $payload['picturePath'] = $picturePath;
        }

        return $this->request(
            'POST',
            '/connections/' . rawurlencode($connectionId) . '/communities/'
                . rawurlencode($communityId) . '/imports/' . rawurlencode($operationKey),
            $payload,
            self::COMMUNITY_PACED_TIMEOUT,
        );
    }

    /**
     * Status-only query; never starts or repeats an import mutation.
     *
     * @return array<string, mixed>|null
     */
    public function communityImportStatus(
        string $connectionId,
        string $communityId,
        string $operationKey,
        bool $reconcile = false,
    ): ?array {
        return $this->request(
            'GET',
            '/connections/' . rawurlencode($connectionId) . '/communities/'
                . rawurlencode($communityId) . '/imports/' . rawurlencode($operationKey)
                . ($reconcile ? '/reconcile' : ''),
            null,
            self::COMMUNITY_PACED_TIMEOUT,
        );
    }

    /**
     * Sends directly to the native announcement group of a Community.
     *
     * @return array<string, mixed>|null
     */
    public function sendCommunityAnnouncement(
        string $connectionId,
        string $communityId,
        string $message,
        ?string $media,
        string $messageType,
        ?string $filename,
        string $operationId,
    ): ?array {
        $localizedMedia = $this->egressHttp->localizeMedia($media, $messageType);

        return $this->request(
            'POST',
            '/connections/' . rawurlencode($connectionId) . '/community-announcements',
            [
                'communityId' => $communityId,
                'text' => $message,
                'media' => $localizedMedia,
                'imagePath' => $messageType === 'image' ? $localizedMedia : null,
                'messageType' => $messageType,
                'filename' => $filename,
                'disableReplies' => false,
                'operationId' => $operationId,
            ],
            60,
        );
    }

    /**
     * @param array{groupName: string, description: string, accessMode: string, adminOnly: bool, picturePath: ?string, creationKey: string} $group
     * @return array<string, mixed>|null
     */
    public function createCommunityGroup(string $connectionId, string $communityId, array $group): ?array
    {
        return $this->request(
            'POST',
            '/connections/' . rawurlencode($connectionId) . '/communities/' . rawurlencode($communityId) . '/groups',
            $group,
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    public function communityMetadata(string $connectionId, string $communityId): ?array
    {
        return $this->request(
            'GET',
            '/connections/' . rawurlencode($connectionId) . '/communities/' . rawurlencode($communityId),
        );
    }

    /**
     * @return array{communityId: string, memberCount: int, members: list<array{phone: string, name: ?string}>}|null
     */
    public function communityMembers(string $connectionId, string $communityId): ?array
    {
        /** @var array{communityId: string, memberCount: int, members: list<array{phone: string, name: ?string}>}|null $response */
        $response = $this->request(
            'GET',
            '/connections/' . rawurlencode($connectionId) . '/communities/' . rawurlencode($communityId) . '/members',
            null,
            45,
        );

        return $response;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function communityInvite(string $connectionId, string $communityId): ?array
    {
        return $this->request(
            'GET',
            '/connections/' . rawurlencode($connectionId) . '/communities/' . rawurlencode($communityId) . '/invite',
            null,
            self::COMMUNITY_PACED_TIMEOUT,
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    public function communityPermissionState(string $connectionId, string $communityId): ?array
    {
        return $this->request(
            'GET',
            '/connections/' . rawurlencode($connectionId) . '/communities/' . rawurlencode($communityId) . '/permissions',
        );
    }

    /**
     * @param array<string, mixed> $expected
     * @param array<string, mixed> $desired
     * @return array<string, mixed>|null
     */
    public function applyCommunityPermissions(
        string $connectionId,
        string $entityId,
        string $operation,
        array $expected,
        array $desired,
    ): ?array {
        return $this->request(
            'POST',
            '/connections/' . rawurlencode($connectionId) . '/permissions/' . rawurlencode($operation),
            compact('entityId', 'expected', 'desired'),
            45,
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    public function communityPermissionOperation(string $connectionId, string $operation): ?array
    {
        return $this->request(
            'GET',
            '/connections/' . rawurlencode($connectionId) . '/permissions/' . rawurlencode($operation),
        );
    }

    /**
     * Internal durable fence only: never calls WhatsApp or applies permissions.
     *
     * @return array<string, mixed>|null
     */
    public function fenceAbsentCommunityPermission(
        string $connectionId,
        string $operation,
        string $entityId,
        string $payloadHash,
    ): ?array {
        return $this->request(
            'POST',
            '/connections/' . rawurlencode($connectionId) . '/permission-fences/' . rawurlencode($operation),
            ['entityId' => $entityId, 'payloadSha256' => $payloadHash],
        );
    }

    /**
     * @param array{announce: bool, locked: bool, memberAddMode: string, joinApproval: string, generalChatEnabled: bool, groupCreationMode: string} $settings
     * @return array<string, mixed>|null
     */
    public function updateCommunitySettings(string $connectionId, string $communityId, array $settings): ?array
    {
        if ($this->permissionGuard->hasBlockingJid($communityId)) {
            throw new DomainException('Permissões desta comunidade aguardam confirmação de uma operação MCP.');
        }

        return $this->request(
            'POST',
            '/connections/' . rawurlencode($connectionId) . '/communities/' . rawurlencode($communityId) . '/settings',
            $settings,
            45,
        );
    }

    /**
     * Adds one connected campaign number to every requested Community/group and promotes it to administrator.
     *
     * @param list<array{type: string, id: string, inviteUrl: ?string}> $targets
     * @return array<string, mixed>|null
     */
    public function provisionCampaignNumber(
        string $administratorConnectionId,
        string $participantConnectionId,
        string $participantPhone,
        array $targets,
    ): ?array {
        return $this->request(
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

    /**
     * Provider metadata only; never adds or promotes a secondary account.
     *
     * @return array<string, mixed>|null
     */
    public function campaignParticipantStatus(
        string $administratorConnectionId,
        string $participantConnectionId,
        string $participantPhone,
        string $targetType,
        string $targetId,
    ): ?array {
        return $this->request(
            'GET',
            '/connections/' . rawurlencode($administratorConnectionId)
                . '/campaign-participants/status?' . http_build_query([
                    'participantConnectionId' => $participantConnectionId,
                    'participantPhone' => $participantPhone,
                    'targetType' => $targetType,
                    'targetId' => $targetId,
                ], '', '&', PHP_QUERY_RFC3986),
        );
    }

    /**
     * @param list<string> $communityIds
     * @param list<array{communityId: string, connectionId: string, whatsappAccountId?: int}> $routes
     * @return array<string, mixed>|null
     */
    public function sendCommunityBroadcast(
        string $connectionId,
        array $communityIds,
        string $message,
        ?string $imagePath = null,
        bool $disableReplies = false,
        ?string $audioPath = null,
        array $routes = [],
    ): ?array {
        throw new LogicException('Envio direto sem identidade persistente indisponível; utilize queueCommunityBroadcast.');
    }

    /**
     * @param list<array{campaignId: int, privateMessage: string, fullMessage: string, privateImagePath: ?string, fullImagePath: ?string, sendPrivate: bool, sendOnFull: bool, disableFullReplies: bool, capacity: int, communityIds: list<string>}> $automations
     * @return array<string, mixed>|null
     */
    public function configureWelcomeAutomations(
        string $connectionId,
        array $automations,
        ?string $mcpApprovalId = null,
        ?string $configurationOperationId = null,
    ): ?array {
        if ($this->welcomeGate === null) {
            throw new LogicException('WelcomeConfigurationGateInterface is required to configure welcome automations.');
        }

        $payload = $this->welcomeGate->prepareConnectorPayload(
            $connectionId,
            $automations,
            $mcpApprovalId,
            $configurationOperationId,
        );

        return $this->request(
            'PUT',
            '/connections/' . rawurlencode($connectionId) . '/welcome-automations',
            $payload,
            30,
        );
    }

    /**
     * Read-only connector state for reconciling a lost welcome-configuration response.
     *
     * @return array<string, mixed>|null
     */
    public function welcomeAutomationsStatus(string $connectionId): ?array
    {
        return $this->request('GET', '/connections/' . rawurlencode($connectionId) . '/welcome-automations');
    }

    /**
     * @param list<string> $communityIds
     * @param list<array{communityId: string, connectionId: string, whatsappAccountId?: int}> $routes
     * @return array<string, mixed>|null
     */
    public function scheduleCommunityBroadcast(
        string $connectionId,
        array $communityIds,
        string $message,
        ?string $imagePath,
        string $scheduledAt,
        bool $disableReplies = false,
        ?string $audioPath = null,
        array $routes = [],
        ?string $operationId = null,
        ?string $mediaSha256 = null,
    ): ?array {
        return $this->request('POST', '/connections/' . rawurlencode($connectionId) . '/broadcasts/schedule', [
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

    /**
     * @param list<string> $communityIds
     * @param list<string> $options
     * @param list<array{communityId: string, connectionId: string, whatsappAccountId?: int}> $routes
     * @return array<string, mixed>|null
     */
    public function scheduleCommunityPoll(
        string $connectionId,
        array $communityIds,
        string $question,
        array $options,
        int $selectableCount,
        string $scheduledAt,
        array $routes = [],
        ?string $operationId = null,
    ): ?array {
        return $this->request('POST', '/connections/' . rawurlencode($connectionId) . '/broadcasts/schedule', [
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

    /**
     * @return array<string, mixed>|null
     */
    public function rescheduleCommunityBroadcast(
        string $connectionId,
        string $jobId,
        string $scheduledAt,
        ?string $expectedScheduledAt = null,
        ?string $rescheduleOperationId = null,
    ): ?array {
        return $this->request('PATCH', '/connections/' . rawurlencode($connectionId) . '/broadcasts/' . rawurlencode($jobId), [
            'scheduledAt' => $scheduledAt,
            'expectedScheduledAt' => $expectedScheduledAt,
            'rescheduleOperationId' => $rescheduleOperationId,
        ]);
    }

    /**
     * @param list<string>|null $communityIds
     * @param list<array<string, mixed>>|null $routes
     * @param array<string, mixed>|null $content
     * @return array<string, mixed>|null
     */
    public function editScheduledCommunityBroadcast(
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
        ?string $expectedContentRevision = null,
    ): ?array {
        $payload = [
            'editOperationId' => $operationId,
            'expectedRevision' => $expectedRevision,
            'scheduledAt' => $scheduledAt,
            'message' => $message,
            'disableReplies' => $disableReplies,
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

        return $this->request(
            'PATCH',
            '/connections/' . rawurlencode($connectionId) . '/broadcasts/' . rawurlencode($jobId),
            $payload,
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    public function cancelCommunityBroadcast(string $connectionId, string $jobId): ?array
    {
        return $this->request(
            'DELETE',
            '/connections/' . rawurlencode($connectionId) . '/broadcasts/' . rawurlencode($jobId),
        );
    }

    /**
     * @param list<string> $communityIds
     * @param list<array{communityId: string, connectionId: string, whatsappAccountId?: int}> $routes
     * @return array<string, mixed>|null
     */
    public function queueCommunityBroadcast(
        string $connectionId,
        array $communityIds,
        string $message,
        ?string $imagePath = null,
        bool $disableReplies = false,
        ?string $audioPath = null,
        array $routes = [],
        ?string $operationId = null,
        ?string $mediaSha256 = null,
    ): ?array {
        return $this->request('POST', '/connections/' . rawurlencode($connectionId) . '/broadcasts/queue', [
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

    /**
     * @param list<string> $communityIds
     * @param list<string> $options
     * @param list<array{communityId: string, connectionId: string, whatsappAccountId?: int}> $routes
     * @return array<string, mixed>|null
     */
    public function queueCommunityPoll(
        string $connectionId,
        array $communityIds,
        string $question,
        array $options,
        int $selectableCount,
        array $routes = [],
        ?string $operationId = null,
    ): ?array {
        return $this->request('POST', '/connections/' . rawurlencode($connectionId) . '/broadcasts/queue', [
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

    /**
     * @param list<string> $recipients
     * @return array<string, mixed>|null
     */
    public function sendContactBroadcast(
        string $connectionId,
        array $recipients,
        string $message,
        string $operationId,
    ): ?array {
        return $this->request(
            'POST',
            '/connections/' . rawurlencode($connectionId) . '/direct-broadcasts',
            [
                'recipients' => array_values(array_unique($recipients)),
                'message' => $message,
                'operationId' => $operationId,
            ],
            120,
        );
    }

    /**
     * Sends media directly to an individual contact, localizing HTTPS URLs through external workers when enabled.
     *
     * @return array<string, mixed>|null
     */
    public function sendDirectMessage(
        string $connectionId,
        string $recipient,
        string $caption,
        string $media,
        string $messageType,
        ?string $filename,
        string $operationId,
    ): ?array {
        $localizedMedia = (string) $this->egressHttp->localizeMedia($media, $messageType);

        return $this->request(
            'POST',
            '/connections/' . rawurlencode($connectionId) . '/direct-messages',
            [
                'recipient' => $recipient,
                'caption' => $caption,
                'media' => $localizedMedia,
                'imagePath' => $messageType === 'image' ? $localizedMedia : null,
                'messageType' => $messageType,
                'filename' => $filename,
                'operationId' => $operationId,
            ],
            60,
        );
    }

    /**
     * Reads the persisted direct-send outcome without replaying an uncertain message.
     *
     * @return array<string, mixed>|null
     */
    public function directSendOperationStatus(string $connectionId, string $operationId): ?array
    {
        if (preg_match('/^[A-Za-z0-9:._-]{8,128}$/D', $operationId) !== 1) {
            throw new InvalidArgumentException('Identificador de operação inválido.');
        }

        return $this->request(
            'GET',
            '/connections/' . rawurlencode($connectionId) . '/direct-send-operations/' . rawurlencode($operationId),
        );
    }

    /**
     * @param list<string> $recipients
     * @return array<string, mixed>|null
     */
    public function queueContactBroadcast(
        string $connectionId,
        array $recipients,
        string $message,
        string $operationId,
    ): ?array {
        return $this->request(
            'POST',
            '/connections/' . rawurlencode($connectionId) . '/direct-broadcasts/queue',
            [
                'recipients' => array_values(array_unique($recipients)),
                'message' => $message,
                'operationId' => $operationId,
            ],
            20,
        );
    }

    /**
     * @param list<string> $connectionIds
     * @return array<string, mixed>|null
     */
    public function queueBlacklistEnforcement(
        array $connectionIds,
        string $participantJid,
        ?string $operationId = null,
    ): ?array {
        return $this->request(
            'POST',
            '/blacklist/enforcements',
            [
                'connectionIds' => array_values(array_unique($connectionIds)),
                'participantJid' => $participantJid,
                'operationId' => $operationId,
            ],
            20,
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    public function blacklistEnforcementStatus(string $operationId): ?array
    {
        return $this->request('GET', '/blacklist/enforcements/' . rawurlencode($operationId));
    }

    /**
     * @return array<string, mixed>|null
     */
    public function broadcastStatus(string $connectionId, string $jobId): ?array
    {
        return $this->request(
            'GET',
            '/connections/' . rawurlencode($connectionId) . '/broadcasts/' . rawurlencode($jobId),
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    public function communityModelUpdateStatus(string $connectionId, string $jobId): ?array
    {
        return $this->request(
            'GET',
            '/connections/' . rawurlencode($connectionId) . '/community-template-updates/' . rawurlencode($jobId),
        );
    }

    /**
     * "Delete for everyone" of messages sent by this connection.
     *
     * @param list<array{chatId: string, messageId: string}> $targets
     * @return array<string, mixed>|null
     */
    public function revokeMessages(string $connectionId, array $targets): ?array
    {
        return $this->request(
            'POST',
            '/connections/' . rawurlencode($connectionId) . '/messages/revoke',
            ['targets' => array_values($targets)],
            60,
        );
    }

    /**
     * Queries by stable operation ID when the job creation response was lost.
     *
     * @return array<string, mixed>|null
     */
    public function broadcastOperationStatus(string $connectionId, string $operationId): ?array
    {
        if (preg_match('/^[A-Za-z0-9:._-]{8,128}$/D', $operationId) !== 1) {
            throw new InvalidArgumentException('Identificador de operação inválido.');
        }

        return $this->request(
            'GET',
            '/connections/' . rawurlencode($connectionId) . '/broadcast-operations/' . rawurlencode($operationId),
        );
    }

    /**
     * @param list<array{communityId: string, communityName: string}> $targets
     * @return array<string, mixed>|null
     */
    public function scheduleCommunityModelUpdate(
        string $connectionId,
        array $targets,
        string $communityDescription,
        ?string $picturePath,
        string $scheduledAt,
        ?string $operationId = null,
        ?string $pictureSha256 = null,
    ): ?array {
        return $this->request(
            'POST',
            '/connections/' . rawurlencode($connectionId) . '/community-template-updates/schedule',
            [
                'targets' => $targets,
                'communityDescription' => $communityDescription,
                'picturePath' => $picturePath,
                'scheduledAt' => $scheduledAt,
                'operationId' => $operationId,
                'pictureSha256' => $pictureSha256,
            ],
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    public function communityModelOperationStatus(string $connectionId, string $operationId): ?array
    {
        return $this->request(
            'GET',
            '/connections/' . rawurlencode($connectionId) . '/community-template-operations/' . rawurlencode($operationId),
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    public function rescheduleCommunityModelUpdate(
        string $connectionId,
        string $jobId,
        string $scheduledAt,
        ?string $expectedScheduledAt = null,
        ?string $rescheduleOperationId = null,
    ): ?array {
        return $this->request(
            'PATCH',
            '/connections/' . rawurlencode($connectionId) . '/community-template-updates/' . rawurlencode($jobId),
            [
                'scheduledAt' => $scheduledAt,
                'expectedScheduledAt' => $expectedScheduledAt,
                'rescheduleOperationId' => $rescheduleOperationId,
            ],
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    public function cancelCommunityModelUpdate(string $connectionId, string $jobId): ?array
    {
        return $this->request(
            'DELETE',
            '/connections/' . rawurlencode($connectionId) . '/community-template-updates/' . rawurlencode($jobId),
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    public function groupMetadata(string $connectionId, string $groupId): ?array
    {
        return $this->request(
            'GET',
            '/connections/' . rawurlencode($connectionId) . '/groups/' . rawurlencode($groupId),
        );
    }

    /**
     * @param array<string, mixed>|null $payload
     * @return array<string, mixed>|null
     */
    private function request(string $method, string $path, ?array $payload = null, int $timeout = 12): ?array
    {
        $this->lastError = null;

        $resolvedBaseUrl = rtrim(
            $this->baseUrl ?? (is_string(config('grupizo.whatsapp.connector_url')) ? (string) config('grupizo.whatsapp.connector_url') : ''),
            '/',
        );
        $resolvedToken = $this->apiToken ?? (is_string(config('grupizo.whatsapp.api_token')) ? (string) config('grupizo.whatsapp.api_token') : '');
        if ($resolvedBaseUrl === '' || $resolvedToken === '') {
            return null;
        }

        $options = $payload === null ? [] : ['json' => $payload];

        try {
            $response = $this->http
                ->connectTimeout(3)
                ->timeout(max(3, min(90, $timeout)))
                ->acceptJson()
                ->withToken($resolvedToken)
                ->send($method, $resolvedBaseUrl . $path, $options);
        } catch (Throwable) {
            $this->lastError = [
                'code' => 'WHATSAPP_OPERATION_FAILED',
                'message' => 'Não foi possível concluir a operação no WhatsApp.',
                'retryable' => false,
                'status_code' => 0,
                'retry_after_ms' => null,
            ];

            return null;
        }

        $statusCode = $response->status();
        $body = $response->body();

        if ($statusCode < 200 || $statusCode >= 300) {
            $decoded = json_decode($body, true);
            $code = is_array($decoded) && is_string($decoded['code'] ?? null)
                ? mb_substr($decoded['code'], 0, 80)
                : ($statusCode === 429 ? 'WHATSAPP_RATE_LIMIT' : 'WHATSAPP_OPERATION_FAILED');
            $sanitizedMessage = is_array($decoded) && is_string($decoded['error'] ?? null)
                ? mb_substr(trim(preg_replace('/[\p{C}]+/u', ' ', $decoded['error']) ?? ''), 0, 300)
                : '';

            $this->lastError = [
                'code' => $code,
                'message' => $sanitizedMessage !== '' ? $sanitizedMessage : 'Não foi possível concluir a operação no WhatsApp.',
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
