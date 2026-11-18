<?php

declare(strict_types=1);

namespace App\Http\Controllers\Groups;

use App\Domain\Clients\ClientContext;
use App\Domain\Groups\GroupOperationGuard;
use App\Domain\Groups\GroupRepository;
use App\Domain\Media\ManagedMedia;
use App\Domain\Security\AuditLogger;
use App\Domain\WhatsApp\WhatsAppAccountRepository;
use App\Domain\WhatsApp\WhatsAppConnectionSynchronizer;
use App\Domain\WhatsApp\WhatsAppConnector;
use App\Http\Controllers\Controller;
use App\Http\Requests\Groups\GroupActionRequest;
use App\Models\User;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use LogicException;
use Throwable;

/**
 * Tela de Grupos e Comunidades do cliente ativo (antes public/groups.php).
 */
final class GroupsController extends Controller
{
    private const PER_PAGE = 12;

    /** Erros do conector cuja mensagem já é clara para quem usa o painel. */
    private const FRIENDLY_CONNECTOR_ERRORS = [
        'WHATSAPP_RATE_LIMIT',
        'WHATSAPP_DESTINATION_INACCESSIBLE',
        'WHATSAPP_TEMPORARILY_UNAVAILABLE',
    ];

    public function __construct(
        private readonly ClientContext $clientContext,
        private readonly GroupRepository $groups,
        private readonly WhatsAppConnector $connector,
    ) {
    }

    public function index(Request $request, WhatsAppAccountRepository $accounts): View|RedirectResponse
    {
        $userId = $this->userId($request);
        $client = $this->clientContext->current($userId, $request);
        if ($client === null) {
            return redirect()->route('dashboard');
        }

        $filters = $this->filters($request);
        $page = $this->groups->paginateForClient($client['id'], $userId, $filters);
        $options = $this->groups->filterOptions($client['id'], $userId);
        $total = (int) $page['total'];

        return view('groups.index', [
            'activeClient' => $client,
            'filters' => $filters,
            'groups' => $page['items'],
            'total' => $total,
            'totalPages' => max(1, (int) ceil($total / max(1, (int) $page['per_page']))),
            'options' => $options,
            'hasAccounts' => $accounts->allForClientOwned($client['id'], $userId) !== [],
            'connectedCount' => count(array_filter(
                $options['accounts'],
                static fn (array $account): bool => ($account['connection_status'] ?? null) === 'connected',
            )),
            'lastSynchronizedAt' => $this->localDate($this->groups->lastSynchronizedAtForClient($client['id'], $userId)),
        ]);
    }

    public function update(
        GroupActionRequest $request,
        WhatsAppAccountRepository $accounts,
        WhatsAppConnectionSynchronizer $synchronizer,
        GroupOperationGuard $guard,
        ManagedMedia $media,
        AuditLogger $audit,
    ): RedirectResponse {
        $userId = $this->userId($request);
        $client = $this->clientContext->current($userId, $request);
        if ($client === null) {
            return redirect()->route('dashboard');
        }
        $clientId = $client['id'];
        $temporaryImage = null;

        try {
            if ($request->action() === 'synchronize') {
                $message = $this->synchronize($request, $clientId, $userId, $accounts, $synchronizer, $audit);
            } else {
                $groupId = (int) $request->groupId();
                $group = $this->connectedOwnedEntity($groupId, $clientId, $userId);
                $isCommunity = ($group['entity_type'] ?? 'group') === 'community';
                if (in_array($request->action(), ['edit', 'remove'], true) && $guard->hasBlockingCatalogMutation($groupId, (string) $group['group_jid'])) {
                    throw new LogicException(__('groups.errors.metadata_edit_pending'));
                }

                if ($request->action() === 'edit') {
                    $temporaryImage = $media->stageUploadedImage(
                        $request->uploadedImage('group_image'),
                        $isCommunity ? 'campaign-community-uploads' : 'campaign-group-uploads',
                        __('groups.media.photo'),
                    );
                    $message = $this->edit($request, $group, $isCommunity, $clientId, $userId, $temporaryImage, $audit);
                } elseif ($request->action() === 'send') {
                    $temporaryImage = $media->stageUploadedImage($request->uploadedImage('message_image'), 'campaign-message-uploads', __('groups.media.message'));
                    if ($request->message() === '' && $temporaryImage === null) {
                        throw new LogicException(__('groups.validation.message'));
                    }
                    $message = $this->send($request, $group, $isCommunity, $userId, $temporaryImage, $audit);
                } else {
                    $message = $this->leave($request, $group, $isCommunity, $clientId, $userId, $audit);
                }
            }
        } catch (LogicException $exception) {
            return back()->withErrors(['action' => $exception->getMessage()]);
        } catch (Throwable $exception) {
            Log::error('Falha ao gerenciar grupo.', ['exception' => $exception::class, 'message' => $exception->getMessage()]);

            return back()->withErrors(['action' => __('groups.errors.action')]);
        } finally {
            if (is_string($temporaryImage) && is_file($temporaryImage)) {
                @unlink($temporaryImage);
            }
        }

        return redirect()->route('groups.index')->with('success', $message);
    }

