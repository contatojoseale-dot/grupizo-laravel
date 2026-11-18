<?php

declare(strict_types=1);

namespace App\Domain\Campaigns;

use App\Domain\WhatsApp\WhatsAppConnector;
use Closure;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

/** Reuses the connector's durable creation key; never starts a second POST to reconcile. */
final class CampaignCommunityCreationService
{
    public function __construct(private readonly Closure $create, private readonly Closure $status)
    {
    }

    public static function production(): self
    {
        return new self(
            static fn (string $connectionId, array $payload): ?array => app(WhatsAppConnector::class)->createCommunity($connectionId, $payload),
            static fn (string $connectionId, string $creationKey): ?array => app(WhatsAppConnector::class)->communityCreationReconcile($connectionId, $creationKey),
        );
    }

    /**
     * @param array<string,mixed> $payload
     * @return array<mixed>
     */
    public function createAndConfirm(string $connectionId, array $payload): array
    {
        $creationKey = $payload['creationKey'] ?? null;
        if ($connectionId === '' || !is_string($creationKey)
            || preg_match('/^[a-f0-9]{32}$/D', $creationKey) !== 1) {
            throw new InvalidArgumentException('Identidade da criação inválida.');
        }
        try {
            $created = ($this->create)($connectionId, $payload);
        } catch (Throwable $error) {
            Log::warning('Criação de Comunidade sem resposta imediata: ' . $error::class);
            $created = null;
        }
        if (is_array($created) && self::validCommunityId($created['communityId'] ?? null)
            && ($created['status'] ?? 'created') === 'created') {
            return $created;
        }
        try {
            $saved = ($this->status)($connectionId, $creationKey);
        } catch (Throwable $error) {
            Log::warning('Consulta da criação de Comunidade indisponível: ' . $error::class);
            $saved = null;
        }
        if (is_array($saved) && ($saved['status'] ?? null) === 'created'
            && self::validCommunityId($saved['communityId'] ?? null)) {
            return $saved;
        }
        return ['status' => 'pending_confirmation', 'communityId' => null,
            'externalCommunityId' => is_array($saved) && self::validCommunityId($saved['externalCommunityId'] ?? null)
                ? $saved['externalCommunityId'] : null];
    }

    /**
     * Read-only recovery after a creation POST may have reached WhatsApp. Never creates a Community.
     * @return array<mixed>
     */
    public function inspectCreation(string $connectionId, string $creationKey): array
    {
        if ($connectionId === '' || preg_match('/^[a-f0-9]{32}$/D', $creationKey) !== 1) {
            throw new InvalidArgumentException('Identidade da criação inválida.');
        }
        $saved = ($this->status)($connectionId, $creationKey);
        if (is_array($saved) && ($saved['status'] ?? null) === 'created'
            && self::validCommunityId($saved['communityId'] ?? null)) {
            return $saved;
        }
        return ['status' => 'pending_confirmation', 'communityId' => null,
            'externalCommunityId' => is_array($saved) && self::validCommunityId($saved['externalCommunityId'] ?? null)
                ? $saved['externalCommunityId'] : null];
    }

    private static function validCommunityId(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[0-9-]{8,96}@g\.us$/D', $value) === 1;
    }
}
