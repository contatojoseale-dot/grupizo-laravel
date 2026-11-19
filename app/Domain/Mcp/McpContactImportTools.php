<?php

declare(strict_types=1);

namespace App\Domain\Mcp;

use App\Domain\Contacts\ContactCsvParser;
use App\Domain\Contacts\ContactRepository;
use App\Domain\Phone\PhoneIdentity;
use App\Support\LegacyDb;
use DomainException;
use InvalidArgumentException;
use RuntimeException;

/** Pequenos lotes estruturados usam exatamente o importador de contatos do painel. */
final class McpContactImportTools
{
    public function __construct(private McpTokenContext $context)
    {
    }

    /**
     * CSV é enviado como conteúdo base64, sem buscar URLs nem caminhos no servidor.
     * @return array<mixed>
     */
    public function prepareCsv(int $clientId, string $csvBase64, ?int $tagId, string $idempotencyKey): array
    {
        $this->authorize($clientId, $tagId);
        if ($csvBase64 === '' || strlen($csvBase64) > 96 * 1024) {
            throw new InvalidArgumentException('Arquivo CSV vazio ou acima de 64 KiB.');
        }
        $contents = base64_decode($csvBase64, true);
        if (!is_string($contents) || $contents === '' || strlen($contents) > 64 * 1024
            || str_contains($contents, "\0") || preg_match('//u', $contents) !== 1) {
            throw new InvalidArgumentException('Conteúdo CSV inválido.');
        }
        $handle = fopen('php://temp/maxmemory:65536', 'w+b');
        if ($handle === false) {
            throw new RuntimeException('Não foi possível ler o CSV.');
        }
        try {
            if (fwrite($handle, $contents) !== strlen($contents)) {
                throw new RuntimeException('Não foi possível ler o CSV.');
            }
            rewind($handle);
            $rows = ContactCsvParser::parse($handle, 20);
        } finally {
            fclose($handle);
        }
        return $this->prepare($clientId, $rows, $tagId, $idempotencyKey);
    }

    /**
     * @param list<array<string,mixed>> $rows
     * @return array<mixed>
     */
    public function prepare(int $clientId, array $rows, ?int $tagId, string $idempotencyKey): array
    {
        $this->authorize($clientId, $tagId);
        $rows = self::normalizeRows($rows);
        $state = $this->state($clientId, $rows);
        $new = count(array_filter($state, static fn (array $item): bool => $item['id'] === null));
        $parameters = self::parameters($rows, $tagId, $state);
        $prepared = app(McpApprovals::class)->prepare(
            $this->context,
            $clientId,
            McpScopes::IMPORT_CONTACTS,
            'grupizo_contacts_import',
            $parameters,
            ['action_key' => 'contacts_import', 'resource' => count($rows) . ' contato(s) · ' . $new
                . ' novo(s) · ' . (count($rows) - $new) . ' existente(s) · '
                . implode(', ', array_map(static fn (array $row): string => $row['phone'], $rows))],
            $idempotencyKey
        );
        return [...$prepared, 'rows' => $rows, 'expected_state' => $state,
            'preview' => ['found' => count($rows), 'new' => $new, 'existing' => count($rows) - $new]];
    }

    /**
     * @param list<array<string,mixed>> $rows
     * @param array<mixed> $expectedState
     * @return array<mixed>
     */
    public function import(int $clientId, array $rows, ?int $tagId, array $expectedState, string $approvalId): array
    {
        $this->authorize($clientId, $tagId);
        $rows = self::normalizeRows($rows);
        $expectedState = self::validateState($expectedState, $rows);
        $parameters = self::parameters($rows, $tagId, $expectedState);
        return app(McpIdempotency::class)->execute(
            $this->context,
            $clientId,
            McpScopes::IMPORT_CONTACTS,
            'grupizo_contacts_import',
            $approvalId,
            $parameters,
            function () use ($clientId, $rows, $tagId, $expectedState, $approvalId, $parameters): array {
                $this->authorize($clientId, $tagId);
                app(McpApprovals::class)->consume(
                    $this->context,
                    $approvalId,
                    $clientId,
                    McpScopes::IMPORT_CONTACTS,
                    'grupizo_contacts_import',
                    $parameters
                );
                $pdo = LegacyDb::connection();
                foreach ($expectedState as $item) {
                    if ($item['id'] === null) {
                        continue;
                    }
                    $lock = $pdo->prepare('SELECT id FROM contacts WHERE id = :id AND client_id = :client_id'
                        . (LegacyDb::supportsForUpdate() ? ' FOR UPDATE' : ''));
                    $lock->execute(['id' => $item['id'], 'client_id' => $clientId]);
                    if ($lock->fetchColumn() === false) {
                        throw new DomainException('Contato alterado. Prepare a importação novamente.');
                    }
                }
                if ($this->state($clientId, $rows) !== $expectedState) {
                    throw new DomainException('Contatos alterados. Prepare a importação novamente.');
                }
                $stats = app(ContactRepository::class)->importForClient($clientId, $this->context->userId(), $rows, $tagId);
                if ($stats['skipped'] !== 0 || $stats['found'] !== count($rows)) {
                    throw new RuntimeException('O importador não confirmou todos os contatos.');
                }
                return ['client_id' => $clientId, 'status' => 'imported', 'stats' => $stats];
            },
            'mcp_contacts_imported',
            ['resource_type' => 'contacts', 'import_count' => count($rows)]
        );
    }

