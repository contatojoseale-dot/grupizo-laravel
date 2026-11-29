<?php

declare(strict_types=1);

namespace App\Domain\Accounts;

use App\Domain\Security\AppKeyResolver;
use App\Domain\Security\PasswordPolicy;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;

/**
 * Rate-limits queued team invitation and resend emails per organization and per normalized
 * recipient without storing personal data in throttle keys or logs.
 */
final class TeamInvitationEmailRateLimiter
{
    public const ACTION_ORGANIZATION = 'team_invite_email_org';
    public const ACTION_RECIPIENT = 'team_invite_email_recipient';

    public const DEFAULT_RECIPIENT_LIMIT = 3;
    public const DEFAULT_ORGANIZATION_LIMIT = 20;
    public const DEFAULT_WINDOW_SECONDS = 3600;

    public function __construct(
        private readonly AppKeyResolver $keys,
        private readonly PasswordPolicy $identity,
    ) {
    }

    public function organizationKey(int $organizationId): string
    {
        return hash_hmac(
            'sha256',
            self::ACTION_ORGANIZATION . '|' . $organizationId,
            $this->keys->appKey()
        );
    }

    public function recipientKey(int $organizationId, string $recipient): string
    {
        $normalized = $this->identity->normalizeEmail($recipient);

        return hash_hmac(
            'sha256',
            self::ACTION_RECIPIENT . '|' . $organizationId . '|' . $normalized,
            $this->keys->appKey()
        );
    }

    /**
     * Atomically checks and consumes one invitation email slot for both the organization and
     * the normalized recipient within the configured fixed window.
     *
     * @return array{allowed: bool, scope: 'organization'|'recipient'|null, retry_after: int}
     */
    public function reserve(int $organizationId, string $recipient): array
    {
        $organizationLimit = $this->organizationLimit();
        $recipientLimit = $this->recipientLimit();
        $windowSeconds = $this->windowSeconds();
        $organizationHash = $this->organizationKey($organizationId);
        $recipientHash = $this->recipientKey($organizationId, $recipient);

        $now = Date::now('UTC');
        $nowTs = $now->getTimestamp();
        $nowValue = $now->format('Y-m-d H:i:s');

        /** @var array{allowed: bool, scope: 'organization'|'recipient'|null, retry_after: int} $decision */
        $decision = DB::transaction(function () use (
            $organizationHash,
            $recipientHash,
            $organizationLimit,
            $recipientLimit,
            $windowSeconds,
            $nowTs,
            $nowValue,
        ): array {
            // Always acquire locks in a fixed order (organization before recipient) to prevent deadlocks.
            $organizationRow = $this->lockBucket(self::ACTION_ORGANIZATION, $organizationHash, $nowValue);
            $recipientRow = $this->lockBucket(self::ACTION_RECIPIENT, $recipientHash, $nowValue);

            $organizationState = $this->evaluateBucket($organizationRow, $organizationLimit, $windowSeconds, $nowTs);
            if (!$organizationState['allowed']) {
                return [
                    'allowed' => false,
                    'scope' => 'organization',
                    'retry_after' => $organizationState['retry_after'],
                ];
            }

            $recipientState = $this->evaluateBucket($recipientRow, $recipientLimit, $windowSeconds, $nowTs);
            if (!$recipientState['allowed']) {
                return [
                    'allowed' => false,
                    'scope' => 'recipient',
                    'retry_after' => $recipientState['retry_after'],
                ];
            }

            $this->recordUsage(
                self::ACTION_ORGANIZATION,
                $organizationHash,
                $organizationState,
                $organizationLimit,
                $windowSeconds,
                $nowTs,
                $nowValue
            );
            $this->recordUsage(
                self::ACTION_RECIPIENT,
                $recipientHash,
                $recipientState,
                $recipientLimit,
                $windowSeconds,
                $nowTs,
                $nowValue
            );

            return [
                'allowed' => true,
                'scope' => null,
                'retry_after' => 0,
            ];
        });

        return $decision;
    }

    public function recipientLimit(): int
    {
        return max(1, (int) config('grupizo.outbound_mail.invite_recipient_limit', self::DEFAULT_RECIPIENT_LIMIT));
    }

    public function organizationLimit(): int
    {
        return max(1, (int) config('grupizo.outbound_mail.invite_organization_limit', self::DEFAULT_ORGANIZATION_LIMIT));
    }

