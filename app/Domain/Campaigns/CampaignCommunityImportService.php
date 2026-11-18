<?php

declare(strict_types=1);

namespace App\Domain\Campaigns;

use App\Domain\WhatsApp\WhatsAppConnector;
use Closure;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/** Confirms the remote model and invite before a reserved Community is activated. */
final class CampaignCommunityImportService
{
    public function __construct(
        private readonly Closure $update,
        private readonly Closure $invite,
        private readonly ?Closure $status = null,
        private readonly ?Closure $connectorNeverStarted = null
    ) {
    }

    public static function production(): self
    {
        return new self(
            static fn (array $reserved): ?array => app(WhatsAppConnector::class)->importCommunityUpdate(
                $reserved['connection_id'],
                $reserved['community_id'],
                $reserved['creation_key'],
                $reserved['community_name'],
                $reserved['community_description'],
                $reserved['community_image_path'],
            ),
            static fn (array $reserved): ?array => app(WhatsAppConnector::class)->communityInvite(
                $reserved['connection_id'],
                $reserved['community_id'],
            ),
            static fn (array $reserved): ?array => app(WhatsAppConnector::class)->communityImportStatus(
                $reserved['connection_id'],
                $reserved['community_id'],
                $reserved['creation_key'],
                true,
            ),
            static fn (): bool => (int) (app(WhatsAppConnector::class)->lastError()['status_code'] ?? 0) === 404,
        );
    }

    /**
     * @param array<string,mixed> $reserved
     * @return array<mixed>
     */
    public function confirmRemoteSteps(array $reserved): array
    {
        $communityId = $reserved['community_id'] ?? null;
        if (!is_string($communityId) || preg_match('/^[0-9-]{8,96}@g\.us$/D', $communityId) !== 1) {
            throw new InvalidArgumentException('Identificador da Comunidade inválido.');
        }
        if ($this->status !== null && (!is_string($reserved['creation_key'] ?? null)
            || preg_match('/^[a-f0-9]{32}$/D', $reserved['creation_key']) !== 1)) {
            throw new InvalidArgumentException('Identidade da importação inválida.');
        }
        try {
            $updated = ($this->update)($reserved);
        } catch (Throwable $error) {
            Log::warning('Importação de Comunidade sem resposta imediata: ' . $error::class);
            $updated = null;
        }
        if ($this->status !== null && (!is_array($updated) || ($updated['status'] ?? null) !== 'completed')) {
            try {
                $updated = ($this->status)($reserved);
            } catch (Throwable $error) {
                Log::warning('Status da importação indisponível: ' . $error::class);
            }
        }
        if (!is_array($updated) || !hash_equals($communityId, (string) ($updated['communityId'] ?? ''))
            || ($this->status !== null && ($updated['status'] ?? null) !== 'completed')
            || !empty($updated['warnings'])) {
            throw new RuntimeException('A atualização da Comunidade no WhatsApp não foi integralmente confirmada.');
        }
        $invite = ($this->invite)($reserved);
        $inviteUrl = is_array($invite) ? ($invite['inviteUrl'] ?? null) : null;
        if (!is_string($inviteUrl)
            || preg_match('#^https://chat\.whatsapp\.com/[A-Za-z0-9_-]{8,64}$#D', $inviteUrl) !== 1) {
            throw new RuntimeException('O convite da Comunidade ainda não foi confirmado pelo WhatsApp.');
        }
        return ['inviteUrl' => $inviteUrl];
    }

    /**
     * Read-only reconciliation after a lost response; never invokes the update closure. Returns not_started only when the connector has no record of the key.
     * @param array<mixed> $reserved
     * @return array<mixed>
     */
    public function inspectRemoteSteps(array $reserved): array
    {
        if ($this->status === null || !is_string($reserved['creation_key'] ?? null)
            || preg_match('/^[a-f0-9]{32}$/D', $reserved['creation_key']) !== 1) {
            throw new InvalidArgumentException('Identidade da importação inválida.');
        }
        $communityId = $reserved['community_id'] ?? null;
        if (!is_string($communityId) || preg_match('/^[0-9-]{8,96}@g\.us$/D', $communityId) !== 1) {
            throw new InvalidArgumentException('Identificador da Comunidade inválido.');
        }
        $status = ($this->status)($reserved);
        if ($status === null && $this->connectorNeverStarted !== null && ($this->connectorNeverStarted)()) {
            // The connector ledger has no record of this key: the mutation never reached WhatsApp
            // (e.g. rejected by the rate-limit pause). Re-sending the same key is deduplicated there.
            return ['status' => 'not_started'];
        }
        if (!is_array($status) || ($status['status'] ?? null) !== 'completed'
            || !hash_equals($communityId, (string) ($status['communityId'] ?? ''))
            || !empty($status['warnings'])) {
            return ['status' => 'pending_confirmation'];
        }
        $invite = ($this->invite)($reserved);
        $inviteUrl = is_array($invite) ? ($invite['inviteUrl'] ?? null) : null;
        if (!is_string($inviteUrl)
            || preg_match('#^https://chat\.whatsapp\.com/[A-Za-z0-9_-]{8,64}$#D', $inviteUrl) !== 1) {
            return ['status' => 'pending_confirmation'];
        }
        return ['status' => 'confirmed', 'inviteUrl' => $inviteUrl];
    }
}
