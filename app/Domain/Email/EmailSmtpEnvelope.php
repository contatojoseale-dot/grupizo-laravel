<?php

declare(strict_types=1);

namespace App\Domain\Email;

use SensitiveParameter;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

final class EmailSmtpEnvelope
{
    /** @param array{to: string, subject: string, text: string, html: string|null} $message */
    public function compose(
        string $fromAddress,
        string $fromName,
        string $replyTo,
        #[SensitiveParameter] array $message,
    ): Email {
        $email = (new Email())
            ->from(new Address($fromAddress, $fromName))
            ->to(new Address($message['to']))
            ->subject($message['subject'])
            ->text($message['text']);

        if ($replyTo !== '') {
            $email->replyTo(new Address($replyTo));
        }
        if ($message['html'] !== null && $message['html'] !== '') {
            $email->html($message['html']);
        }

        return $email;
    }
}
