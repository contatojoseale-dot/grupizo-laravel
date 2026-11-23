<?php

declare(strict_types=1);

namespace App\Http\Controllers\Mcp;

use App\Domain\Clients\ClientService;
use App\Domain\Mcp\McpAuthorizationRepository;
use App\Domain\Mcp\McpHttp;
use App\Domain\Mcp\McpKnownApps;
use App\Domain\Mcp\McpOAuthClient;
use App\Domain\Mcp\McpOAuthScope;
use App\Domain\Mcp\McpOAuthServerFactory;
use App\Domain\Mcp\McpOAuthUser;
use App\Domain\Mcp\McpScopes;
use App\Domain\Security\AuditLogger;
use App\Http\Controllers\Controller;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Support\Psr7Bridge;
use App\Models\User;
use App\Support\LegacyDb;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use League\OAuth2\Server\AuthorizationServer;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\RequestTypes\AuthorizationRequestInterface;
use Nyholm\Psr7\Response as Psr7Response;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Consentimento OAuth de um cliente de IA (antes public/oauth/authorize.php): valida o pedido (PKCE S256 e o
 * recurso do MCP), pede login, mostra o que o aplicativo quer e grava a autorização só com as permissões e os
 * clientes que a pessoa escolheu. O pedido fica na sessão por até 10 minutos, amarrado a um nonce.
 */
final class McpAuthorizeController extends Controller
{
    private const PENDING = 'mcp_oauth_pending';
    private const PENDING_LIFETIME = 600;

    public function __construct(
        private readonly McpHttp $http,
        private readonly Psr7Bridge $bridge,
        private readonly McpScopes $scopes,
    ) {
    }

    public function show(Request $request, ClientService $clients, McpKnownApps $knownApps): Response
    {
        if (!$this->enabled()) {
            abort(404);
        }
        $query = $request->query->all();
        $codeChallenge = $query['code_challenge'] ?? null;
        if (
            strlen((string) $request->server('QUERY_STRING', '')) > 4096
            || ($query['response_type'] ?? null) !== 'code' || ($query['code_challenge_method'] ?? null) !== 'S256'
            || !is_string($codeChallenge) || preg_match('/^[A-Za-z0-9_-]{43,128}$/D', $codeChallenge) !== 1
            || ($query['resource'] ?? null) !== $this->http->resourceUrl()
        ) {
            return $this->plain(__('settings.mcp.consent_invalid_request'));
        }
        if (!$request->user() instanceof User) {
            // O login devolve a pessoa para cá (LoginController::postLoginDestination).
            $request->session()->put('mcp_oauth_return', '/oauth/authorize?' . http_build_query($query));

            return redirect()->route('login');
        }
        $request->session()->put(self::PENDING, ['query' => $query, 'nonce' => bin2hex(random_bytes(24)), 'created_at' => time()]);
        $consent = $this->validatedRequest($request);
        if ($consent instanceof Response) {
            return $consent;
        }
        [$authorizationRequest, , $client, $requestedScopes, $pending] = $consent;
        $redirectUri = (string) $authorizationRequest->getRedirectUri();
        $verifiedApp = $knownApps->verified($client->getIdentifier(), $redirectUri);
        try {
            SecurityHeaders::allowFormRedirect($request, $redirectUri);
        } catch (InvalidArgumentException) {
            return $this->plain(__('settings.mcp.consent_invalid_request'));
        }

        return response()->view('mcp.consent', [
            'pending' => $pending,
            'oauthClient' => $client,
            'verifiedApp' => $verifiedApp,
            'displayName' => $verifiedApp['name'] ?? $client->getName(),
            'requestedScopes' => $requestedScopes,
            'scopeCatalog' => $this->scopes,
            'availableClients' => $clients->allForUser($this->userId($request)),
        ], 200, ['Cache-Control' => 'no-store, max-age=0, must-revalidate']);
    }

    public function store(Request $request, AuditLogger $audit): Response
    {
        if (!$this->enabled()) {
            abort(404);
        }
        if (!$request->user() instanceof User) {
            return redirect()->route('login');
        }
        $consent = $this->validatedRequest($request);
        if ($consent instanceof Response) {
            return $consent;
        }
        [$authorizationRequest, $server, $client, $requestedScopes, $pending] = $consent;
        $userId = $this->userId($request);
        $nonce = $request->input('nonce');
        if (!is_string($nonce) || !hash_equals((string) $pending['nonce'], $nonce)) {
            return $this->plain(__('settings.mcp.consent_invalid'));
        }
        $request->session()->forget(self::PENDING);

        if ($request->input('decision') !== 'approve') {
            $authorizationRequest->setUser(new McpOAuthUser($userId, 1));
            $authorizationRequest->setAuthorizationApproved(false);

            return $this->oauthResponse(fn (): \Psr\Http\Message\ResponseInterface => $server->completeAuthorizationRequest($authorizationRequest, new Psr7Response()));
        }
        $selection = $this->selection($request, $requestedScopes);
        if ($selection instanceof Response) {
            return $selection;
        }
        [$clientIds, $selectedScopes] = $selection;

        $authorizations = new McpAuthorizationRepository(LegacyDb::connection());
        $authorizationId = null;
        try {
            $authorizationId = $authorizations->create($userId, $client->getIdentifier(), $client->getName(), $clientIds, $selectedScopes, $client->getUri());
            $authorizationRequest->setScopes(array_map(static fn (string $scope): McpOAuthScope => new McpOAuthScope($scope), $selectedScopes));
            $authorizationRequest->setUser(new McpOAuthUser($userId, $authorizationId));
            $authorizationRequest->setAuthorizationApproved(true);
            $response = $server->completeAuthorizationRequest($authorizationRequest, new Psr7Response());
            $audit->record('mcp_authorization_granted', $userId, ['authorization_id' => $authorizationId, 'client_count' => count($clientIds)], $request);

            return $this->bridge->response($this->http->withIssuer($response));
        } catch (Throwable $exception) {
            // Uma autorização gravada sem o código entregue ao cliente não pode ficar valendo.
            if ($authorizationId !== null) {
                $authorizations->revoke($authorizationId, $userId);
            }
            Log::error('Falha ao consentir OAuth MCP.', ['exception' => $exception::class]);

            return $this->plain(__('settings.mcp.consent_failed'));
        }
    }

