<?php

declare(strict_types=1);

namespace App\Domain\Security;

use Illuminate\Http\Request;

final class RequestFingerprint
{
    public function __construct(
        private readonly AppKeyResolver $keys,
    ) {
    }

    public function ip(?Request $request = null): string
    {
        $resolved = $request ?? request();
        $ip = (string) ($resolved->ip() ?? '');

        return filter_var($ip, FILTER_VALIDATE_IP) !== false ? $ip : '0.0.0.0';
    }

    public function userAgent(?Request $request = null): string
    {
        $resolved = $request ?? request();

        return substr((string) ($resolved->userAgent() ?? ''), 0, 500);
    }

    public function ipHash(?Request $request = null): string
    {
        return hash_hmac('sha256', $this->ip($request), $this->keys->appKey());
    }

    public function userAgentHash(?Request $request = null): string
    {
        return hash_hmac('sha256', $this->userAgent($request), $this->keys->appKey());
    }

    public function isHttps(?Request $request = null): bool
    {
        $resolved = $request ?? request();
        if ($resolved->isSecure()) {
            return true;
        }

        $forwardedProto = strtolower(trim(explode(',', (string) $resolved->header('X-Forwarded-Proto', ''))[0] ?? ''));

        return $forwardedProto === 'https';
    }

    /**
     * @param array<string, mixed> $metadata
     */
    public function requestId(?Request $request = null, array $metadata = []): string
    {
        $candidate = (string) ($metadata['request_id'] ?? '');
        if (preg_match('/^[A-Za-z0-9._:-]{6,64}$/', $candidate) === 1) {
            return $candidate;
        }

        $resolved = $request ?? request();
        $existing = $resolved->attributes->get('grupizo_request_id');
        if (is_string($existing) && $existing !== '') {
            return $existing;
        }

        $incoming = trim((string) $resolved->header('X-Request-Id', ''));
        $requestId = preg_match('/^[A-Za-z0-9._:-]{6,64}$/', $incoming) === 1
            ? $incoming
            : 'req_' . bin2hex(random_bytes(12));

        $resolved->attributes->set('grupizo_request_id', $requestId);

        return $requestId;
    }
}
