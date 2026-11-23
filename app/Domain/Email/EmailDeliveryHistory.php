<?php

declare(strict_types=1);

namespace App\Domain\Email;

use App\Domain\Accounts\InstallationAdministration;
use Illuminate\Database\DatabaseManager;
use LogicException;
use stdClass;

final class EmailDeliveryHistory
{
    public function __construct(
        private readonly InstallationAdministration $administration,
        private readonly DatabaseManager $database,
    ) {
    }

    /**
     * @return list<array{id: int, template_key: ?string, provider: string, status: string,
     *     attempts: int, max_attempts: int, created_at: string, sent_at: ?string, delivered_at: ?string}>
     */
    public function recent(int $actor, int $limit = 10): array
    {
        if (!$this->administration->isAdministrator($actor)) {
            throw new LogicException('installation_administrator_required');
        }

        return $this->database->connection()->table('email_logs')
            ->orderByDesc('created_at')->orderByDesc('id')->limit(max(1, min(100, $limit)))
            ->get(['id', 'template_key', 'provider', 'status', 'attempts', 'max_attempts', 'created_at', 'sent_at', 'delivered_at'])
            ->map(static fn (stdClass $row): array => [
                'id' => (int) $row->id,
                'template_key' => $row->template_key === null ? null : (string) $row->template_key,
                'provider' => (string) $row->provider,
                'status' => (string) $row->status,
                'attempts' => (int) $row->attempts,
                'max_attempts' => (int) $row->max_attempts,
                'created_at' => (string) $row->created_at,
                'sent_at' => $row->sent_at === null ? null : (string) $row->sent_at,
                'delivered_at' => $row->delivered_at === null ? null : (string) $row->delivered_at,
            ])->values()->all();
    }
}
