<?php

declare(strict_types=1);

namespace App\Domain\Installation;

interface SmtpConnectionTesterInterface
{
    /**
     * @param array{
     *     smtp_host: string,
     *     smtp_port: int,
     *     smtp_encryption: string,
     *     smtp_username: string,
     *     smtp_password: string,
     *     timeout_seconds: int
     * } $settings
     * @return array{ok: bool, latency_ms: int, server: string}
     */
    public function testConnection(array $settings): array;
}
