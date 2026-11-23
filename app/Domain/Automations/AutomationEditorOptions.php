<?php

declare(strict_types=1);

namespace App\Domain\Automations;

use App\Domain\Automations\Integrations\Google\GoogleConnectionRepository;
use App\Domain\WhatsApp\WhatsAppAccountRepository;
use App\Domain\WhatsApp\WhatsAppConnectionSynchronizer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Listas que o editor de automações oferece nos campos dos nodes, sempre do cliente ativo: números, contas Google,
 * tags, grupos, Comunidades e campanhas (antes montadas no topo de public/automation.php).
 */
final class AutomationEditorOptions
{
    public function __construct(
        private readonly WhatsAppAccountRepository $accounts,
        private readonly WhatsAppConnectionSynchronizer $synchronizer,
        private readonly GoogleConnectionRepository $google,
    ) {
    }

    /** @return list<array{id: int, name: string, status: string}> */
    public function accounts(int $clientId, int $userId): array
    {
        return array_values(array_map(static fn (array $account): array => [
            'id' => (int) $account['id'],
            'name' => (string) (($account['display_name'] ?? '') ?: ($account['phone_number'] ?? '')),
            'status' => (string) $account['connection_status'],
        ], $this->synchronizer->synchronize($this->accounts->allForClientOwned($clientId, $userId))));
    }

    /** @return list<array{id: int, email: string}> */
    public function googleConnections(int $clientId, int $userId): array
    {
        return array_values(array_map(static fn (array $connection): array => [
            'id' => (int) $connection['id'],
            'email' => (string) $connection['account_email'],
        ], $this->google->allOwned($clientId, $userId)));
    }

    /**
     * Tags, grupos, Comunidades e campanhas. Uma falha aqui não impede abrir o editor: as listas ficam vazias.
     *
     * @return array{tags: list<array{id: int, name: string}>, groups: list<array{id: string, name: string, accountId: int}>, communities: list<array{id: string, name: string, accountId: int}>, campaigns: list<array{id: int, name: string, accountId: int}>}
     */
    public function targets(int $clientId, int $userId): array
    {
        $options = ['tags' => [], 'groups' => [], 'communities' => [], 'campaigns' => []];
        try {
            $options['tags'] = DB::table('contact_tags')->where('client_id', $clientId)->orderBy('name')->limit(500)->get(['id', 'name'])
                ->map(static fn (object $tag): array => ['id' => (int) $tag->id, 'name' => (string) $tag->name])->values()->all();
            $catalog = DB::table('whatsapp_group_catalog')
                ->join('whatsapp_accounts', 'whatsapp_accounts.id', '=', 'whatsapp_group_catalog.whatsapp_account_id')
                ->where('whatsapp_accounts.client_id', $clientId)
                ->orderBy('whatsapp_group_catalog.group_name')
                ->limit(1000)
                ->get(['whatsapp_group_catalog.group_jid AS id', 'whatsapp_group_catalog.group_name AS name', 'whatsapp_group_catalog.entity_type AS type', 'whatsapp_group_catalog.whatsapp_account_id AS account_id']);
            foreach ($catalog as $target) {
                $options[(string) $target->type === 'community' ? 'communities' : 'groups'][] = [
                    'id' => (string) $target->id, 'name' => (string) $target->name, 'accountId' => (int) $target->account_id,
                ];
            }
            $options['campaigns'] = DB::table('campaigns')
                ->join('clients', 'clients.id', '=', 'campaigns.client_id')
                ->where('campaigns.client_id', $clientId)
                ->whereExists(static fn ($query) => $query->selectRaw('1')->from('effective_client_access AS eca')->whereColumn('eca.client_id', 'clients.id')->where('eca.user_id', $userId))
                ->orderBy('campaigns.name')->orderBy('campaigns.id')
                ->limit(500)
                ->get(['campaigns.id', 'campaigns.name', 'campaigns.whatsapp_account_id AS account_id'])
                ->map(static fn (object $campaign): array => ['id' => (int) $campaign->id, 'name' => (string) $campaign->name, 'accountId' => (int) $campaign->account_id])->values()->all();
        } catch (Throwable $exception) {
            Log::error('Falha ao carregar opções do editor de Automações.', ['exception' => $exception::class, 'message' => $exception->getMessage()]);
        }

        return $options;
    }
}
