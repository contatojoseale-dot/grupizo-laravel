<?php

declare(strict_types=1);

namespace App\Domain\Domains;

use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

final class CloudflareCustomHostnameProvider implements CustomHostnameProviderInterface
{
    private const API_BASE = 'https://api.cloudflare.com/client/v4';

    public function create(string $hostname): array
    {
        $credentials = $this->credentials();

        try {
            return $this->request(
                'POST',
                '/zones/' . rawurlencode($credentials['zone_id']) . '/custom_hostnames',
                $credentials['token'],
                [
                    'hostname' => $hostname,
                    'custom_origin_server' => $credentials['origin'],
                    'ssl' => ['method' => 'http', 'type' => 'dv'],
                ]
            );
        } catch (RuntimeException $exception) {
            // If Cloudflare accepted creation on an interrupted response, reuse the existing hostname record.
            $existing = $this->findByHostname($hostname, $credentials['zone_id'], $credentials['token']);
            if ($existing !== null) {
                return $existing;
            }

            throw $exception;
        }
    }

    public function details(string $providerHostnameId): array
    {
        $credentials = $this->credentials();

        return $this->request(
            'GET',
            '/zones/' . rawurlencode($credentials['zone_id']) . '/custom_hostnames/' . rawurlencode($providerHostnameId),
            $credentials['token']
        );
    }

    public function remove(string $providerHostnameId): void
    {
        $credentials = $this->credentials();

        $this->request(
            'DELETE',
            '/zones/' . rawurlencode($credentials['zone_id']) . '/custom_hostnames/' . rawurlencode($providerHostnameId),
            $credentials['token']
        );
    }

    /**
     * @return array{token: string, zone_id: string, origin: string}
     */
    private function credentials(): array
    {
        $token = trim((string) config('grupizo.domains.cloudflare_api_token', ''));
        $zoneId = trim((string) config('grupizo.domains.cloudflare_zone_id', ''));
        $origin = CustomDomainService::cnameTarget();

        if ($token === '' || preg_match('/^[a-f0-9]{32}$/i', $zoneId) !== 1) {
            throw new RuntimeException((string) __('settings.domains.errors.provider_not_configured'));
        }

        return [
            'token' => $token,
            'zone_id' => $zoneId,
            'origin' => $origin,
        ];
    }

    /**
     * @param array<string, mixed>|null $payload
     * @return array<string, mixed>
     */
    private function request(string $method, string $path, string $token, ?array $payload = null): array
    {
        try {
            $pending = Http::withToken($token)
                ->acceptJson()
                ->withUserAgent('Grupizo-Domain-Worker/1.0')
                ->withoutRedirecting()
                ->connectTimeout(5)
                ->timeout(15);

            $url = self::API_BASE . $path;
            $response = match ($method) {
                'POST' => $pending->post($url, $payload ?? []),
                'DELETE' => $pending->delete($url),
                default => $pending->get($url),
            };
        } catch (Throwable) {
            throw new RuntimeException((string) __('settings.domains.errors.provider_no_response'));
        }

        $decoded = $response->json();
        if (!$response->successful() || !is_array($decoded) || ($decoded['success'] ?? false) !== true) {
            $message = (string) __('settings.domains.errors.provider_rejected');
            if (is_array($decoded) && is_array($decoded['errors'][0] ?? null)) {
                $candidate = trim((string) ($decoded['errors'][0]['message'] ?? ''));
                if ($candidate !== '') {
                    $redacted = str_replace($token, '[PROTEGIDO]', $candidate);
                    $message = mb_substr($redacted, 0, 300, 'UTF-8');
                }
            }

            throw new RuntimeException($message);
        }

        $result = $decoded['result'] ?? [];

        return is_array($result) ? $result : [];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findByHostname(string $hostname, string $zoneId, string $token): ?array
    {
        try {
            $result = $this->request(
                'GET',
                '/zones/' . rawurlencode($zoneId) . '/custom_hostnames?hostname=' . rawurlencode($hostname) . '&per_page=2',
                $token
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
