<?php

declare(strict_types=1);

namespace App\Domain\Groups;

use Closure;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Confirms or reconciles WhatsApp Community creation with an idempotent creation key.
 */
final class CommunityCreationService
{
    /**
     * @param Closure(string, array<string, mixed>): ?array<string, mixed> $create
     * @param Closure(string, string): ?array<string, mixed> $status
     */
    public function __construct(
        private readonly Closure $create,
        private readonly Closure $status,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function createAndConfirm(string $connectionId, array $payload): array
    {
        $creationKey = $payload['creationKey'] ?? null;
        if (
            $connectionId === ''
            || !is_string($creationKey)
            || preg_match('/^[a-f0-9]{32}$/D', $creationKey) !== 1
        ) {
            throw new InvalidArgumentException('Identidade da criação inválida.');
        }

        try {
            $created = ($this->create)($connectionId, $payload);
        } catch (Throwable $error) {
            $this->logger?->warning('Community creation returned without immediate response.', [
                'exception' => $error::class,
            ]);
            $created = null;
        }

        if (
            is_array($created)
            && self::validCommunityId($created['communityId'] ?? null)
            && ($created['status'] ?? 'created') === 'created'
        ) {
            return $created;
        }

        try {
            $saved = ($this->status)($connectionId, $creationKey);
        } catch (Throwable $error) {
            $this->logger?->warning('Community creation status lookup unavailable.', [
                'exception' => $error::class,
            ]);
            $saved = null;
        }

        if (
            is_array($saved)
            && ($saved['status'] ?? null) === 'created'
            && self::validCommunityId($saved['communityId'] ?? null)
        ) {
            return $saved;
        }

        return [
            'status' => 'pending_confirmation',
            'communityId' => null,
            'externalCommunityId' => is_array($saved) && self::validCommunityId($saved['externalCommunityId'] ?? null)
                ? (string) $saved['externalCommunityId']
                : null,
        ];
    }

    /**
     * Read-only recovery after a creation POST may have reached WhatsApp. Never creates a Community.
     *
     * @return array<string, mixed>
     */
    public function inspectCreation(string $connectionId, string $creationKey): array
    {
        if ($connectionId === '' || preg_match('/^[a-f0-9]{32}$/D', $creationKey) !== 1) {
            throw new InvalidArgumentException('Identidade da criação inválida.');
        }

        $saved = ($this->status)($connectionId, $creationKey);
        if (
            is_array($saved)
            && ($saved['status'] ?? null) === 'created'
            && self::validCommunityId($saved['communityId'] ?? null)
        ) {
            return $saved;
        }

        return [
            'status' => 'pending_confirmation',
            'communityId' => null,
            'externalCommunityId' => is_array($saved) && self::validCommunityId($saved['externalCommunityId'] ?? null)
                ? (string) $saved['externalCommunityId']
                : null,
        ];
    }

    private static function validCommunityId(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[0-9-]{8,96}@g\.us$/D', $value) === 1;
    }
}
