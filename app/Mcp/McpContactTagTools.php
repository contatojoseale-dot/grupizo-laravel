<?php

declare(strict_types=1);

/** Uses the panel repository; never sends messages or implicitly creates contacts. */
final class McpContactTagTools
{
    public function __construct(private McpTokenContext $context)
    {
    }

    /** @return array<string,mixed> */
    public function create(int $clientId, string $name, string $idempotencyKey): array
    {
        $this->context->requireClient($clientId, McpScopes::CREATE_CONTACT_TAGS);
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
        return McpIdempotency::execute(
            $this->context,
            $clientId,
            McpScopes::CREATE_CONTACT_TAGS,
            'grupizo_contact_tag_create',
            $idempotencyKey,
            ['name' => $name],
            fn (): array => ['client_id' => $clientId, 'tag_id' => ContactRepository::createTag($clientId, $this->context->userId(), $name), 'name' => $name],
            'mcp_contact_tag_created',
            ['resource_type' => 'contact_tag']
        );
    }

    /** @param list<int> $contactIds @return array<string,mixed> */
    public function prepare(int $clientId, array $contactIds, int $tagId, bool $remove, string $idempotencyKey): array
    {
        $this->context->requireClient($clientId, McpScopes::BULK_CONTACT_TAGS);
        $ids = self::ids($contactIds);
        $snapshot = $this->snapshot($clientId, $ids, $tagId);
        $version = self::version($snapshot);
        $approval = McpApprovals::prepare(
            $this->context,
            $clientId,
            McpScopes::BULK_CONTACT_TAGS,
            'grupizo_contacts_tag_bulk',
            self::parameters($ids, $tagId, $remove, $version),
            ['action' => __('settings.mcp.tag_bulk_' . ($remove ? 'remove' : 'add')),
                'resource' => $snapshot['name'] . ' · ' . count($ids) . ' ' . __('settings.mcp.tag_bulk_contacts'),
                'new_state' => implode(', ', $ids)],
            $idempotencyKey
        );
        return [...$approval, 'expected_version' => $version, 'contact_count' => count($ids), 'tag_id' => $tagId, 'remove' => $remove];
    }

    /** @param list<int> $contactIds @return array<string,mixed> */
    public function execute(int $clientId, array $contactIds, int $tagId, bool $remove, string $expectedVersion, string $approvalId): array
    {
        $this->context->requireClient($clientId, McpScopes::BULK_CONTACT_TAGS);
        $ids = self::ids($contactIds);
        if (preg_match('/^[a-f0-9]{64}$/D', $expectedVersion) !== 1) {
            throw new InvalidArgumentException('Versão inválida.');
        }
        $parameters = self::parameters($ids, $tagId, $remove, $expectedVersion);
        return McpIdempotency::execute(
            $this->context,
            $clientId,
            McpScopes::BULK_CONTACT_TAGS,
            'grupizo_contacts_tag_bulk',
            $approvalId,
            $parameters,
            function () use ($clientId, $ids, $tagId, $remove, $expectedVersion, $approvalId, $parameters): array {
                $snapshot = $this->snapshot($clientId, $ids, $tagId, true);
                if (!hash_equals($expectedVersion, self::version($snapshot))) {
                    throw new DomainException('Contatos ou tag alterados; prepare nova aprovação.');
                }
                McpApprovals::consume(
                    $this->context,
                    $approvalId,
                    $clientId,
                    McpScopes::BULK_CONTACT_TAGS,
                    'grupizo_contacts_tag_bulk',
                    $parameters
                );
                $changed = ContactRepository::bulkTag($clientId, $this->context->userId(), $ids, $tagId, $remove);
                return ['client_id' => $clientId, 'tag_id' => $tagId, 'contact_count' => count($ids), 'changed' => $changed, 'removed' => $remove];
            },
            'mcp_contact_tags_bulk_changed',
            ['resource_type' => 'contact_tag', 'resource_id' => $tagId, 'contact_count' => count($ids)]
        );
    }

    private static function ids(array $ids): array
    {
        if (!array_is_list($ids) || count($ids) < 1 || count($ids) > 500
            || array_filter($ids, static fn ($id): bool => !is_int($id) || $id < 1) !== []
            || count(array_unique($ids)) !== count($ids)) {
            throw new InvalidArgumentException('Selecione de 1 a 500 IDs distintos de contatos.');
        }
        sort($ids, SORT_NUMERIC);
        return $ids;
    }

    private function snapshot(int $clientId, array $ids, int $tagId, bool $lock = false): array
    {
        $pdo = Database::connection();
        // Same lock order as bulkTag: contacts, then tag. Lock contact rows, not an outer join.
        $query = $pdo->prepare('SELECT id, phone FROM contacts WHERE client_id=? AND id IN ('
            . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY id'
            . ($lock && Database::supportsForUpdate() ? ' FOR UPDATE' : ''));
        $query->execute([$clientId, ...$ids]);
        $contacts = $query->fetchAll();
        if (count($contacts) !== count($ids)) {
            throw new DomainException('Contato não autorizado.');
        }
        $tag = $pdo->prepare('SELECT name FROM contact_tags WHERE id=? AND client_id=?'
            . ($lock && Database::supportsForUpdate() ? ' FOR UPDATE' : ''));
        $tag->execute([$tagId, $clientId]);
        $name = $tag->fetchColumn();
        if (!is_string($name)) {
            throw new DomainException('Tag não autorizada.');
        }
        $assignments = $pdo->prepare('SELECT contact_id FROM contact_tag_assignments WHERE tag_id=? AND contact_id IN ('
            . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY contact_id');
        $assignments->execute([$tagId, ...$ids]);
        return ['name' => $name, 'contacts' => $contacts, 'assigned' => array_map('intval', $assignments->fetchAll(PDO::FETCH_COLUMN))];
    }

    private static function version(array $snapshot): string
    {
        return hash('sha256', json_encode($snapshot, JSON_THROW_ON_ERROR));
    }
    private static function parameters(array $ids, int $tag, bool $remove, string $version): array
    {
        return ['contact_ids' => $ids, 'tag_id' => $tag, 'remove' => $remove, 'expected_version' => $version];
    }
}