    /**
     * Pedido pendente revalidado pelo servidor OAuth (cliente CIMD, redirect_uri e escopos pedidos).
     *
     * @return array{0: AuthorizationRequestInterface, 1: AuthorizationServer, 2: McpOAuthClient, 3: list<string>, 4: array<mixed>}|Response
     */
    private function validatedRequest(Request $request): array|Response
    {
        $pending = $request->session()->get(self::PENDING);
        if (!is_array($pending) || !is_array($pending['query'] ?? null) || !is_string($pending['nonce'] ?? null)
            || (int) ($pending['created_at'] ?? 0) < time() - self::PENDING_LIFETIME) {
            $request->session()->forget(self::PENDING);

            return $this->plain(__('settings.mcp.consent_expired'));
        }
        try {
            $psrRequest = $this->bridge->request($request)->withMethod('GET')->withQueryParams($pending['query']);
            $server = (new McpOAuthServerFactory(LegacyDb::connection()))->authorizationServer();
            $authorizationRequest = $server->validateAuthorizationRequest($psrRequest);
            $client = $authorizationRequest->getClient();
            // Os clientes vêm só de McpCimdClients, que sempre monta McpOAuthClient (ele guarda a URI do cliente).
            if (!$client instanceof McpOAuthClient) {
                throw OAuthServerException::invalidClient($psrRequest);
            }
            $requestedScopes = array_values(array_map(static fn ($scope): string => $scope->getIdentifier(), $authorizationRequest->getScopes()));
            $this->scopes->validate($requestedScopes);
        } catch (OAuthServerException $exception) {
            return $this->bridge->response($this->http->withIssuer($exception->generateHttpResponse(new Psr7Response())));
        } catch (Throwable $exception) {
            Log::error('Falha na autorização OAuth MCP.', ['exception' => $exception::class]);

            return $this->plain(__('settings.mcp.consent_invalid_request'));
        }

        return [$authorizationRequest, $server, $client, $requestedScopes, $pending];
    }

    /**
     * Clientes e permissões marcados: só os que foram pedidos e, no modo leitura, nenhum de escrita.
     *
     * @param list<string> $requestedScopes
     * @return array{0: list<int>, 1: list<string>}|Response
     */
    private function selection(Request $request, array $requestedScopes): array|Response
    {
        $postedClients = $request->input('client_ids');
        if (!is_array($postedClients) || count($postedClients) > 100) {
            return $this->plain(__('settings.mcp.consent_client_required'));
        }
        $clientIds = [];
        foreach ($postedClients as $value) {
            $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if (!is_int($id)) {
                return $this->plain(__('settings.mcp.consent_client_invalid'));
            }
            $clientIds[] = $id;
        }
        $postedScopes = $request->input('scopes');
        if (!is_array($postedScopes) || count($postedScopes) > count($requestedScopes)) {
            return $this->plain(__('settings.mcp.consent_scope_required'));
        }
        try {
            $selectedScopes = array_values($this->scopes->validate(array_values($postedScopes)));
        } catch (InvalidArgumentException) {
            return $this->plain(__('settings.mcp.consent_scope_invalid'));
        }
        if (array_diff($selectedScopes, $requestedScopes) !== []) {
            return $this->plain(__('settings.mcp.consent_scope_unrequested'));
        }
        if ($request->input('permission_mode') === 'read' && array_any($selectedScopes, fn (string $scope): bool => $this->scopes->isWrite($scope))) {
            return $this->plain(__('settings.mcp.consent_scope_invalid'));
        }

        return [$clientIds, $selectedScopes];
    }

    /** @param callable(): \Psr\Http\Message\ResponseInterface $complete */
    private function oauthResponse(callable $complete): Response
    {
        try {
            return $this->bridge->response($this->http->withIssuer($complete()));
        } catch (OAuthServerException $exception) {
            return $this->bridge->response($this->http->withIssuer($exception->generateHttpResponse(new Psr7Response())));
        }
    }

    private function plain(string $message): Response
    {
        return response($message, 400, ['Content-Type' => 'text/plain; charset=utf-8', 'Cache-Control' => 'no-store']);
    }

    private function enabled(): bool
    {
        return \App\Support\LegacyConfig::bool('MCP_ENABLED', false);
    }

    private function userId(Request $request): int
    {
        $user = $request->user();

        return $user instanceof User ? (int) $user->id : 0;
    }
}
