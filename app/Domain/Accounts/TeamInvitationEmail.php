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
    public const STATUS_SKIPPED = 'skipped';
    public const STATUS_ALLOWED = 'allowed';
    public const STATUS_QUEUED = 'queued';
    public const STATUS_RATE_LIMITED = 'rate_limited';
    public const STATUS_FAILED = 'failed';

    public function __construct(
        private readonly EmailTemplateQueue $queue,
        private readonly EmailDeliveryTransport $delivery,
        private readonly TeamInvitationEmailRateLimiter $rateLimiter,
    ) {
    }

    public function reserveBeforeRenewal(int $organizationId, string $recipient): string
    {
        try {
            if (!$this->delivery->isReady()) {
                return self::STATUS_SKIPPED;
            }

            $decision = $this->rateLimiter->reserve($organizationId, $recipient);
            if (!$decision['allowed']) {
                Log::warning('Team invitation email rate limit exceeded.', [
                    'organization_id' => $organizationId,
                    'scope' => $decision['scope'],
                ]);

                return self::STATUS_RATE_LIMITED;
            }

            return self::STATUS_ALLOWED;
        } catch (Throwable) {
            Log::warning('Unable to evaluate team invitation email rate limit.');

            return self::STATUS_FAILED;
        }
    }

    public function enqueue(
        User $inviter,
        int $organizationId,
        string $organization,
        string $recipient,
        string $name,
        #[SensitiveParameter] string $url,
    ): string {
        try {
            if (!$this->delivery->isReady()) {
                return self::STATUS_SKIPPED;
            }

            $decision = $this->rateLimiter->reserve($organizationId, $recipient);
            if (!$decision['allowed']) {
                Log::warning('Team invitation email rate limit exceeded.', [
                    'organization_id' => $organizationId,
                    'scope' => $decision['scope'],
                ]);

                return self::STATUS_RATE_LIMITED;
            }

            return $this->enqueueReserved($inviter, $organization, $recipient, $name, $url);
        } catch (Throwable) {
            // The copyable invite remains valid even when email cannot be enqueued.
            Log::warning('Unable to queue team invitation email.');

            return self::STATUS_FAILED;
        }
    }

    public function enqueueReserved(
        User $inviter,
        string $organization,
        string $recipient,
        string $name,
        #[SensitiveParameter] string $url,
    ): string {
        try {
            $inviterName = trim((string) $inviter->first_name . ' ' . (string) $inviter->last_name);
            if ($this->queue->enqueue('team.invitation', $recipient, [
                'nome' => $name,
                'empresa' => $organization,
                'inviter_name' => $inviterName !== '' ? $inviterName : $organization,
                'expiration_days' => 1,
                'invitation_url' => $url,
            ], $inviter->locale) === false) {
                Log::warning('Team invitation email template unavailable.');

                return self::STATUS_FAILED;
            }

            return self::STATUS_QUEUED;
        } catch (Throwable) {
            // The copyable invite remains valid even when email cannot be enqueued.
            Log::warning('Unable to queue team invitation email.');

            return self::STATUS_FAILED;
        }
    }
}
