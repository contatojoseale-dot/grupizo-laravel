<?php

declare(strict_types=1);

namespace App\Domain\Email;

final class LocalMailRelay
{
    public const HOST = 'grupizo-outbound';

    /** @param array<string, mixed> $settings */
    public static function allows(array $settings): bool
    {
        $sender = config('grupizo.outbound_mail.from');
        $url = parse_url((string) config('app.url'));
        $host = is_array($url) ? ($url['host'] ?? '') : '';

        return config('grupizo.outbound_mail.enabled') === true
            && is_array($url) && ($url['scheme'] ?? '') === 'https'
            && str_contains($host, '.') && filter_var($host, FILTER_VALIDATE_IP) === false
            && !isset($url['user']) && !isset($url['pass'])
            && (int) ($settings['smtp_port'] ?? 0) === 25
            && ($settings['smtp_encryption'] ?? null) === 'none'
            && ($settings['smtp_username'] ?? '') === ''
            && is_string($sender) && $sender !== ''
            && strcasecmp($sender, (string) ($settings['from_email'] ?? '')) === 0;
    }
}
