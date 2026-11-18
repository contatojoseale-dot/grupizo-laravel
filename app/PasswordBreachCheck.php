<?php

declare(strict_types=1);

final class PasswordBreachCheck
{
    /**
     * Returns the number of known exposures, zero when absent, or null if the service is unavailable.
     * The full password and its full SHA-1 hash never leave this server.
     */
    public static function exposureCount(string $password): ?int
    {
        if (!Config::bool('PWNED_PASSWORDS_ENABLED', true)) {
            return 0;
        }

        $hash = strtoupper(sha1($password));
        $prefix = substr($hash, 0, 5);
        $suffix = substr($hash, 5);
        $response = self::rangeRequest($prefix);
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

    private static function rangeRequest(string $prefix): ?string
    {
        $url = 'https://api.pwnedpasswords.com/range/' . rawurlencode($prefix);
        $headers = [
            'Add-Padding: true',
            'User-Agent: Grupizo-Password-Security/1.0',
        ];

        try {
            if (function_exists('curl_init')) {
                $handle = curl_init($url);
                curl_setopt_array($handle, [
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_TIMEOUT => 8,
                    CURLOPT_CONNECTTIMEOUT => 4,
                    CURLOPT_HTTPHEADER => $headers,
                    CURLOPT_SSL_VERIFYPEER => true,
                    CURLOPT_SSL_VERIFYHOST => 2,
                ]);
                $body = curl_exec($handle);
                $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
                curl_close($handle);

                return $status === 200 && is_string($body) ? $body : null;
            }

            $context = stream_context_create([
                'http' => [
                    'header' => implode("\r\n", $headers),
                    'timeout' => 8,
                    'ignore_errors' => true,
                ],
                'ssl' => [
                    'verify_peer' => true,
                    'verify_peer_name' => true,
                ],
            ]);
            $body = file_get_contents($url, false, $context);
            return is_string($body) ? $body : null;
        } catch (Throwable) {
            return null;
        }
    }
}
