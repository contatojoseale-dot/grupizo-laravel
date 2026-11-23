<?php

declare(strict_types=1);

namespace App\Domain\Email;

use SensitiveParameter;

interface EmailDeliveryTransport
{
    public function isReady(): bool;

    /**
     * A rejection means the provider definitely did not accept delivery. Return Unknown for an
     * indeterminate attempt, such as a timeout after transmitting the message.
     *
     * @param array{to: string, subject: string, text: string, html: string|null} $message
     */
    public function send(#[SensitiveParameter] array $message): EmailDeliveryResult;
}
