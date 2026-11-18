<?php

declare(strict_types=1);

final class CloudflareCustomHostnameService implements CustomHostnameProviderInterface
{
    private const API_BASE = 'https://api.cloudflare.com/client/v4';

    private string $token;
    private string $zoneId;
    private string $origin;

    public function __construct()
    {
        $this->token = trim((string) (Config::get('CLOUDFLARE_API_TOKEN', '') ?? ''));
        $this->zoneId = trim((string) (Config::get('CLOUDFLARE_ZONE_ID', '') ?? ''));
        $this->origin = strtolower(trim((string) (Config::get('CAMPAIGN_CNAME_TARGET', '') ?: parse_url(Config::appUrl(), PHP_URL_HOST))));
        if ($this->token === '' || preg_match('/^[a-f0-9]{32}$/i', $this->zoneId) !== 1) {
            throw new RuntimeException('A integração de domínios ainda não foi configurada.');
        }
    }

    public function create(string $hostname): array
    {
        try {
            return $this->request('POST', '/zones/' . rawurlencode($this->zoneId) . '/custom_hostnames', [
                'hostname' => $hostname,
                'custom_origin_server' => $this->origin,
                'ssl' => ['method' => 'http', 'type' => 'dv'],
            ]);
        } catch (RuntimeException $exception) {
            // Se a Cloudflare aceitou a criação, mas a resposta se perdeu,
            // a nova tentativa deve reaproveitar o registro em vez de duplicá-lo.
            $existing = $this->findByHostname($hostname);
            if (is_array($existing)) {
                return $existing;
            }
            throw $exception;
        }
    }

    public function details(string $providerHostnameId): array
    {
        return $this->request('GET', '/zones/' . rawurlencode($this->zoneId) . '/custom_hostnames/' . rawurlencode($providerHostnameId));
    }

    public function remove(string $providerHostnameId): void
    {
        $this->request('DELETE', '/zones/' . rawurlencode($this->zoneId) . '/custom_hostnames/' . rawurlencode($providerHostnameId));
    }

    /** @param array<string,mixed>|null $payload @return array<string,mixed> */
    private function request(string $method, string $path, ?array $payload = null): array
    {
        $curl = curl_init(self::API_BASE . $path);
        if ($curl === false) {
            throw new RuntimeException('Não foi possível iniciar a verificação do domínio.');
        }
        $headers = ['Authorization: Bearer ' . $this->token, 'Accept: application/json'];
        if ($payload !== null) {
            $encoded = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            $headers[] = 'Content-Type: application/json';
            curl_setopt($curl, CURLOPT_POSTFIELDS, $encoded);
        }
        curl_setopt_array($curl, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_USERAGENT => 'Grupizo-Domain-Worker/1.0',
        ]);
        $body = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $transportError = curl_errno($curl) !== 0;
        curl_close($curl);
        if ($transportError || !is_string($body)) {
            throw new RuntimeException('A Cloudflare não respondeu à verificação do domínio.');
        }
        $decoded = json_decode($body, true);
        if ($status < 200 || $status >= 300 || !is_array($decoded) || ($decoded['success'] ?? false) !== true) {
            $message = 'A Cloudflare recusou a configuração do domínio.';
            if (is_array($decoded['errors'][0] ?? null)) {
                $candidate = trim((string) ($decoded['errors'][0]['message'] ?? ''));
                if ($candidate !== '') {
                    $candidate = str_replace($this->token, '[PROTEGIDO]', $candidate);
                    $message = mb_substr($candidate, 0, 300, 'UTF-8');
                }
            }
            throw new RuntimeException($message);
        }
        $result = $decoded['result'] ?? [];
        return is_array($result) ? $result : [];
    }

    /** @return array<string,mixed>|null */
    private function findByHostname(string $hostname): ?array
    {
        try {
            $result = $this->request(
                'GET',
                '/zones/' . rawurlencode($this->zoneId) . '/custom_hostnames?hostname=' . rawurlencode($hostname) . '&per_page=2'
            );
        } catch (Throwable) {
            return null;
        }
        foreach ($result as $candidate) {
            if (is_array($candidate) && isset($candidate['hostname']) && hash_equals($hostname, strtolower((string) $candidate['hostname']))) {
                return $candidate;
            }
        }
        return null;
    }
}