    public function windowSeconds(): int
    {
        return max(1, (int) config('grupizo.outbound_mail.invite_window_seconds', self::DEFAULT_WINDOW_SECONDS));
    }

    /**
     * @return array{attempts: int, first_attempt_at: string, locked_until: ?string}
     */
    private function lockBucket(string $action, string $hash, string $nowValue): array
    {
        DB::table('auth_throttles')->insertOrIgnore([
            'action_name' => $action,
            'identifier_hash' => $hash,
            'attempts' => 0,
            'lock_level' => 0,
            'first_attempt_at' => $nowValue,
            'locked_until' => null,
            'updated_at' => $nowValue,
        ]);

        $query = DB::table('auth_throttles')
            ->where('action_name', $action)
            ->where('identifier_hash', $hash);

        if (DB::connection()->getDriverName() !== 'sqlite') {
            $query->lockForUpdate();
        }

        $row = $query->first(['attempts', 'first_attempt_at', 'locked_until']);

        return [
            'attempts' => $row !== null ? (int) $row->attempts : 0,
            'first_attempt_at' => $row !== null ? (string) $row->first_attempt_at : $nowValue,
            'locked_until' => $row !== null && $row->locked_until !== null ? (string) $row->locked_until : null,
        ];
    }

    /**
     * @param array{attempts: int, first_attempt_at: string, locked_until: ?string} $row
     * @return array{allowed: bool, in_window: bool, attempts: int, first_attempt_ts: int, retry_after: int}
     */
    private function evaluateBucket(array $row, int $limit, int $windowSeconds, int $nowTs): array
    {
        $attempts = $row['attempts'];
        $firstAttemptTs = $this->timestamp($row['first_attempt_at']);
        $lockedUntilRaw = $row['locked_until'];
        $lockedUntilTs = is_string($lockedUntilRaw) && $lockedUntilRaw !== ''
            ? $this->timestamp($lockedUntilRaw)
            : 0;

        if ($lockedUntilTs > $nowTs) {
            return [
                'allowed' => false,
                'in_window' => true,
                'attempts' => $attempts,
                'first_attempt_ts' => $firstAttemptTs,
                'retry_after' => $lockedUntilTs - $nowTs,
            ];
        }

        $windowEnd = $firstAttemptTs + $windowSeconds;
        $inWindow = $attempts > 0 && $windowEnd > $nowTs;
        if ($inWindow && $attempts >= $limit) {
            return [
                'allowed' => false,
                'in_window' => true,
                'attempts' => $attempts,
                'first_attempt_ts' => $firstAttemptTs,
                'retry_after' => max(1, $windowEnd - $nowTs),
            ];
        }

        return [
            'allowed' => true,
            'in_window' => $inWindow,
            'attempts' => $attempts,
            'first_attempt_ts' => $firstAttemptTs,
            'retry_after' => 0,
        ];
    }

    /**
     * @param array{allowed: bool, in_window: bool, attempts: int, first_attempt_ts: int, retry_after: int} $state
     */
    private function recordUsage(
        string $action,
        string $hash,
        array $state,
        int $limit,
        int $windowSeconds,
        int $nowTs,
        string $nowValue,
    ): void {
        $nextAttempts = $state['in_window'] ? ($state['attempts'] + 1) : 1;
        $firstAttemptTs = $state['in_window'] ? $state['first_attempt_ts'] : $nowTs;
        $firstAttemptValue = gmdate('Y-m-d H:i:s', $firstAttemptTs);
        $lockedUntil = $nextAttempts >= $limit
            ? gmdate('Y-m-d H:i:s', $firstAttemptTs + $windowSeconds)
            : null;

        DB::table('auth_throttles')
            ->where('action_name', $action)
            ->where('identifier_hash', $hash)
            ->update([
                'attempts' => $nextAttempts,
                'first_attempt_at' => $firstAttemptValue,
                'locked_until' => $lockedUntil,
                'updated_at' => $nowValue,
            ]);
    }

    private function timestamp(string $value): int
    {
        $trimmed = trim($value);
        if ($trimmed === '') {
            return 0;
        }
        $hasZone = preg_match('/(?:Z|[+-]\d{2}(?::?\d{2})?)$/', $trimmed) === 1;

        return (int) strtotime($trimmed . ($hasZone ? '' : ' UTC'));
    }
}
