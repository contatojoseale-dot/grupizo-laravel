<?php

declare(strict_types=1);

namespace App\Domain\Mcp;

use App\Domain\Groups\GroupRepository;
use App\Domain\Security\AuditLogger;
use App\Domain\WhatsApp\WhatsAppAccountRepository;
use App\Domain\WhatsApp\WhatsAppConnector;
use Closure;
use DomainException;
use InvalidArgumentException;

/** Sincroniza somente o catálogo do número autorizado, como a página de Grupos. */
final class McpGroupTools
{
    private Closure $connectionStatus;
    private Closure $availableEntities;

    /**
     * @param null|Closure $connectionStatus
     * @param null|Closure $availableEntities
     */
    public function __construct(private McpTokenContext $context, ?Closure $connectionStatus = null, ?Closure $availableEntities = null)
    {
        $this->connectionStatus = $connectionStatus ?? static fn (string $id): ?array => app(WhatsAppConnector::class)->connectionStatus($id);
        $this->availableEntities = $availableEntities ?? static fn (string $id): ?array => app(WhatsAppConnector::class)->availableGroupEntities($id);
    }

    /** @return array<string,mixed> */
    public function sync(int $clientId, int $whatsappAccountId): array
    {
        $this->context->requireClient($clientId, McpScopes::SYNC_GROUPS);
        if ($whatsappAccountId < 1) {
            throw new InvalidArgumentException('Número inválido.');
        }
        $account = app(WhatsAppAccountRepository::class)->findOwned($whatsappAccountId, $this->context->userId());
        if (!is_array($account) || (int) $account['client_id'] !== $clientId) {
            throw new DomainException('Número não pertence ao cliente autorizado.');
        }
        $connectionId = (string) $account['connection_id'];
        if ($connectionId === '' || (string) $account['connection_status'] !== 'connected'
            || (string) (($this->connectionStatus)($connectionId)['status'] ?? '') !== 'connected') {
            throw new DomainException('Número desconectado; nenhum catálogo foi alterado.');
        }
        $available = ($this->availableEntities)($connectionId);
        if (!is_array($available) || !is_array($available['groups'] ?? null)
            || !is_array($available['communities'] ?? null) || !array_is_list($available['groups'])
            || !array_is_list($available['communities']) || ($available['operation']['stale'] ?? false) === true) {
            throw new DomainException('O conector não forneceu um catálogo completo e atual; nenhuma entrada foi marcada como ausente.');
        }
        $entities = [];
        foreach ($available['groups'] as $group) {
            if (!is_array($group) || !self::validEntity($group['groupId'] ?? null, $group['memberCount'] ?? null)) {
                throw new DomainException('Grupo inválido retornado pelo conector; catálogo preservado.');
            }
            $entities[] = [...$group, 'entityType' => 'group'];
        }
        foreach ($available['communities'] as $community) {
            if (!is_array($community) || !self::validEntity($community['communityId'] ?? null, $community['memberCount'] ?? null)) {
                throw new DomainException('Comunidade inválida retornada pelo conector; catálogo preservado.');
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
        app(GroupRepository::class)->synchronizeAccount(
            $whatsappAccountId,
            $this->context->userId(),
            $entities,
            function () use ($clientId, $whatsappAccountId, $entities): void {
                app(AuditLogger::class)->recordStrict('mcp_whatsapp_groups_synchronized', $this->context->userId(), [
                    'client_id' => $clientId, 'resource_type' => 'whatsapp_account', 'resource_id' => $whatsappAccountId,
                    'mcp_tool' => 'grupizo_group_sync', 'mcp_grant_id' => $this->context->authorizationId(),
                    'mcp_app_hash' => hash('sha256', $this->context->oauthClientId()),
                    'entity_count' => count($entities),
                ]);
            }
        );
        return ['client_id' => $clientId, 'whatsapp_account_id' => $whatsappAccountId,
            'groups' => count($available['groups']), 'communities' => count($available['communities']),
            'status' => 'synchronized'];
    }

    private static function validEntity(mixed $jid, mixed $count): bool
    {
        return is_string($jid) && preg_match('/^[0-9-]{8,96}@g\.us$/D', $jid) === 1
            && filter_var($count, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 65_535]]) !== false;
    }
}
