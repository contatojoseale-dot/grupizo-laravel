<?php

declare(strict_types=1);

namespace App\Domain\Email;

use App\Domain\Installation\InstallationEmailSettingsService;
use App\Domain\Security\PasswordPolicy;
use App\Domain\Security\PersonalData;
use Illuminate\Database\DatabaseManager;
use LogicException;

final class EmailTemplateQueue
{
    private const SENSITIVE = [
        'account.email_confirmation',
        'account.password_recovery',
        'account.two_factor_code',
        'team.invitation',
    ];

    public function __construct(
        private readonly DatabaseManager $database,
        private readonly EmailTemplateRenderer $renderer,
        private readonly InstallationEmailSettingsService $settings,
        private readonly PasswordPolicy $identity,
        private readonly PersonalData $personalData,
    ) {
    }

    /** @param array<string, mixed> $variables */
    public function enqueue(string $key, string $recipient, array $variables, ?string $locale = null): int|false
    {
        $recipient = $this->identity->normalizeEmail($recipient);
        if (!$this->identity->isValidEmail($recipient)) {
            return false;
        }

        $db = $this->database->connection();

        return $db->transaction(function () use ($db, $key, $recipient, $variables, $locale): int|false {
            // An edit cannot disable the model between the enabled check and the durable insert.
            $template = $db->table('email_templates')->where('template_key', $key)
                ->where('is_enabled', true)->sharedLock()->first();
            if ($template === null) {
                return false;
            }

            $message = $this->renderer->renderSnapshot((array) $template, ['email' => $recipient] + $variables, $locale);
            if ($message['subject'] === '' || mb_strlen($message['subject'], 'UTF-8') > 200) {
                throw new LogicException(__('email_templates.errors.subject'));
            }
            $settings = $this->settings->current();
            $sensitive = in_array($key, self::SENSITIVE, true);
            $timestamp = now();
            $payload = $this->personalData->encrypt(json_encode(['to' => $recipient] + $message, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));

            return (int) $db->table('email_logs')->insertGetId([
                'template_key' => $key,
                'recipient' => $recipient,
                'subject' => $sensitive ? $key : $message['subject'],
                'provider' => (string) ($settings['provider'] ?? 'smtp'),
                'status' => 'queued',
                'attempts' => 0,
                'max_attempts' => max(1, min(10, (int) ($settings['max_retries'] ?? 3))),
                'sensitive' => $sensitive,
                'payload_encrypted' => $payload,
                'available_at' => $timestamp,
                'queued_at' => $timestamp,
                'created_at' => $timestamp,
                'updated_at' => $timestamp,
            ]);
        });
    }
}
