<?php

declare(strict_types=1);

namespace App\Domain\Mcp;

use App\Domain\Automations\AutomationHttpClient;
use App\Domain\Workers\EgressHttp;
use DomainException;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Repositories\ClientRepositoryInterface;

/** Resolve documentos CIMD públicos sem permitir acesso a endereços internos. */
final class McpCimdClients implements ClientRepositoryInterface
{
    /** @var array<string, McpOAuthClient> */
    private array $resolved = [];

    public function getClientEntity(string $clientIdentifier): ?ClientEntityInterface
    {
        if (isset($this->resolved[$clientIdentifier])) {
            return $this->resolved[$clientIdentifier];
        }
        try {
            $body = $this->fetch($clientIdentifier);
            $metadata = json_decode($body, true, 12, JSON_THROW_ON_ERROR);
            if (!is_array($metadata)) {
                return null;
            }
            return $this->resolved[$clientIdentifier] = $this->parseMetadata($clientIdentifier, $metadata);
        } catch (Throwable $exception) {
            Log::warning('Falha ao validar metadados CIMD MCP: ' . $exception::class);
            return null;
        }
    }

    public function validateClient(string $clientIdentifier, ?string $clientSecret, ?string $grantType): bool
    {
        return $clientSecret === null
            && $grantType === 'authorization_code'
            && $this->getClientEntity($clientIdentifier) instanceof McpOAuthClient;
    }

    /** @param array<string,mixed> $metadata */
    public function parseMetadata(string $identifier, array $metadata): McpOAuthClient
    {
        if (($metadata['client_id'] ?? null) !== $identifier) {
            throw new DomainException('Documento CIMD com client_id divergente.');
        }
        $name = is_string($metadata['client_name'] ?? null) ? trim($metadata['client_name']) : '';
        $redirects = $metadata['redirect_uris'] ?? null;
        if ($name === '' || mb_strlen($name) > 200 || !is_array($redirects) || $redirects === [] || count($redirects) > 12) {
            throw new DomainException('Documento CIMD inválido.');
        }
        foreach ($redirects as $uri) {
            if (!is_string($uri) || strlen($uri) > 2048 || !$this->safeRedirectUri($uri)) {
                throw new DomainException('URI de retorno CIMD insegura.');
            }
        }
        return new McpOAuthClient($identifier, $name, array_values(array_unique($redirects)), $this->clientUri($identifier, $metadata['client_uri'] ?? null));
    }

    /**
     * The app's home page, used only for the "back to the app" button. Ignored unless it is an https URL on
     * the same domain as the client id (itself, a parent or a subdomain): an app can never point that button
     * at an unrelated site.
     */
    public function clientUri(string $identifier, mixed $uri): ?string
    {
        if (!is_string($uri) || strlen($uri) > 2048) {
            return null;
        }
        $parts = parse_url($uri);
        $idHost = strtolower((string) (parse_url($identifier, PHP_URL_HOST) ?? ''));
        if (!is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https' || !isset($parts['host'])
            || isset($parts['user']) || isset($parts['pass']) || $idHost === '') {
            return null;
        }
        $host = strtolower((string) $parts['host']);
        if ($host === 'localhost' || filter_var($host, FILTER_VALIDATE_IP) !== false || !str_contains($host, '.')) {
            return null;
        }
        $sameSite = $host === $idHost || str_ends_with($idHost, '.' . $host) || str_ends_with($host, '.' . $idHost);
        return $sameSite ? $uri : null;
    }

    private function safeRedirectUri(string $uri): bool
    {
        $parts = parse_url($uri);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host']) || isset($parts['fragment']) || isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }
        $scheme = strtolower((string) $parts['scheme']);
        $host = strtolower((string) $parts['host']);
        if ($scheme === 'https') {
            return $host !== '' && $host !== 'localhost';
        }
        return $scheme === 'http' && in_array($host, ['localhost', '127.0.0.1', '[::1]'], true);
    }

    private function fetch(string $identifier): string
    {
        $parts = parse_url($identifier);
        if (!is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
            || !isset($parts['host']) || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])
            || isset($parts['query']) || (int) ($parts['port'] ?? 443) !== 443 || strlen($identifier) > 2048) {
            throw new DomainException('Client ID Metadata URL inválida.');
        }
        $host = strtolower((string) $parts['host']);
        if (filter_var($host, FILTER_VALIDATE_IP) !== false || preg_match('/^[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?$/D', $host) !== 1
            || !str_contains($host, '.') || str_ends_with($host, '.local')) {
            throw new DomainException('Host CIMD inválido.');
        }
        // With external workers the metadata host sees a worker's IP, never this server's (including DNS).
        $viaWorker = app(EgressHttp::class)->request('GET', $identifier, ['Accept' => 'application/json'], null, 8, 32768);
        if ($viaWorker !== null) {
            if ($viaWorker['status'] !== 200) {
                throw new DomainException('Documento CIMD indisponível.');
            }
            return $viaWorker['body'];
        }
        $addresses = gethostbynamel($host);
        if (!is_array($addresses) || $addresses === []) {
            throw new DomainException('Host CIMD indisponível.');
        }
        $address = null;
        foreach ($addresses as $candidate) {
            if (filter_var($candidate, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false && app(AutomationHttpClient::class)->isPublicIp($candidate)) {
                $address = $candidate;
                break;
            }
        }
        if ($address === null) {
            throw new DomainException('Destino CIMD privado ou reservado.');
        }
        $curl = curl_init($identifier);
        if ($curl === false) {
            throw new RuntimeException('Não foi possível validar a aplicação MCP.');
        }
        $body = '';
        try {
            curl_setopt_array($curl, [
                CURLOPT_RETURNTRANSFER => false,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_CONNECTTIMEOUT => 3,
                CURLOPT_TIMEOUT => 5,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                // Não deixe um proxy de ambiente resolver o host novamente:
                // a conexão deve usar exclusivamente o IP público validado.
                CURLOPT_PROXY => '',
                CURLOPT_RESOLVE => [$host . ':443:' . $address],
                CURLOPT_HTTPHEADER => ['Accept: application/json'],
                CURLOPT_WRITEFUNCTION => function ($handle, string $chunk) use (&$body): int {
                    if (strlen($body) + strlen($chunk) > 32768) {
                        return 0;
                    }
                    $body .= $chunk;
                    return strlen($chunk);
                },
            ]);
            if (curl_exec($curl) === false || curl_getinfo($curl, CURLINFO_RESPONSE_CODE) !== 200) {
                throw new DomainException('Documento CIMD indisponível.');
            }
        } finally {
            curl_close($curl);
        }
        return $body;
    }
}
