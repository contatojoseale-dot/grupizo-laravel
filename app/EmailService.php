<?php

declare(strict_types=1);

final class EmailService
{
    /** @param array<string,mixed> $variables */
    public static function queueTemplate(string $templateKey, string $to, array $variables = []): int|false
    {
        $to = Security::normalizeEmail($to);
        if (!Security::isValidEmail($to)) {
            return false;
        }
        $template = EmailTemplateRepository::find($templateKey);
        if ($template === null || !(bool) $template['is_enabled']) {
            return false;
        }
        $rendered = EmailTemplateService::renderTemplate($template, $variables + ['email' => $to]);
        return EmailDeliveryRepository::enqueue($templateKey, ['to' => $to] + $rendered, self::sensitiveTemplate($templateKey));
    }

    public static function queueTest(string $to, string $subject, string $text, string $html): int
    {
        return EmailDeliveryRepository::enqueue('system.email_test', ['to' => $to, 'subject' => $subject, 'text' => $text, 'html' => $html], false);
    }

    /** @param array<string,mixed> $settings @return array{ok:bool,latency_ms:int,server:string} */
    public static function testSettings(array $settings): array
    {
        return self::provider($settings)->testConnection();
    }

    public static function processNext(): bool
    {
        $job = EmailDeliveryRepository::claimNext();
        if ($job === null) {
            return false;
        }
        try {
            $settings = EmailSettingsRepository::current(true);
            if (!EmailSettingsRepository::configured($settings)) {
                throw new RuntimeException('O serviço de e-mail não está configurado ou está desativado.');
            }
            self::provider($settings)->send(EmailDeliveryRepository::payload($job));
            EmailDeliveryRepository::markSent($job);
        } catch (Throwable $exception) {
            EmailDeliveryRepository::markFailure($job, $exception, self::transient($exception));
        }
        return true;
    }

    /** @return array<string,mixed> */
    public static function overview(int $days = 30): array
    {
        $settings = EmailSettingsRepository::current();
        $metrics = EmailDeliveryRepository::metrics($days);
        $worker = WorkerRuntime::status('email');
        $configured = EmailSettingsRepository::configured($settings);
        $status = 'not_configured';
        if ($configured) {
            if (($settings['last_test_status'] ?? null) === 'failed') {
                $status = 'unavailable';
            } elseif (!$worker['active'] || $metrics['queued'] >= 100 || ($metrics['failed'] > 0 && $metrics['failed'] / max(1, $metrics['total']) >= .05)) {
                $status = 'unstable';
            } else {
                $status = 'operational';
            }
        }
        return ['settings' => $settings, 'metrics' => $metrics, 'worker' => $worker, 'status' => $status, 'recent' => EmailDeliveryRepository::recent(10), 'last_failure' => EmailDeliveryRepository::latestFailure()];
    }

    public static function safeError(Throwable $exception): string
    {
        $message = trim(preg_replace('/\s+/', ' ', $exception->getMessage()) ?? '');
        $message = preg_replace('/(?:password|senha|authorization|api[_ -]?key|token)\s*[=:]\s*[^\s,;]+/i', '$1=[protegido]', $message) ?? $message;
        return substr($message !== '' ? $message : 'Falha não identificada no provedor de e-mail.', 0, 500);
    }

    private static function provider(array $settings): EmailProviderInterface
    {
        return match ((string) ($settings['provider'] ?? 'smtp')) {
            'smtp' => new SmtpEmailProvider($settings),
            default => throw new RuntimeException('O provedor de e-mail configurado não está disponível.'),
        };
    }

    private static function sensitiveTemplate(string $key): bool
    {
        return in_array($key, ['account.email_confirmation','account.password_recovery','account.two_factor_code','team.invitation'], true);
    }

    private static function transient(Throwable $exception): bool
    {
        $message = strtolower($exception->getMessage());
        if (preg_match('/smtp\s+5\d\d/', $message) === 1 || str_contains($message, 'autenticação') || str_contains($message, 'senha smtp')) {
            return false;
        }
        return true;
    }
}
