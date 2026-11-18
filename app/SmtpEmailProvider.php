<?php

declare(strict_types=1);

final class SmtpEmailProvider implements EmailProviderInterface
{
    /** @var resource|null */
    private $socket = null;

    /** @param array<string,mixed> $settings */
    public function __construct(private readonly array $settings)
    {
    }

    public function testConnection(): array
    {
        $started = hrtime(true);
        if (EgressGateway::shouldUseWorkers()) {
            EgressGateway::run('smtp_test', $this->workerSettings(), (int) $this->settings['timeout_seconds']);
            return ['ok' => true, 'latency_ms' => self::elapsed($started), 'server' => (string) $this->settings['smtp_host']];
        }
        try {
            $this->connect();
            $this->command('QUIT', [221, 250]);
            return ['ok' => true, 'latency_ms' => self::elapsed($started), 'server' => (string) $this->settings['smtp_host']];
        } finally {
            $this->close();
        }
    }

    public function send(array $message): array
    {
        if (!filter_var($message['to'] ?? '', FILTER_VALIDATE_EMAIL)) {
            throw new LogicException('Destinatário de e-mail inválido.');
        }
        $started = hrtime(true);
        if (EgressGateway::shouldUseWorkers()) {
            // The worker's smtplib performs SMTP dot-stuffing itself: send the message as built.
            $raw = str_replace("\n", "\r\n", str_replace(["\r\n", "\r"], "\n", $this->messagePayload($message)));
            EgressGateway::run('smtp', $this->workerSettings() + [
                'from' => (string) $this->settings['from_email'], 'to' => (string) $message['to'], 'message_b64' => base64_encode($raw),
            ], (int) $this->settings['timeout_seconds'] + 10);
            return ['accepted' => true, 'provider_id' => null, 'latency_ms' => self::elapsed($started)];
        }
        try {
            $this->connect();
            $from = (string) $this->settings['from_email'];
            $this->command('MAIL FROM:<' . $from . '>', [250]);
            $this->command('RCPT TO:<' . (string) $message['to'] . '>', [250, 251]);
            $this->command('DATA', [354]);
            $payload = $this->messagePayload($message);
            $payload = preg_replace('/(?m)^\./', '..', str_replace(["\r\n", "\r"], "\n", $payload)) ?? $payload;
            $payload = str_replace("\n", "\r\n", $payload);
            fwrite($this->socket, $payload . "\r\n.\r\n");
            $this->expect([250]);
            $this->command('QUIT', [221, 250]);
            return ['accepted' => true, 'provider_id' => null, 'latency_ms' => self::elapsed($started)];
        } finally {
            $this->close();
        }
    }

    /** @return array<string,mixed> */
    private function workerSettings(): array
    {
        return [
            'host' => (string) $this->settings['smtp_host'], 'port' => (int) $this->settings['smtp_port'],
            'encryption' => (string) $this->settings['smtp_encryption'], 'timeout' => (int) $this->settings['timeout_seconds'],
            'username' => trim((string) ($this->settings['smtp_username'] ?? '')), 'password' => (string) ($this->settings['smtp_password'] ?? ''),
        ];
    }

