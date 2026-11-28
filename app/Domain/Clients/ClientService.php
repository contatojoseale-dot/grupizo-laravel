<?php

declare(strict_types=1);

namespace App\Domain\Clients;

use App\Domain\Accounts\AccountService;
use Illuminate\Support\Facades\DB;
use LogicException;

final class ClientService
{
    public function __construct(
        private readonly AccountService $accounts,
    ) {
    }

    /**
     * @return list<array{
     *     id: int,
     *     user_id: int,
     *     name: string,
     *     created_at: string,
     *     updated_at: string,
     *     accounts_count: int
     * }>
     */
    public function allForUser(int $userId): array
    {
        $rows = DB::table('clients')
            ->join('effective_client_access', 'effective_client_access.client_id', '=', 'clients.id')
            ->where('effective_client_access.user_id', $userId)
            ->orderBy('clients.created_at')
            ->orderBy('clients.id')
            ->select([
                'clients.id',
                'clients.user_id',
                'clients.name',
                'clients.created_at',
                'clients.updated_at',
            ])
            ->selectSub(
                DB::table('whatsapp_accounts')
                    ->selectRaw('COUNT(*)')
                    ->whereColumn('whatsapp_accounts.client_id', 'clients.id'),
                'accounts_count'
            )
            ->get();

        $clients = [];
        foreach ($rows as $row) {
            $clients[] = [
                'id' => (int) $row->id,
                'user_id' => (int) $row->user_id,
                'name' => (string) $row->name,
                'created_at' => (string) $row->created_at,
                'updated_at' => (string) $row->updated_at,
                'accounts_count' => (int) $row->accounts_count,
            ];
        }

        return $clients;
    }

    /**
     * @return array{id: int, user_id: int, name: string, created_at: string, updated_at: string}|null
     */
    public function findAccessible(int $clientId, int $userId): ?array
    {
        $row = DB::table('clients')
            ->join('effective_client_access', 'effective_client_access.client_id', '=', 'clients.id')
            ->where('clients.id', $clientId)
            ->where('effective_client_access.user_id', $userId)
            ->first([
                'clients.id',
                'clients.user_id',
                'clients.name',
                'clients.created_at',
                'clients.updated_at',
            ]);

        if ($row === null) {
            return null;
        }

        return [
            'id' => (int) $row->id,
            'user_id' => (int) $row->user_id,
            'name' => (string) $row->name,
            'created_at' => (string) $row->created_at,
            'updated_at' => (string) $row->updated_at,
        ];
    }

    /**
     * @param list<int> $clientIds
     * @return list<array{id: int, name: string}>
     */
    public function accessibleNames(int $userId, array $clientIds): array
    {
        if ($clientIds === []) {
            return [];
        }

        return DB::table('clients')
            ->join('effective_client_access', 'effective_client_access.client_id', '=', 'clients.id')
            ->where('effective_client_access.user_id', $userId)
            ->whereIntegerInRaw('clients.id', $clientIds)
            ->orderBy('clients.id')
            ->get(['clients.id', 'clients.name'])
            ->map(static fn (object $row): array => ['id' => (int) $row->id, 'name' => (string) $row->name])
            ->all();
    }

    public function create(int $userId, string $name): int
    {
        $membership = $this->accounts->membershipForUser($userId);
        if ($membership === null || $membership['status'] !== 'active' || $membership['role'] !== 'owner') {
            throw new LogicException('Somente o proprietário pode adicionar clientes.');
        }

        $ownerUserId = $membership['owner_user_id'];

        return DB::transaction(static function () use ($ownerUserId, $name): int {
            if (DB::connection()->getDriverName() !== 'sqlite') {
                DB::table('users')->where('id', $ownerUserId)->lockForUpdate()->value('id');
            }

            $now = gmdate('Y-m-d H:i:s');

            return (int) DB::table('clients')->insertGetId([
                'user_id' => $ownerUserId,
                'name' => $name,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        });
    }

    public function updateOwned(int $clientId, int $userId, string $name): bool
    {
        $membership = $this->accounts->membershipForUser($userId);
        if ($membership === null || $membership['status'] !== 'active' || $membership['role'] !== 'owner') {
            throw new LogicException('Somente o proprietário pode editar clientes.');
        }

        $existing = DB::table('clients')
            ->where('id', $clientId)
            ->where('user_id', $membership['owner_user_id'])
            ->first(['id', 'name']);

        if ($existing === null) {
            return false;
        }

        if ((string) $existing->name === $name) {
            return false;
        }

        DB::table('clients')
            ->where('id', $clientId)
            ->where('user_id', $membership['owner_user_id'])
            ->update([
                'name' => $name,
                'updated_at' => gmdate('Y-m-d H:i:s'),
            ]);

        return true;
    }

    public function deleteOwned(int $clientId, int $userId): bool
    {
        $membership = $this->accounts->membershipForUser($userId);
        if ($membership === null || $membership['status'] !== 'active' || $membership['role'] !== 'owner') {
            throw new LogicException('Somente o proprietário pode excluir clientes.');
        }

        $deleted = DB::table('clients')
            ->where('id', $clientId)
            ->where('user_id', $membership['owner_user_id'])
            ->delete();

        return $deleted === 1;
    }
}
