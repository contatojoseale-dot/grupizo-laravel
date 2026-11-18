<?php

declare(strict_types=1);

namespace App\Domain\Workers;

use App\Domain\Workers\Exceptions\ExternalWorkerApiException;
use Illuminate\Http\Request;

/**
 * Protocol verification, payload decoding, Bearer token extraction, and HMAC
 * signature validation for external worker and internal connector endpoints.
 */
final class ExternalWorkerApi
{
    /** Must match VERSION in public/worker/grupizo-worker.py: workers on another version restart to update. */
    public const LATEST_WORKER_VERSION = 'grupizo-worker/1.2';

    public const MAX_WORKER_PAYLOAD_BYTES = 2_000_000;
    public const MAX_INTERNAL_PAYLOAD_BYTES = 65_536;

    public function __construct(
        private readonly ExternalWorkerRepository $workers,
        private readonly ?string $callbackToken = null,
        private readonly ?string $apiToken = null,
    ) {
    }

    /**
     * Standard response headers announced on /api/worker/* endpoints.
     *
     * @return array<string, string>
     */
    public static function responseHeaders(): array
    {
        return [
            'Content-Type' => 'application/json; charset=utf-8',
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
            'X-Grupizo-Worker-Latest' => self::LATEST_WORKER_VERSION,
        ];
    }

    /**
     * Decodes a JSON body sent by an external worker, enforcing the 2 MB limit.
     *
     * @return array<string, mixed>
     */
    public function decodeWorkerPayload(string $raw): array
    {
        if (strlen($raw) > self::MAX_WORKER_PAYLOAD_BYTES) {
            throw new ExternalWorkerApiException(400, 'invalid_json');
        }

        if ($raw === '') {
            return [];
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            throw new ExternalWorkerApiException(400, 'invalid_json');
        }

        return $decoded;
    }

    /**
     * Verifies and decodes an internal payload from the WhatsApp connector signed with X-Grupizo-Signature.
     *
     * @return array<string, mixed>
     */
    public function verifyAndDecodeInternalPayload(string $raw, string $signature): array
    {
        $token = $this->resolveInternalToken();
        if (
            $raw === ''
            || strlen($raw) > self::MAX_INTERNAL_PAYLOAD_BYTES
            || $token === ''
            || preg_match('/^[a-f0-9]{64}$/i', $signature) !== 1
            || !hash_equals(hash_hmac('sha256', $raw, $token), strtolower($signature))
        ) {
            throw new ExternalWorkerApiException(403, 'forbidden');
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            throw new ExternalWorkerApiException(400, 'invalid_json');
        }

        return $decoded;
    }

    /**
     * Extracts the Authorization header, accounting for Apache mod_php server variables.
     */
    public static function extractAuthorizationHeader(Request $request): ?string
    {
        $header = $request->headers->get('Authorization');
        if (is_string($header) && $header !== '') {
            return $header;
        }

        foreach (['HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION'] as $serverKey) {
            $serverValue = $request->server($serverKey);
            if (is_string($serverValue) && $serverValue !== '') {
                return $serverValue;
            }
        }

        return null;
    }

    /**
     * Authenticates the active worker from an incoming HTTP request or throws a 401 protocol exception.
     *
     * @return array<string, mixed>
     */
    public function authenticateRequest(Request $request, string $version = ''): array
    {
        $worker = $this->workers->authenticate(self::extractAuthorizationHeader($request), $version);
        if ($worker === null) {
            throw new ExternalWorkerApiException(401, 'invalid_token');
        }

        return $worker;
    }

    private function resolveInternalToken(): string
    {
        $callback = $this->callbackToken ?? (is_string(config('grupizo.whatsapp.callback_token')) ? (string) config('grupizo.whatsapp.callback_token') : '');
        if ($callback !== '') {
            return $callback;
        }

        return $this->apiToken ?? (is_string(config('grupizo.whatsapp.api_token')) ? (string) config('grupizo.whatsapp.api_token') : '');
    }
}
