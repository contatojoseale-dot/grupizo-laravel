<?php

declare(strict_types=1);

namespace App\Domain\Auth;

use App\Domain\Security\AppKeyResolver;
use App\Domain\Security\RequestFingerprint;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Throwable;

final class RateLimiter
{
    public function __construct(
        private readonly AppKeyResolver $keys,
        private readonly RequestFingerprint $fingerprint,
    ) {
    }

    public function key(string $action, string $identifier, ?Request $request = null): string
    {
        return hash_hmac(
            'sha256',
            $action . '|' . $identifier . '|' . $this->fingerprint->ip($request),
            $this->keys->appKey()
        );
    }

    public function isAllowed(string $action, string $key): bool
    {
        if ($this->redisEnabled()) {
            try {
                if ((int) Redis::connection()->command('exists', [$this->redisLockKey($action, $key)]) === 1) {
                    return false;
                }
            } catch (Throwable) {
                // Durable database table below continues protecting the endpoint.
            }
        }

        $lockedUntil = DB::table('auth_throttles')
            ->where('action_name', $action)
            ->where('identifier_hash', $key)
            ->value('locked_until');

        return !is_string($lockedUntil) || $lockedUntil === '' || $this->timestamp($lockedUntil) <= time();
    }

    public function registerFailure(
        string $action,
        string $key,
        int $limit,
        int $windowSeconds,
        int $lockSeconds,
    ): void {
        if ($this->redisEnabled()) {
            try {
                $attemptKey = $this->redisAttemptKey($action, $key);
                $attempts = (int) Redis::connection()->command('incr', [$attemptKey]);
                if ($attempts === 1) {
                    Redis::connection()->command('expire', [$attemptKey, max(1, $windowSeconds)]);
                }
                if ($attempts >= $limit) {
                    Redis::connection()->command('set', [$this->redisLockKey($action, $key), '1', 'EX', max(1, $lockSeconds)]);
                }
            } catch (Throwable) {
                // Redis distributes fast; database remains the durable source of truth.
            }
        }

        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $nowValue = $now->format('Y-m-d H:i:s');

        DB::transaction(function () use ($action, $key, $limit, $windowSeconds, $lockSeconds, $now, $nowValue): void {
            $query = DB::table('auth_throttles')
                ->where('action_name', $action)
                ->where('identifier_hash', $key);

            if ($this->supportsForUpdate()) {
                $query->lockForUpdate();
            }

            $existing = $query->first(['attempts', 'first_attempt_at']);

            if ($existing !== null) {
                $firstAttempt = $this->timestamp((string) $existing->first_attempt_at);
                $inWindow = $firstAttempt + $windowSeconds >= $now->getTimestamp();
                $attempts = $inWindow ? ((int) $existing->attempts + 1) : 1;
                $firstAttemptValue = $inWindow ? (string) $existing->first_attempt_at : $nowValue;
                $lockedUntil = $attempts >= $limit
                    ? gmdate('Y-m-d H:i:s', $now->getTimestamp() + $lockSeconds)
                    : null;

                DB::table('auth_throttles')
                    ->where('action_name', $action)
                    ->where('identifier_hash', $key)
                    ->update([
                        'attempts' => $attempts,
                        'first_attempt_at' => $firstAttemptValue,
                        'locked_until' => $lockedUntil,
                        'updated_at' => $nowValue,
                    ]);

                return;
            }

            DB::table('auth_throttles')->insert([
                'action_name' => $action,
                'identifier_hash' => $key,
                'attempts' => 1,
                'lock_level' => 0,
                'first_attempt_at' => $nowValue,
                'locked_until' => null,
                'updated_at' => $nowValue,
            ]);
        });
    }

    /**
     * Escalating lockout: from the $threshold-th failure, each further failure locks again with the next
     * duration in $ladder (the last one repeats). Resets after $quietSeconds without failures or on clear().
     *
     * @param list<int> $ladder
     */
    public function registerEscalatingFailure(
        string $action,
        string $key,
        int $threshold,
        array $ladder,
        int $quietSeconds,
    ): void {
        $now = time();
        $nowValue = gmdate('Y-m-d H:i:s', $now);

        DB::transaction(function () use ($action, $key, $threshold, $ladder, $quietSeconds, $now, $nowValue): void {
            $query = DB::table('auth_throttles')
                ->where('action_name', $action)
                ->where('identifier_hash', $key);

            if ($this->supportsForUpdate()) {
                $query->lockForUpdate();
            }

            $row = $query->first(['attempts', 'lock_level', 'updated_at']);
            $quiet = $row === null || $this->timestamp((string) $row->updated_at) + $quietSeconds < $now;
            $attempts = $quiet ? 1 : min(30000, (int) $row->attempts + 1);
            $level = $quiet ? 0 : (int) $row->lock_level;
            $lockedUntil = null;

            if ($attempts >= $threshold && $ladder !== []) {
                $lockedUntil = gmdate('Y-m-d H:i:s', $now + $ladder[min($level, count($ladder) - 1)]);
                $level = min(100, $level + 1);
            }

            if ($row !== null) {
                $payload = [
                    'attempts' => $attempts,
                    'lock_level' => $level,
                    'locked_until' => $lockedUntil,
                    'updated_at' => $nowValue,
                ];
                if ($quiet) {
                    $payload['first_attempt_at'] = $nowValue;
                }

                DB::table('auth_throttles')
                    ->where('action_name', $action)
                    ->where('identifier_hash', $key)
                    ->update($payload);

                return;
            }

            DB::table('auth_throttles')->insert([
                'action_name' => $action,
                'identifier_hash' => $key,
                'attempts' => $attempts,
                'lock_level' => $level,
                'first_attempt_at' => $nowValue,
                'locked_until' => $lockedUntil,
                'updated_at' => $nowValue,
            ]);
        });
    }

    public function lockRemaining(string $action, string $key): int
    {
        $lockedUntil = DB::table('auth_throttles')
            ->where('action_name', $action)
            ->where('identifier_hash', $key)
            ->value('locked_until');

        return is_string($lockedUntil) && $lockedUntil !== ''
            ? max(0, $this->timestamp($lockedUntil) - time())
            : 0;
    }

    public function clear(string $action, string $key): void
    {
        if ($this->redisEnabled()) {
            try {
                Redis::connection()->command('del', [
                    $this->redisAttemptKey($action, $key),
                    $this->redisLockKey($action, $key),
                ]);
            } catch (Throwable) {
                // Ignore transient Redis cleanup failure; durable state is cleared below.
            }
        }

        DB::table('auth_throttles')
            ->where('action_name', $action)
            ->where('identifier_hash', $key)
            ->delete();
    }

    private function supportsForUpdate(): bool
    {
        return DB::connection()->getDriverName() !== 'sqlite';
    }

    private function redisEnabled(): bool
    {
        return (bool) config('grupizo.redis_throttles', false);
    }

    private function timestamp(string $value): int
    {
        $trimmed = trim($value);
        $hasZone = preg_match('/(?:Z|[+-]\d{2}(?::?\d{2})?)$/', $trimmed) === 1;

        return (int) strtotime($trimmed . ($hasZone ? '' : ' UTC'));
    }

    private function redisAttemptKey(string $action, string $key): string
    {
        return 'rate:' . hash('sha256', $action . '|' . $key);
    }

    private function redisLockKey(string $action, string $key): string
    {
        return 'rate-lock:' . hash('sha256', $action . '|' . $key);
    }
}