    private function synchronize(
        GroupActionRequest $request,
        int $clientId,
        int $userId,
        WhatsAppAccountRepository $accounts,
        WhatsAppConnectionSynchronizer $synchronizer,
        AuditLogger $audit,
    ): string {
        $connectedAccounts = array_values(array_filter(
            $synchronizer->synchronize($accounts->allForClientOwned($clientId, $userId)),
            static fn (array $account): bool => (string) ($account['connection_status'] ?? '') === 'connected',
        ));
        if ($connectedAccounts === []) {
            throw new LogicException(__('groups.errors.sync_connection'));
        }

        $synchronized = 0;
        $failed = 0;
        foreach ($connectedAccounts as $account) {
            try {
                $available = $this->connector->availableGroupEntities((string) $account['connection_id']);
                if (!is_array($available) || (($available['operation']['stale'] ?? false) === true)) {
                    $failed++;
                    continue;
                }
                $this->groups->synchronizeAccount((int) $account['id'], $userId, $this->entitiesFrom($available));
                $synchronized++;
            } catch (Throwable $exception) {
                $failed++;
                Log::warning('Falha ao sincronizar grupos de um número.', ['account_id' => (int) $account['id'], 'message' => $exception->getMessage()]);
            }
        }

        if ($synchronized === 0) {
            throw new LogicException($this->connectorMessage(__('groups.errors.sync')));
        }
        $audit->record('whatsapp_groups_synchronized', $userId, [
            'client_id' => $clientId,
            'accounts_synchronized' => $synchronized,
            'accounts_failed' => $failed,
        ], $request);

        return $failed === 0
            ? __('groups.success.sync')
            : trans_choice('groups.sync.partial', $synchronized, ['failed' => $failed]);
    }

    /**
     * Grupos e comunidades no formato que o GroupRepository grava.
     *
     * @param array<string, mixed> $available
     * @return list<array<string, mixed>>
     */
    private function entitiesFrom(array $available): array
    {
        $entities = [];
        foreach (is_array($available['groups'] ?? null) ? $available['groups'] : [] as $group) {
            if (is_array($group)) {
                $entities[] = $group + ['entityType' => 'group'];
            }
        }
        foreach (is_array($available['communities'] ?? null) ? $available['communities'] : [] as $community) {
            if (!is_array($community)) {
                continue;
            }
            $entities[] = [
                'groupId' => (string) ($community['communityId'] ?? ''),
                'entityType' => 'community',
                'name' => (string) ($community['name'] ?? ''),
                'description' => (string) ($community['description'] ?? ''),
                'memberCount' => (int) ($community['memberCount'] ?? 0),
                'pictureUrl' => is_string($community['pictureUrl'] ?? null) ? $community['pictureUrl'] : null,
                'inviteUrl' => is_string($community['inviteUrl'] ?? null) ? $community['inviteUrl'] : null,
            ];
        }

        return $entities;
    }

    /** @param array<string, mixed> $group */
    private function edit(
        GroupActionRequest $request,
        array $group,
        bool $isCommunity,
        int $clientId,
        int $userId,
        ?string $image,
        AuditLogger $audit,
    ): string {
        $groupId = (int) $group['id'];
        $name = $request->groupName();
        $description = $request->groupDescription();
        // O painel não renova convites ao editar; cada tipo usa a operação nativa do conector.
        $updated = $isCommunity
            ? $this->connector->updateCommunity((string) $group['connection_id'], (string) $group['group_jid'], $name, $description, $image)
            : $this->connector->applyGroupTemplate((string) $group['connection_id'], (string) $group['group_jid'], $name, $description, $image, false);
        if (!is_array($updated)) {
            $this->markInaccessible($groupId, $clientId, $userId);
            throw new LogicException($this->connectorMessage(__($isCommunity ? 'groups.errors.update_community' : 'groups.errors.update_group')));
        }

        $this->groups->updateSnapshot($groupId, $clientId, $userId, $name, $description, is_string($updated['pictureUrl'] ?? null) ? $updated['pictureUrl'] : null);
        $audit->record('whatsapp_group_updated', $userId, ['group_catalog_id' => $groupId], $request);

        return __($isCommunity ? 'groups.success.update_community' : 'groups.success.update_group');
    }

