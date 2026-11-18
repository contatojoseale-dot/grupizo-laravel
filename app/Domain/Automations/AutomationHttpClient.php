<?php

declare(strict_types=1);

namespace App\Domain\Automations;

use App\Domain\Workers\EgressGateway;
use JsonException;
use LogicException;
use RuntimeException;

/** HTTP controlado para nodes, com bloqueio de SSRF e limites estritos. */
final class AutomationHttpClient
{
    private const MAX_RESPONSE_BYTES = 1_048_576;
    private const MAX_REQUEST_BYTES = 262_144;

    /**
     * @param array<string,string> $headers
     * @return array<mixed>
     */
    public function request(string $method, string $url, array $headers = [], ?string $body = null, int $timeout = 15, bool $allowAuthorization = false): array
    {
        if (!function_exists('curl_init')) {
            throw new RuntimeException('O suporte HTTP do servidor não está disponível.');
        }
        $method = strtoupper($method);
        if (!in_array($method, ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            throw new LogicException('Método HTTP não permitido.');
        }
        if ($body !== null && strlen($body) > self::MAX_REQUEST_BYTES) {
            throw new LogicException('O corpo da requisição ultrapassa 256 KB.');
        }
        $timeout = max(2, min(30, $timeout));
        $outgoing = [];
        foreach ($headers as $name => $value) {
            if (preg_match('/^[A-Za-z0-9-]{1,64}$/', $name) !== 1 || preg_match('/[\r\n]/', $value) === 1
                || preg_match($allowAuthorization ? '/^(?:host|content-length|cookie|x-forwarded-|proxy-)/i' : '/^(?:host|content-length|authorization|cookie|x-forwarded-|proxy-)/i', $name) === 1) {
                throw new LogicException('Um cabeçalho HTTP não é permitido. Use Credenciais para dados sensíveis.');
            }
            $outgoing[$name] = mb_substr($value, 0, 4096);
        }
        if (app(EgressGateway::class)->shouldUseWorkers()) {
            return $this->viaWorker($method, $url, $outgoing, $body, $timeout);
        }
        $started = microtime(true);
        $redirects = 0;
        do {
            $target = $this->validateTarget($url);
            $responseHeaders = [];
            $responseBody = '';
            $curl = curl_init();
            if ($curl === false) {
                throw new RuntimeException('Não foi possível preparar a requisição.');
            }
            $outgoingHeaders = [];
            foreach ($headers as $name => $value) {
                if (preg_match('/^[A-Za-z0-9-]{1,64}$/', $name) !== 1 || preg_match('/[\r\n]/', $value) === 1
                    || preg_match($allowAuthorization ? '/^(?:host|content-length|cookie|x-forwarded-|proxy-)/i' : '/^(?:host|content-length|authorization|cookie|x-forwarded-|proxy-)/i', $name) === 1) {
                    throw new LogicException('Um cabeçalho HTTP não é permitido. Use Credenciais para dados sensíveis.');
                }
                $outgoingHeaders[] = $name . ': ' . mb_substr($value, 0, 4096);
            }
            curl_setopt_array($curl, [
                CURLOPT_URL => $url,
                CURLOPT_CUSTOMREQUEST => $method,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_CONNECTTIMEOUT => min(8, $timeout),
                CURLOPT_TIMEOUT => $timeout,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
                CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
                CURLOPT_PROXY => '',
                CURLOPT_HTTPHEADER => $outgoingHeaders,
                CURLOPT_USERAGENT => 'Grupizo-Automations/1.0',
                CURLOPT_RESOLVE => [$target['resolve']],
                // Defina o modo antes do callback. Em algumas versões do
                // PHP/cURL, alterá-lo depois restaura a escrita em STDOUT.
                CURLOPT_RETURNTRANSFER => false,
                CURLOPT_HEADERFUNCTION => function ($handle, string $line) use (&$responseHeaders): int {
                    $length = strlen($line);
                    $parts = explode(':', $line, 2);
                    if (count($parts) === 2) {
                        $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                    }
                    return $length;
                },
                CURLOPT_WRITEFUNCTION => function ($handle, string $chunk) use (&$responseBody): int {
                    if (strlen($responseBody) + strlen($chunk) > self::MAX_RESPONSE_BYTES) {
                        return 0;
                    }
                    $responseBody .= $chunk;
                    return strlen($chunk);
                },
            ]);
            if ($body !== null && $method !== 'GET') {
                curl_setopt($curl, CURLOPT_POSTFIELDS, $body);
            }
            $success = curl_exec($curl);
            $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            $error = curl_error($curl);
            curl_close($curl);
            if ($success === false) {
                throw new RuntimeException($error === 'Failed writing body' ? 'A resposta da API ultrapassou 1 MB.' : 'A API externa não respondeu dentro dos limites permitidos.');
            }
            $location = $responseHeaders['location'] ?? null;
            if ($status >= 300 && $status < 400 && is_string($location) && $location !== '') {
                if (++$redirects > 2) {
                    throw new LogicException('A API excedeu o limite de redirecionamentos.');
                }
                $nextUrl = $this->resolveRedirect($url, $location);
                $prevParts = parse_url($url);
                $nextParts = parse_url($nextUrl);
                $prevScheme = strtolower((string) ($prevParts['scheme'] ?? ''));
                $nextScheme = strtolower((string) ($nextParts['scheme'] ?? ''));
                if ($prevScheme === 'https' && $nextScheme === 'http') {
                    throw new LogicException('Redirecionamento inseguro de HTTPS para HTTP bloqueado.');
                }
                $prevPort = (int) ($prevParts['port'] ?? ($prevScheme === 'https' ? 443 : 80));
                $nextPort = (int) ($nextParts['port'] ?? ($nextScheme === 'https' ? 443 : 80));
                if ($prevScheme !== $nextScheme
                    || strtolower((string) ($prevParts['host'] ?? '')) !== strtolower((string) ($nextParts['host'] ?? ''))
                    || $prevPort !== $nextPort) {
                    foreach (array_keys($headers) as $headerName) {
                        if (preg_match('/^(?:authorization|.*(?:token|key|secret).*)$/i', (string) $headerName) === 1) {
                            unset($headers[$headerName]);
                        }
                    }
                }
                if (in_array($status, [301, 302, 303], true) && $method !== 'GET') {
                    $method = 'GET';
                    $body = null;
                }
                $url = $nextUrl;
                continue;
            }
            $decoded = null;
            if (str_contains(strtolower((string) ($responseHeaders['content-type'] ?? '')), 'json')) {
                try {
                    $decoded = json_decode($responseBody, true, 32, JSON_THROW_ON_ERROR);
                } catch (JsonException) {
                    $decoded = null;
                }
            }
            return [
                'status' => $status,
                'duration_ms' => (int) round((microtime(true) - $started) * 1000),
                'body' => $decoded ?? $responseBody,
                'content_type' => mb_substr((string) ($responseHeaders['content-type'] ?? ''), 0, 120),
            ];
        } while (true);
    }

    /**
     * Same request performed by an external worker, which resolves the host and enforces the same
     * public-address, redirect and size limits on its side. The main server's IP is never used.
     * @param array<string,string> $headers
     * @return array<mixed>
     */
    private function viaWorker(string $method, string $url, array $headers, ?string $body, int $timeout): array
    {
        if (strlen($url) > 2048 || filter_var($url, FILTER_VALIDATE_URL) === false) {
            throw new LogicException('Informe uma URL HTTP ou HTTPS válida.');
        }
        $result = app(EgressGateway::class)->run('http', [
            'method' => $method, 'url' => $url, 'headers' => $headers,
            'body_b64' => $body !== null && $method !== 'GET' ? base64_encode($body) : null,
            'max_response_bytes' => self::MAX_RESPONSE_BYTES, 'max_redirects' => 2,
        ], $timeout);
        if (($result['blocked'] ?? null) !== null) {
            throw new LogicException((string) $result['blocked']);
        }
        $raw = base64_decode((string) ($result['body_b64'] ?? ''), true);
        $raw = is_string($raw) ? $raw : '';
        if (strlen($raw) > self::MAX_RESPONSE_BYTES) {
            throw new RuntimeException('A resposta da API ultrapassou 1 MB.');
        }
        $contentType = mb_substr((string) ($result['content_type'] ?? ''), 0, 120);
        $decoded = null;
        if (str_contains(strtolower($contentType), 'json')) {
            try {
                $decoded = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                $decoded = null;
            }
        }
        return [
            'status' => (int) ($result['status'] ?? 0),
            'duration_ms' => (int) ($result['duration_ms'] ?? 0),
            'body' => $decoded ?? $raw,
            'content_type' => $contentType,
        ];
    }

    /** @return array{resolve:string} */
    private function validateTarget(string $url): array
    {
        if (strlen($url) > 2048 || filter_var($url, FILTER_VALIDATE_URL) === false) {
            throw new LogicException('Informe uma URL HTTP ou HTTPS válida.');
        }
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $rawHost = strtolower((string) ($parts['host'] ?? ''));
        $host = rtrim($rawHost, '.');
        $port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
        if (!in_array($scheme, ['http', 'https'], true) || $host === '' || str_ends_with($rawHost, '.') || !in_array($port, [80, 443], true)
            || isset($parts['user']) || isset($parts['pass']) || $host === 'localhost' || str_ends_with($host, '.local')) {
            throw new LogicException('Este destino HTTP não é permitido.');
        }
        $ips = filter_var($host, FILTER_VALIDATE_IP) !== false ? [$host] : (gethostbynamel($host) ?: []);
        if ($ips === []) {
            throw new LogicException('Não foi possível resolver o endereço da API.');
        }
        foreach ($ips as $ip) {
            if (!$this->isPublicIp($ip)) {
                throw new LogicException('A requisição para rede local ou reservada foi bloqueada.');
            }
        }
        $ip = $ips[0];
        return ['resolve' => $host . ':' . $port . ':' . $ip];
    }

    public function isPublicIp(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false
            || $ip === '169.254.169.254') {
            return false;
        }
        $long = ip2long($ip);
        if ($long !== false) {
            // RFC 6598 Shared Address Space (100.64.0.0/10, e.g. Tailscale/CGNAT) and RFC 2544 benchmark (198.18.0.0/15).
            if (($long & 0xFFC00000) === 0x64400000 || ($long & 0xFFFE0000) === 0xC6120000) {
                return false;
            }
        }
        return true;
    }

    private function resolveRedirect(string $baseUrl, string $location): string
    {
        if (filter_var($location, FILTER_VALIDATE_URL) !== false) {
            return $location;
        }
        $base = parse_url($baseUrl);
        if (!is_array($base) || str_starts_with($location, '//')) {
            throw new LogicException('A API retornou um redirecionamento inválido.');
        }
        $origin = (string) $base['scheme'] . '://' . (string) $base['host'] . (isset($base['port']) ? ':' . (int) $base['port'] : '');
        if (str_starts_with($location, '/')) {
            return $origin . $location;
        }
        $path = (string) ($base['path'] ?? '/');
        return $origin . rtrim(str_replace('\\', '/', dirname($path)), '/') . '/' . $location;
    }
}
