<?php

declare(strict_types=1);

namespace App\Domain\Accounts;

use App\Domain\Email\EmailDeliveryTransport;
use App\Domain\Email\EmailTemplateQueue;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use SensitiveParameter;
use Throwable;

final class TeamInvitationEmail
{
    public function __construct(
        private readonly EmailTemplateQueue $queue,
        private readonly EmailDeliveryTransport $delivery,
    ) {
    }

    public function enqueue(User $inviter, string $organization, string $recipient, string $name, #[SensitiveParameter] string $url): void
    {
        try {
            if (!$this->delivery->isReady()) {
                return;
            }

            $inviterName = trim((string) $inviter->first_name . ' ' . (string) $inviter->last_name);
            if ($this->queue->enqueue('team.invitation', $recipient, [
                'nome' => $name,
                'empresa' => $organization,
                'inviter_name' => $inviterName !== '' ? $inviterName : $organization,
                'expiration_days' => 1,
                'invitation_url' => $url,
            ], $inviter->locale) === false) {
                Log::warning('Team invitation email template unavailable.');
            }
        } catch (Throwable) {
            // The copyable invite remains valid even when email cannot be enqueued.
            Log::warning('Unable to queue team invitation email.');
        }
    }
}
