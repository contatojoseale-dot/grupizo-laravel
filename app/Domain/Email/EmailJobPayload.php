<?php

declare(strict_types=1);

namespace App\Domain\Email;

use App\Domain\Security\PersonalData;
use Illuminate\Database\DatabaseManager;
use JsonException;
use RuntimeException;
use SensitiveParameter;

final class EmailJobPayload
{
    public function __construct(
        private readonly DatabaseManager $database,
        private readonly PersonalData $personalData,
    ) {
    }

    /** @return array{to: string, subject: string, text: string, html: string|null}|null */
    public function forClaim(int $id, #[SensitiveParameter] string $lockToken): ?array
    {
        if ($lockToken === '') {
            return null;
        }

        $job = $this->database->connection()->table('email_logs')->where('id', $id)
            ->where('status', 'processing')->where('lock_token', $lockToken)->first(['recipient', 'payload_encrypted']);
        if ($job === null) {
            return null;
        }

        try {
            $message = json_decode(
                $this->personalData->decrypt((string) $job->payload_encrypted),
                true,
                16,
                JSON_THROW_ON_ERROR,
            );
        } catch (JsonException | RuntimeException) {
            throw new RuntimeException('email_job_payload_invalid');
        }

        if (
            !is_array($message) || !is_string($message['to'] ?? null) || $message['to'] !== $job->recipient
            || !is_string($message['subject'] ?? null) || trim($message['subject']) === ''
            || preg_match('/[\r\n]/', $message['subject']) === 1 || !is_string($message['text'] ?? null)
            || (isset($message['html']) && !is_string($message['html']))
        ) {
            throw new RuntimeException('email_job_payload_invalid');
        }

        return [
            'to' => $message['to'],
            'subject' => $message['subject'],
            'text' => $message['text'],
            'html' => $message['html'] ?? null,
        ];
    }
}
