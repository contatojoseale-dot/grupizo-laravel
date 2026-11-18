<?php

declare(strict_types=1);

namespace App\Domain\Clients;

use Illuminate\Http\Request;

/**
 * Keeps the active client ID in the authenticated session and always re-verifies
 * ownership/access against effective_client_access on every read.
 */
final class ClientContext
{
    public const SESSION_KEY = 'grupizo_active_client_id';

    public function __construct(
        private readonly ClientService $clients,
    ) {
    }

    /**
     * @return array{id: int, user_id: int, name: string, created_at: string, updated_at: string}|null
     */
    public function current(int $userId, ?Request $request = null): ?array
    {
        $resolved = $request ?? request();
        $clientId = $resolved->hasSession() ? $resolved->session()->get(self::SESSION_KEY) : null;

        if (is_int($clientId) && $clientId > 0) {
            $client = $this->clients->findAccessible($clientId, $userId);
            if ($client !== null) {
                return $client;
            }
        }

        $this->clear($resolved);

        $available = $this->clients->allForUser($userId);
        if (count($available) === 1) {
            return $this->select($userId, $available[0]['id'], $resolved);
        }

        return null;
    }

    /**
     * @return array{id: int, user_id: int, name: string, created_at: string, updated_at: string}|null
     */
    public function select(int $userId, int $clientId, ?Request $request = null): ?array
    {
        $client = $this->clients->findAccessible($clientId, $userId);
        if ($client === null) {
            return null;
        }

        $resolved = $request ?? request();
        if ($resolved->hasSession()) {
            $resolved->session()->put(self::SESSION_KEY, $client['id']);
        }

        return $client;
    }

    public function clear(?Request $request = null): void
    {
        $resolved = $request ?? request();
        if ($resolved->hasSession()) {
            $resolved->session()->forget(self::SESSION_KEY);
        }
    }
}
