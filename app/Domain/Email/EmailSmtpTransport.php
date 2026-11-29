<?php

declare(strict_types=1);

namespace App\Domain\Email;

use App\Domain\Installation\InstallationEmailSettingsService;
use App\Domain\Workers\EgressGateway;
use RuntimeException;
use SensitiveParameter;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;
use Symfony\Component\Mime\Email;

final class EmailSmtpTransport implements EmailDeliveryTransport
{
    public function __construct(
        private readonly InstallationEmailSettingsService $settings,
        private readonly EmailSmtpEnvelope $envelopes,
        private readonly EgressGateway $egress,
    ) {
    }

    public function isReady(): bool
    {
        return $this->hasUsableSettings($this->settings->current());
    }

    /** @param array{to: string, subject: string, text: string, html: string|null} $message */
    public function send(#[SensitiveParameter] array $message): EmailDeliveryResult
    {
        if (!$this->isReady()) {
            return EmailDeliveryResult::TemporaryRejection;
        }
        $settings = $this->settings->current(includePassword: true);
        if (!$this->hasUsableSettings($settings)) {
            return EmailDeliveryResult::TemporaryRejection;
        }

        $email = $this->envelopes->compose(
            (string) $settings['from_email'],
            (string) ($settings['from_name'] ?? ''),
            (string) ($settings['reply_to'] ?? ''),
            $message,
        );

        return $settings['smtp_host'] !== LocalMailRelay::HOST && $this->egress->shouldUseWorkers()
            ? $this->sendThroughWorker($settings, $email, $message['to'])
            : $this->sendDirectly($settings, $email);
    }

    /** @param array<string, mixed> $settings */
    private function hasUsableSettings(array $settings): bool
    {
        $port = (int) ($settings['smtp_port'] ?? 0);

        return ($settings['provider'] ?? null) === 'smtp' && $this->settings->configured($settings)
            && $port >= 1 && $port <= 65535
            && in_array($settings['smtp_encryption'] ?? null, ['none', 'tls', 'ssl'], true);
    }

    /** @param array<string, mixed> $settings */
    private function sendDirectly(#[SensitiveParameter] array $settings, #[SensitiveParameter] Email $email): EmailDeliveryResult
    {
        $security = (string) $settings['smtp_encryption'];
        $stream = new SocketStream();
        $stream->setTimeout($this->timeout($settings));
        $stream->setStreamOptions(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true]]);
        $transport = new EsmtpTransport((string) $settings['smtp_host'], (int) $settings['smtp_port'], $security === 'ssl', stream: $stream);
        $transport->setAutoTls($security === 'tls')->setRequireTls($security === 'tls');
        $transport->setUsername((string) ($settings['smtp_username'] ?? ''));
        $transport->setPassword((string) ($settings['smtp_password'] ?? ''));

        try {
            return $transport->send($email) !== null ? EmailDeliveryResult::Accepted : EmailDeliveryResult::Unknown;
        } catch (UnexpectedResponseException $exception) {
            $code = $exception->getCode();

            return match (true) {
                $code >= 400 && $code < 500 => EmailDeliveryResult::TemporaryRejection,
                $code >= 500 && $code < 600 => EmailDeliveryResult::PermanentRejection,
                default => EmailDeliveryResult::Unknown,
            };
        } catch (TransportExceptionInterface) {
            // A broken connection can mean that the message was accepted but its reply was lost.
            return EmailDeliveryResult::Unknown;
        } finally {
            $transport->stop();
        }
    }

    /** @param array<string, mixed> $settings */
    private function sendThroughWorker(#[SensitiveParameter] array $settings, #[SensitiveParameter] Email $email, string $to): EmailDeliveryResult
    {
        $timeout = $this->timeout($settings);
        try {
            $result = $this->egress->run('smtp', [
                'host' => (string) $settings['smtp_host'],
                'port' => (int) $settings['smtp_port'],
                'encryption' => (string) $settings['smtp_encryption'],
                'timeout' => $timeout,
                'username' => (string) ($settings['smtp_username'] ?? ''),
                'password' => (string) ($settings['smtp_password'] ?? ''),
                'from' => (string) $settings['from_email'],
                'to' => $to,
                'message_b64' => base64_encode($email->toString()),
            ], $timeout + 10);
        } catch (RuntimeException) {
            // The gateway does not guarantee where a failed or timed out delivery stopped.
            return EmailDeliveryResult::Unknown;
        }

        return ($result['accepted'] ?? null) === true ? EmailDeliveryResult::Accepted : EmailDeliveryResult::Unknown;
    }

    /** @param array<string, mixed> $settings */
    private function timeout(array $settings): int
    {
        return max(3, min(60, (int) ($settings['timeout_seconds'] ?? 15)));
    }
}
