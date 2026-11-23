<?php

declare(strict_types=1);

namespace App\Domain\Email;

final class EmailDeliveryStep
{
    public function __construct(
        private readonly EmailJobClaim $claims,
        private readonly EmailJobPayload $payloads,
        private readonly EmailJobOutcome $outcomes,
        private readonly EmailDeliveryTransport $transport,
    ) {
    }

    public function processNext(): bool
    {
        if (!$this->transport->isReady()) {
            return false;
        }
        $claim = $this->claims->claimNext();
        if ($claim === null) {
            return false;
        }
        $id = $claim['id'];
        $token = $claim['lock_token'];
        $message = $this->payloads->forClaim($id, $token);
        if ($message === null) {
            return false;
        }

        match ($this->transport->send($message)) {
            EmailDeliveryResult::Accepted => $this->outcomes->markSent($id, $token),
            EmailDeliveryResult::TemporaryRejection => $this->outcomes->markConfirmedFailure($id, $token, retryable: true),
            EmailDeliveryResult::PermanentRejection => $this->outcomes->markConfirmedFailure($id, $token, retryable: false),
            // Keep the reservation intact for review rather than risk a duplicate external delivery.
            EmailDeliveryResult::Unknown => null,
        };

        return true;
    }
}