    private function authorize(int $clientId, ?int $tagId): void
    {
        $this->context->requireClient($clientId, McpScopes::IMPORT_CONTACTS);
        $this->context->requireClient($clientId, McpScopes::CREATE_CONTACTS);
        $this->context->requireClient($clientId, McpScopes::EDIT_CONTACTS);
        if ($tagId === null) {
            return;
        }
        if ($tagId < 1) {
            throw new InvalidArgumentException('Tag inválida.');
        }
        $this->context->requireClient($clientId, McpScopes::EDIT_CONTACT_TAGS);
        $owned = app(ContactRepository::class)->tagsForClient($clientId, $this->context->userId());
        if (!in_array($tagId, array_map(static fn (array $row): int => (int) $row['id'], $owned), true)) {
            throw new DomainException('Tag não pertence ao cliente autorizado.');
        }
    }

    /**
     * @param list<array<string,mixed>> $rows
     * @return array<mixed>
     */
    private static function normalizeRows(array $rows): array
    {
        if (!array_is_list($rows) || $rows === [] || count($rows) > 20) {
            throw new InvalidArgumentException('Informe de 1 a 20 contatos por lote estruturado.');
        }
        $result = [];
        $seen = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !is_string($row['phone'] ?? null)
                || (!is_string($row['name'] ?? null) && ($row['name'] ?? null) !== null)) {
                throw new InvalidArgumentException('Nome ou telefone inválido.');
            }
            $phone = app(ContactRepository::class)->normalizePhone($row['phone']);
            $name = is_string($row['name'] ?? null) ? trim(preg_replace('/\s+/u', ' ', $row['name']) ?? '') : '';
            if ($phone === null || mb_strlen($name) > 120
                || preg_match('/[\p{C}]/u', $name) === 1
                || ($name !== '' && (preg_replace('/\D+/', '', $name) ?? '') === $phone)) {
                throw new InvalidArgumentException('Nome ou telefone inválido.');
            }
            $key = PhoneIdentity::deduplicationKey($phone) ?? $phone;
            if (isset($seen[$key])) {
                throw new InvalidArgumentException('Número repetido no mesmo lote.');
            }
            $seen[$key] = true;
            $result[] = ['name' => $name !== '' ? $name : null, 'phone' => $phone];
        }
        return $result;
    }

    /**
     * @param list<array{name:?string,phone:string}> $rows
     * @return array<mixed>
     */
    private function state(int $clientId, array $rows): array
    {
        $result = [];
        foreach ($rows as $row) {
            $id = app(ContactRepository::class)->equivalentContactId($clientId, $row['phone']);
            $contact = $id !== null ? app(ContactRepository::class)->detailsForClient($id, $clientId, $this->context->userId()) : false;
            if ($id !== null && !is_array($contact)) {
                throw new DomainException('Contato não autorizado.');
            }
            $result[] = ['phone' => $row['phone'], 'id' => $id,
                'name' => is_array($contact) && is_string($contact['name'] ?? null) ? $contact['name'] : null];
        }
        return $result;
    }

    /**
     * @param list<array<string,mixed>> $state
     * @param array<mixed> $rows
     * @return array<mixed>
     */
    private static function validateState(array $state, array $rows): array
    {
        if (!array_is_list($state) || count($state) !== count($rows)) {
            throw new InvalidArgumentException('Prévia inválida.');
        }
        $result = [];
        foreach ($state as $index => $item) {
            if (!is_array($item) || ($item['phone'] ?? null) !== $rows[$index]['phone']
                || (!is_int($item['id'] ?? null) && ($item['id'] ?? null) !== null)
                || (is_int($item['id'] ?? null) && $item['id'] < 1)
                || (!is_string($item['name'] ?? null) && ($item['name'] ?? null) !== null)) {
                throw new InvalidArgumentException('Prévia inválida.');
            }
            $result[] = ['phone' => $item['phone'], 'id' => $item['id'], 'name' => $item['name']];
        }
        return $result;
    }

    /**
     * @param list<array{name:?string,phone:string}> $rows
     * @param array<mixed> $state
     * @return array<mixed>
     */
    private static function parameters(array $rows, ?int $tagId, array $state): array
    {
        return ['rows' => $rows, 'tag_id' => $tagId, 'expected_state' => $state];
    }
}
