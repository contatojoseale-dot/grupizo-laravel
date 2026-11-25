<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Domain\Mcp\McpAuthorizationRepository;
use App\Domain\Mcp\McpHttp;
use App\Domain\Mcp\McpKnownApps;
use App\Domain\Mcp\McpScopes;
use App\Domain\Security\AuditLogger;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\LegacyConfig;
use App\Support\LegacyDb;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Configurações do MCP (antes public/settings-mcp.php): endereço do servidor, aplicativos de IA autorizados pela
 * pessoa e a revogação de cada autorização.
 */
final class McpSettingsController extends Controller
{
    public function show(Request $request, McpHttp $http, McpScopes $scopes, McpKnownApps $knownApps): View
    {
        $userId = $this->userId($request);
        $enabled = LegacyConfig::bool('MCP_ENABLED', false);
        $connections = [];
        if ($enabled) {
            foreach ((new McpAuthorizationRepository(LegacyDb::connection()))->activeForUser($userId) as $connection) {
                $created = strtotime((string) $connection['created_at']);
                $connections[] = [
                    ...$connection,
                    'clients' => $this->clients((int) $connection['id'], $userId),
                    'scopes' => $this->scopes((string) $connection['scopes_json'], $scopes),
                    'created' => $created === false ? null : $created,
                    'known_app' => $knownApps->forAuthorizedClient((string) $connection['oauth_client_id']),
                ];
            }
        }

        return view('settings.mcp', [
            'enabled' => $enabled,
            'connections' => $connections,
            'mcpUrl' => $http->resourceUrl(),
            'scopeCatalog' => $scopes,
        ]);
    }

    public function update(Request $request, AuditLogger $audit): RedirectResponse
    {
        $back = redirect()->route('settings.mcp');
        if (!LegacyConfig::bool('MCP_ENABLED', false)) {
            return $back;
        }
        $userId = $this->userId($request);
        try {
            $id = filter_var($request->input('authorization_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($request->input('action') !== 'revoke' || !is_int($id) || !(new McpAuthorizationRepository(LegacyDb::connection()))->revoke($id, $userId)) {
                return $back->with('settings_error', __('settings.mcp.revoke_failed'));
            }
            $audit->record('mcp_authorization_revoked', $userId, ['authorization_id' => $id], $request);

            return $back->with('settings_success', __('settings.mcp.revoked'));
        } catch (Throwable $exception) {
            Log::error('Falha ao revogar MCP.', ['exception' => $exception::class]);

            return $back->with('settings_error', __('settings.mcp.revoke_failed'));
        }
    }

    /**
     * Clientes da autorização que a pessoa ainda acessa.
     *
     * @return list<array{id: int, name: string}>
     */
    private function clients(int $authorizationId, int $userId): array
    {
        return DB::table('mcp_authorization_clients AS ac')
            ->join('clients AS c', 'c.id', '=', 'ac.client_id')
            ->join('effective_client_access AS eca', 'eca.client_id', '=', 'c.id')
            ->where(['ac.authorization_id' => $authorizationId, 'eca.user_id' => $userId])
            ->orderBy('c.name')
            ->get(['c.id', 'c.name'])
            ->map(static fn (object $client): array => ['id' => (int) $client->id, 'name' => (string) $client->name])
            ->values()->all();
    }

    /** @return list<string> escopos conhecidos gravados na autorização */
    private function scopes(string $json, McpScopes $catalog): array
    {
        $scopes = json_decode($json, true);

        return is_array($scopes)
            ? array_values(array_filter($scopes, static fn (mixed $scope): bool => is_string($scope) && in_array($scope, $catalog->all(), true)))
            : [];
    }

    private function userId(Request $request): int
    {
        $user = $request->user();

        return $user instanceof User ? (int) $user->id : 0;
    }
}