    /** @param array<string, mixed> $group */
    private function send(GroupActionRequest $request, array $group, bool $isCommunity, int $userId, ?string $image, AuditLogger $audit): string
    {
        $groupId = (int) $group['id'];
        $operationId = $request->operationId();
        $type = $image !== null ? 'image' : 'text';
        $sent = $isCommunity
            ? $this->connector->sendCommunityAnnouncement((string) $group['connection_id'], (string) $group['group_jid'], $request->message(), $image, $type, null, $operationId)
            : $this->connector->sendGroupMessage((string) $group['connection_id'], (string) $group['group_jid'], $request->message(), $image, $type, null, $operationId);
        $confirmed = is_array($sent) && ($sent['status'] ?? null) === 'sent' && is_string($sent['messageId'] ?? null) && $sent['messageId'] !== '';
        if (!$confirmed) {
            $audit->record('whatsapp_group_message_unconfirmed', $userId, ['group_catalog_id' => $groupId, 'operation_id' => $operationId], $request);
            throw new LogicException(__('groups.errors.send'));
        }
        $audit->record('whatsapp_group_message_sent', $userId, [
            'group_catalog_id' => $groupId,
            'with_image' => $image !== null,
            'operation_id' => $operationId,
        ], $request);

        return $isCommunity ? __('groups.success.send_community') : __('groups.success.send_group');
    }

    /** @param array<string, mixed> $group */
    private function leave(GroupActionRequest $request, array $group, bool $isCommunity, int $clientId, int $userId, AuditLogger $audit): string
    {
        $groupId = (int) $group['id'];
        $left = $this->connector->leaveGroup((string) $group['connection_id'], (string) $group['group_jid']);
        if (!is_array($left) || ($left['status'] ?? null) !== 'left') {
            $this->markInaccessible($groupId, $clientId, $userId);
            throw new LogicException($this->connectorMessage(__($isCommunity ? 'groups.errors.leave_community' : 'groups.errors.leave_group')));
        }
        $this->groups->removeAfterLeave($groupId, $clientId, $userId);
        $audit->record('whatsapp_group_left', $userId, ['group_catalog_id' => $groupId, 'campaign_id' => $group['campaign_id'] ?? null], $request);

        return __($isCommunity ? 'groups.success.leave_community' : 'groups.success.leave_group');
    }

    /**
     * O item precisa ser do cliente ativo, estar disponível e o número dele precisa estar conectado agora.
     *
     * @return array<string, mixed>
     */
    private function connectedOwnedEntity(int $groupId, int $clientId, int $userId): array
    {
        $group = $this->groups->findOwned($groupId, $clientId, $userId);
        if (!is_array($group)) {
            throw new LogicException(__('groups.errors.missing'));
        }
        if ((string) ($group['availability_status'] ?? 'active') !== 'active') {
            throw new LogicException(__('groups.errors.unavailable'));
        }
        $status = $this->connector->connectionStatus((string) $group['connection_id']);
        if (!is_array($status) || ($status['status'] ?? null) !== 'connected') {
            throw new LogicException(__('groups.errors.disconnected'));
        }

        return $group;
    }

    private function markInaccessible(int $groupId, int $clientId, int $userId): void
    {
        if (($this->connector->lastError()['code'] ?? null) === 'WHATSAPP_DESTINATION_INACCESSIBLE') {
            $this->groups->markUnavailable($groupId, $clientId, $userId, 'inaccessible', 'WHATSAPP_DESTINATION_INACCESSIBLE');
        }
    }

    private function connectorMessage(string $fallback): string
    {
        $error = $this->connector->lastError();
        if (
            is_array($error)
            && in_array((string) ($error['code'] ?? ''), self::FRIENDLY_CONNECTOR_ERRORS, true)
            && is_string($error['message'] ?? null)
            && trim($error['message']) !== ''
        ) {
            return $error['message'];
        }

        return $fallback;
    }

    /**
     * @return array{search: string, status: string, entity_type: string, availability: string, account_id: ?int, campaign_id: ?int, campaign: string, sort: string, page: int, per_page: int}
     */
    private function filters(Request $request): array
    {
        $text = static fn (string $name, string $default = ''): string => is_string($request->query($name)) ? (string) $request->query($name) : $default;
        $positive = static function (mixed $value): ?int {
            $number = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

            return is_int($number) ? $number : null;
        };
        $status = $text('status');
        $type = $text('type');
        $sort = $text('sort', 'name');

        return [
            'search' => mb_substr(trim($text('q')), 0, 120),
            'status' => in_array($status, ['connected', 'disconnected'], true) ? $status : '',
            'entity_type' => in_array($type, ['group', 'community'], true) ? $type : '',
            'availability' => $text('availability', 'active') === 'unavailable' ? 'unavailable' : 'active',
            'account_id' => $positive($request->query('number')),
            'campaign_id' => $positive($request->query('campaign')),
            'campaign' => $text('campaign'),
            'sort' => in_array($sort, ['name', 'members', 'recent', 'number'], true) ? $sort : 'name',
            'page' => $positive($request->query('page')) ?? 1,
            'per_page' => self::PER_PAGE,
        ];
    }

    private function localDate(?string $utc): ?DateTimeImmutable
    {
        if ($utc === null) {
            return null;
        }
        try {
            return (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('America/Sao_Paulo'));
        } catch (Throwable) {
            return null;
        }
    }

    private function userId(Request $request): int
    {
        $user = $request->user();

        return $user instanceof User ? (int) $user->id : 0;
    }
}