    private function connect(): void
    {
        $host = (string) $this->settings['smtp_host'];
        $port = (int) $this->settings['smtp_port'];
        $security = (string) $this->settings['smtp_encryption'];
        $timeout = (int) $this->settings['timeout_seconds'];
        $transport = $security === 'ssl' ? 'ssl' : 'tcp';
        $context = stream_context_create(['ssl' => [
            'verify_peer' => true,
            'verify_peer_name' => true,
            'peer_name' => $host,
            'SNI_enabled' => true,
        ]]);
        $errno = 0;
        $error = '';
        $socket = @stream_socket_client($transport . '://' . $host . ':' . $port, $errno, $error, $timeout, STREAM_CLIENT_CONNECT, $context);
        if (!is_resource($socket)) {
            throw new RuntimeException('Não foi possível conectar ao servidor SMTP.');
        }
        stream_set_timeout($socket, $timeout);
        $this->socket = $socket;
        $this->expect([220]);
        $hostname = preg_replace('/[^a-zA-Z0-9.-]/', '', (string) (gethostname() ?: 'localhost')) ?: 'localhost';
        try {
            $this->command('EHLO ' . $hostname, [250]);
        } catch (Throwable) {
            $this->command('HELO ' . $hostname, [250]);
        }

        if ($security === 'tls') {
            $this->command('STARTTLS', [220]);
            $enabled = @stream_socket_enable_crypto($this->socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
            if ($enabled !== true) {
                throw new RuntimeException('Não foi possível estabelecer uma conexão TLS com o servidor SMTP.');
            }
            $this->command('EHLO ' . $hostname, [250]);
        }

        $username = trim((string) ($this->settings['smtp_username'] ?? ''));
        if ($username !== '') {
            $password = (string) ($this->settings['smtp_password'] ?? '');
            if ($password === '') {
                throw new RuntimeException('A senha SMTP não está configurada.');
            }
            $this->command('AUTH LOGIN', [334]);
            $this->command(base64_encode($username), [334], false);
            $this->command(base64_encode($password), [235], false);
        }
    }

    /** @param list<int> $codes */
    private function command(string $command, array $codes, bool $safeToExpose = true): string
    {
        if (!is_resource($this->socket)) {
            throw new RuntimeException('Conexão SMTP indisponível.');
        }
        if (fwrite($this->socket, $command . "\r\n") === false) {
            throw new RuntimeException('O servidor SMTP encerrou a conexão.');
        }
        try {
            return $this->expect($codes);
        } catch (Throwable $exception) {
            if (!$safeToExpose) {
                throw new RuntimeException('A autenticação SMTP foi recusada.');
            }
            throw $exception;
        }
    }

    /** @param list<int> $codes */
    private function expect(array $codes): string
    {
        if (!is_resource($this->socket)) {
            throw new RuntimeException('Conexão SMTP indisponível.');
        }
        $response = '';
        $code = 0;
        do {
            $line = fgets($this->socket, 2048);
            if (!is_string($line) || $line === '') {
                throw new RuntimeException('O servidor SMTP não respondeu.');
            }
            $response .= $line;
            if (preg_match('/^(\d{3})([ -])/', $line, $match) !== 1) {
                continue;
            }
            $code = (int) $match[1];
            $more = $match[2] === '-';
        } while ($more ?? false);
        if (!in_array($code, $codes, true)) {
            $message = trim(preg_replace('/\s+/', ' ', substr($response, 4, 360)) ?? '');
            throw new RuntimeException('SMTP ' . $code . ($message !== '' ? ': ' . $message : '.'));
        }
        return $response;
    }

    /** @param array{to:string,subject:string,text:string,html:?string} $message */
    private function messagePayload(array $message): string
    {
        $fromName = trim((string) ($this->settings['from_name'] ?? 'Grupizo'));
        $fromEmail = (string) $this->settings['from_email'];
        $headers = [
            'Date: ' . gmdate(DATE_RFC2822),
            'From: ' . self::encoded($fromName) . ' <' . $fromEmail . '>',
            'To: <' . (string) $message['to'] . '>',
            'Subject: ' . self::encoded((string) $message['subject']),
            'Message-ID: <' . bin2hex(random_bytes(16)) . '@' . preg_replace('/[^a-zA-Z0-9.-]/', '', explode('@', $fromEmail)[1] ?? 'localhost') . '>',
            'MIME-Version: 1.0',
        ];
        $replyTo = trim((string) ($this->settings['reply_to'] ?? ''));
        if ($replyTo !== '') {
            $headers[] = 'Reply-To: <' . $replyTo . '>';
        }
        $html = $message['html'] ?? null;
        if (!is_string($html) || $html === '') {
            $headers[] = 'Content-Type: text/plain; charset=UTF-8';
            $headers[] = 'Content-Transfer-Encoding: quoted-printable';
            return implode("\r\n", $headers) . "\r\n\r\n" . quoted_printable_encode((string) $message['text']);
        }
        $boundary = 'grupizo_' . bin2hex(random_bytes(18));
        $headers[] = 'Content-Type: multipart/alternative; boundary="' . $boundary . '"';
        return implode("\r\n", $headers) . "\r\n\r\n"
            . '--' . $boundary . "\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: quoted-printable\r\n\r\n"
            . quoted_printable_encode((string) $message['text'])
            . "\r\n--" . $boundary . "\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: quoted-printable\r\n\r\n"
            . quoted_printable_encode($html) . "\r\n--" . $boundary . "--";
    }

    private static function encoded(string $value): string
    {
        $value = trim(str_replace(["\r", "\n"], '', $value));
        return function_exists('mb_encode_mimeheader') ? mb_encode_mimeheader($value, 'UTF-8', 'B', "\r\n") : $value;
    }

    private static function elapsed(int $started): int
    {
        return max(0, (int) round((hrtime(true) - $started) / 1_000_000));
    }

    private function close(): void
    {
        if (is_resource($this->socket)) {
            fclose($this->socket);
        }
        $this->socket = null;
    }
}
