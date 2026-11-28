<?php

declare(strict_types=1);

namespace App\Domain\Installation;

use RuntimeException;
use Throwable;

final class SocketSmtpConnectionTester implements SmtpConnectionTesterInterface
{
    public function testConnection(array $settings): array
    {
        $started = hrtime(true);
        $host = $settings['smtp_host'];
        $port = $settings['smtp_port'];
        $security = $settings['smtp_encryption'];
        $timeout = max(3, min(60, $settings['timeout_seconds']));
        $transport = $security === 'ssl' ? 'ssl' : 'tcp';

        $context = stream_context_create([
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
                'peer_name' => $host,
                'SNI_enabled' => true,
            ],
        ]);

        $errno = 0;
        $error = '';
        $socket = @stream_socket_client(
            $transport . '://' . $host . ':' . $port,
            $errno,
            $error,
            $timeout,
            STREAM_CLIENT_CONNECT,
            $context
        );

        if (!is_resource($socket)) {
            throw new RuntimeException((string) __('installation.errors.connect_failed'));
        }

        try {
            stream_set_timeout($socket, $timeout);
            $this->expect($socket, [220]);

            $localHost = preg_replace('/[^a-zA-Z0-9.-]/', '', (string) (gethostname() ?: 'localhost')) ?: 'localhost';
            try {
                $this->command($socket, 'EHLO ' . $localHost, [250]);
            } catch (Throwable) {
                $this->command($socket, 'HELO ' . $localHost, [250]);
            }

            if ($security === 'tls') {
                $this->command($socket, 'STARTTLS', [220]);
                $enabled = @stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
                if ($enabled !== true) {
                    throw new RuntimeException((string) __('installation.errors.tls_failed'));
                }
                $this->command($socket, 'EHLO ' . $localHost, [250]);
            }

            $username = trim($settings['smtp_username']);
            if ($username !== '') {
                $password = $settings['smtp_password'];
                if ($password === '') {
                    throw new RuntimeException((string) __('installation.errors.password_not_configured'));
                }
                $this->command($socket, 'AUTH LOGIN', [334]);
                $this->command($socket, base64_encode($username), [334], false);
                $this->command($socket, base64_encode($password), [235], false);
            }

            $this->command($socket, 'QUIT', [221, 250]);

            return [
                'ok' => true,
                'latency_ms' => max(0, (int) round((hrtime(true) - $started) / 1_000_000)),
                'server' => $host,
            ];
        } finally {
            fclose($socket);
        }
    }

    /**
     * @param resource $socket
     * @param list<int> $codes
     */
    private function command($socket, string $command, array $codes, bool $safeToExpose = true): string
    {
        if (fwrite($socket, $command . "\r\n") === false) {
            throw new RuntimeException((string) __('installation.errors.connection_closed'));
        }

        try {
            return $this->expect($socket, $codes);
        } catch (Throwable $exception) {
            if (!$safeToExpose) {
                throw new RuntimeException((string) __('installation.errors.auth_refused'));
            }

            throw $exception;
        }
    }

    /**
     * @param resource $socket
     * @param list<int> $codes
     */
    private function expect($socket, array $codes): string
    {
        $response = '';
        $code = 0;
        $more = false;

        do {
            $line = fgets($socket, 2048);
            if (!is_string($line) || $line === '') {
                throw new RuntimeException((string) __('installation.errors.no_response'));
            }
            $response .= $line;
            if (preg_match('/^(\d{3})([ -])/', $line, $match) !== 1) {
                continue;
            }
            $code = (int) $match[1];
            $more = $match[2] === '-';
        } while ($more);

        if (!in_array($code, $codes, true)) {
            $message = trim(preg_replace('/\s+/', ' ', substr($response, 4, 360)) ?? '');

            throw new RuntimeException('SMTP ' . $code . ($message !== '' ? ': ' . $message : '.'));
        }

        return $response;
    }
}
