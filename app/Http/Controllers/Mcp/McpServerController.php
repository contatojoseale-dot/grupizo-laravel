<?php

declare(strict_types=1);

namespace App\Http\Controllers\Mcp;

use App\Domain\Auth\RateLimiter;
use App\Domain\Mcp\McpHttp;
use App\Domain\Mcp\McpOAuthServerFactory;
use App\Domain\Mcp\McpScopes;
use App\Domain\Mcp\McpServerFactory;
use App\Domain\Mcp\McpTokenContext;
use App\Domain\Reports\ReportPdfService;
use App\Domain\Reports\ReportRepository;
use App\Http\Controllers\Controller;
use App\Http\Support\Psr7Bridge;
use App\Support\LegacyConfig;
use App\Support\LegacyDb;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use League\OAuth2\Server\Exception\OAuthServerException;
use Nyholm\Psr7\Response as Psr7Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Throwable;

/**
 * Endpoints que os clientes de IA chamam sem sessão: o servidor MCP (antes public/mcp.php), os metadados OAuth
 * (antes public/oauth/metadata.php), a troca do código pelo token (antes public/oauth/token.php) e o PDF de um
 * relatório (antes public/mcp-report-pdf.php). Com MCP_ENABLED
 * desligado, todos respondem 404.
 */
final class McpServerController extends Controller
{
    public function __construct(
        private readonly McpHttp $http,
        private readonly Psr7Bridge $bridge,
    ) {
    }

    public function server(Request $request, McpServerFactory $servers): SymfonyResponse
    {
        if (!$this->enabled()) {
            abort(404);
        }
        if (!$request->isMethod('POST')) {
            return new Response('', 405, ['Allow' => 'POST']);
        }
        try {
            return $this->bridge->response($servers->handle($this->bridge->request($request)));
        } catch (OAuthServerException|DomainException $exception) {
            Log::notice('Requisição MCP rejeitada.', ['exception' => $exception::class]);

            return new JsonResponse(['error' => 'invalid_token'], 401, [
                'WWW-Authenticate' => 'Bearer resource_metadata="' . $this->http->resourceMetadataUrl() . '"',
                'Cache-Control' => 'no-store',
            ]);
        } catch (Throwable $exception) {
            Log::error('Falha no endpoint MCP.', ['exception' => $exception::class, 'message' => $exception->getMessage()]);

            return new JsonResponse(['error' => 'server_error'], 500, ['Cache-Control' => 'no-store']);
        }
    }

    /** RFC 8414 (servidor de autorização) e RFC 9728 (recurso protegido). */
    public function metadata(Request $request, McpScopes $scopes): JsonResponse
    {
        // O tipo vem da rota (/.well-known/...) ou, no endereço antigo /oauth/metadata.php, da query.
        $type = $request->route('type') ?? $request->query('type');
        if (!$this->enabled() || !in_array($type, ['authorization', 'resource'], true)) {
            abort(404);
        }
        $base = LegacyConfig::appUrl();
        $metadata = $type === 'authorization' ? [
            'issuer' => $base,
            'authorization_endpoint' => $base . '/oauth/authorize.php',
            'token_endpoint' => $base . '/oauth/token.php',
            'response_types_supported' => ['code'],
            'grant_types_supported' => ['authorization_code'],
            'token_endpoint_auth_methods_supported' => ['none'],
            'code_challenge_methods_supported' => ['S256'],
            'scopes_supported' => $scopes->available(),
            'client_id_metadata_document_supported' => true,
            'authorization_response_iss_parameter_supported' => true,
            'resource_indicators_supported' => true,
        ] : [
            'resource' => $this->http->resourceUrl(),
            'authorization_servers' => [$base],
            'scopes_supported' => $scopes->available(),
            'bearer_methods_supported' => ['header'],
        ];

        return new JsonResponse($metadata, 200, ['Cache-Control' => 'public, max-age=300'], JSON_UNESCAPED_SLASHES);
    }

    /** Troca do código de autorização (PKCE) pelo token de acesso, com limite contra tentativas repetidas. */
    public function token(Request $request, RateLimiter $rateLimiter): SymfonyResponse
    {
        if (!$this->enabled()) {
            abort(404);
        }
        $headers = ['Cache-Control' => 'no-store'];
        if (
            $request->input('grant_type') !== 'authorization_code'
            || ($request->has('resource') && $request->input('resource') !== $this->http->resourceUrl())
        ) {
            return new JsonResponse(['error' => 'invalid_request'], 400, $headers);
        }
        $rateKey = $rateLimiter->key('mcp_oauth_token', 'all');
        if (!$rateLimiter->isAllowed('mcp_oauth_token', $rateKey)) {
            return new JsonResponse(['error' => 'temporarily_unavailable'], 429, $headers);
        }
        try {
            $response = (new McpOAuthServerFactory(LegacyDb::connection()))->authorizationServer()
                ->respondToAccessTokenRequest($this->bridge->request($request), new Psr7Response());
            $rateLimiter->clear('mcp_oauth_token', $rateKey);

            return $this->bridge->response($response);
        } catch (OAuthServerException $exception) {
            $rateLimiter->registerFailure('mcp_oauth_token', $rateKey, 10, 900, 900);

            return $this->bridge->response($exception->generateHttpResponse(new Psr7Response()));
        } catch (Throwable $exception) {
            Log::error('Falha no token OAuth MCP.', ['exception' => $exception::class]);

            return new JsonResponse(['error' => 'server_error'], 500, $headers);
        }
    }

    /** PDF de um relatório concluído, para o token com leitura de relatórios naquele cliente. */
    public function reportPdf(Request $request, ReportRepository $reports, ReportPdfService $pdfService): SymfonyResponse
    {
        if (!$this->enabled()) {
            abort(404);
        }
        if (!$request->isMethod('GET')) {
            return new Response('', 405, ['Allow' => 'GET']);
        }
        $clientId = filter_var($request->query('client'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $reportId = filter_var($request->query('report'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!is_int($clientId) || !is_int($reportId)) {
            abort(404);
        }
        try {
            $context = McpTokenContext::fromRequest(
                $this->bridge->request($request),
                new McpOAuthServerFactory(LegacyDb::connection()),
                LegacyDb::connection(),
            );
            $context->requireClient($clientId, McpScopes::READ_REPORTS);
        } catch (Throwable $exception) {
            Log::notice('PDF MCP negado.', ['exception' => $exception::class]);

            return new Response('', 401, [
                'WWW-Authenticate' => 'Bearer resource_metadata="' . $this->http->resourceMetadataUrl() . '"',
                'Cache-Control' => 'no-store',
            ]);
        }
        $report = $reports->findOwned($reportId, $context->userId());
        if (!is_array($report) || (int) $report['client_id'] !== $clientId || (string) $report['status'] !== 'completed') {
            abort(404);
        }
        try {
            $path = $pdfService->render($report);
        } catch (Throwable $exception) {
            Log::error('Falha no PDF MCP.', ['exception' => $exception::class]);

            return new Response('', 503, ['Cache-Control' => 'no-store']);
        }

        return response()->download($path, ReportPdfService::downloadFilename($report), [
            'Content-Type' => 'application/pdf',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ])->deleteFileAfterSend();
    }

    private function enabled(): bool
    {
        return LegacyConfig::bool('MCP_ENABLED', false);
    }
}
