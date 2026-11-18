<?php

declare(strict_types=1);

namespace App\Domain\Security;

use Illuminate\Support\Facades\Http;
use Throwable;

final class PasswordBreachCheck
{
    /**
     * Returns the number of known exposures, zero when absent, or null if the service is unavailable.
     * Only the 5-character SHA-1 prefix leaves this server (HIBP k-anonymity).
     */
    public function exposureCount(string $password): ?int
    {
        if (!(bool) config('grupizo.passwords.pwned_enabled', true)) {
            return 0;
        }

        $hash = strtoupper(sha1($password));
        $prefix = substr($hash, 0, 5);
        $suffix = substr($hash, 5);
        $response = $this->rangeRequest($prefix);
        if ($response === null) {
            return null;
        }

        foreach (preg_split('/\r\n|\r|\n/', $response) ?: [] as $line) {
            [$candidate, $count] = array_pad(explode(':', trim($line), 2), 2, null);
            if (is_string($candidate) && is_string($count) && hash_equals($suffix, strtoupper($candidate))) {
                return ctype_digit($count) ? (int) $count : 1;
            }
        }

        return 0;
    }

    public function failClosed(): bool
    {
        return (bool) config('grupizo.passwords.pwned_fail_closed', true);
    }

    private function rangeRequest(string $prefix): ?string
    {
        try {
            $response = Http::withHeaders([
                'Add-Padding' => 'true',
                'User-Agent' => 'Grupizo-Password-Security/1.0',
            ])
                ->connectTimeout(4)
                ->timeout(8)
                ->get('https://api.pwnedpasswords.com/range/' . rawurlencode($prefix));

            return $response->status() === 200 ? $response->body() : null;
        } catch (Throwable) {
            return null;
        }
    }
}
