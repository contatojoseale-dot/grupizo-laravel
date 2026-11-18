<?php

declare(strict_types=1);

namespace App\Domain\Campaigns;

use Illuminate\Redis\Connections\Connection as RedisConnection;
use Illuminate\Support\Facades\Redis;
use Throwable;

/**
 * Campaign link under bursts (a link shared in a live with thousands watching). Depends only on Config and
 * RedisClient, so public/join.php can redirect most clicks without the full bootstrap or a database connection.
 *
 * Seats: a Community's member count only rises once someone joins on WhatsApp, seconds after the click. Each
 * redirect reserves a provisional seat for RESERVATION_SECONDS, so the next clicks spill over to the next
 * Community with room instead of overflowing the first one. Seats of people who never joined free themselves.
 *
 * Cache: the link's destinations (validated by the full path) are kept for a few seconds. While fresh, clicks are
 * answered from Redis. When stale, exactly one click refreshes them through the full path while the others keep
 * using the previous list, so a burst never turns into a burst of database connections.
 */
final class CampaignLinkSeats
{
    private const RESERVATION_SECONDS = 180;
    private const BUCKET_SECONDS = 30;
    private const CACHE_FRESH_SECONDS = 5;
    private const CACHE_TTL_SECONDS = 120;
    private const INVITE_PATTERN = '#^https://chat\.whatsapp\.com/[A-Za-z0-9_-]{8,64}$#';
    private ?RedisConnection $redis = null;
    private bool $redisTried = false;

    /**
     * @param list<array<string,mixed>> $candidates rows with id, invite_url, member_count
     * @return null|array<mixed>
     */
    public function choose(string $kind, array $candidates, int $capacity, ?int $now = null): ?array
    {
        if ($candidates === []) {
            return null;
        }
        $pending = $this->pendingSeats($kind, array_map(fn (array $row): int => (int) $row['id'], $candidates), $now);
        foreach ($candidates as $candidate) {
            if ((int) $candidate['member_count'] + ($pending[(int) $candidate['id']] ?? 0) < $capacity) {
                return $candidate;
            }
        }
        // Every seat is provisionally taken: send to the destination with the most real room rather than failing,
        // since part of the reserved seats belong to people who will never join.
        usort($candidates, fn (array $a, array $b): int => ((int) $a['member_count'] + ($pending[(int) $a['id']] ?? 0))
            <=> ((int) $b['member_count'] + ($pending[(int) $b['id']] ?? 0)));
        return $candidates[0];
    }

    /** Called right before redirecting. Never blocks the visitor if Redis is unavailable. */
    public function reserve(string $kind, int $id, ?int $now = null): void
    {
        $redis = $this->redis();
        if ($redis === null || $id < 1 || !in_array($kind, ['community', 'group'], true)) {
            return;
        }
        try {
            $key = $this->seatKey($kind, $id, intdiv($now ?? time(), self::BUCKET_SECONDS));
            $redis->command('INCR', [$key]);
            $redis->command('EXPIRE', [$key, self::RESERVATION_SECONDS + self::BUCKET_SECONDS]);
        } catch (Throwable) {
            // Distribution degrades to "first with room", exactly the behaviour without Redis.
        }
    }

    /**
     * Fast path: the invite to redirect to (seat already reserved), or null when the full path must answer
     * (no cache, this click refreshes it, Redis unavailable, or nothing to offer).
     */
    public function cachedRedirect(string $host, string $slug): ?string
    {
        $redis = $this->redis();
        if ($redis === null) {
            return null;
        }
        try {
            $key = $this->cacheKey($host, $slug);
            $raw = $redis->command('GET', [$key]);
            if (!is_string($raw)) {
                if ($this->takeRefresh($redis, $key)) {
                    return null;
                }
                // Another click is filling the cache right now: wait for it briefly instead of hitting the database.
                for ($i = 0; $i < 20 && !is_string($raw); $i++) {
                    usleep(50_000);
                    $raw = $redis->command('GET', [$key]);
                }
                if (!is_string($raw)) {
                    return null;
                }
            }
            $data = json_decode($raw, true);
            if (!is_array($data) || !is_array($data['candidates'] ?? null)) {
                return null;
            }
            if ((int) ($data['fresh_until'] ?? 0) < time() && $this->takeRefresh($redis, $key)) {
                return null;
            }
            $kind = (string) ($data['kind'] ?? '');
            $destination = $this->choose($kind, $data['candidates'], max(1, (int) ($data['capacity'] ?? 1)));
            $invite = is_array($destination) ? (string) ($destination['invite_url'] ?? '') : '';
            if (preg_match(self::INVITE_PATTERN, $invite) !== 1) {
                return null;
            }
            $this->reserve($kind, (int) $destination['id']);
            return $invite;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Full path: keep the validated destinations of an active link for the next clicks.
     * @param array<mixed> $candidates
     */
    public function store(string $host, string $slug, string $kind, int $capacity, array $candidates): void
    {
        $redis = $this->redis();
        if ($redis === null) {
            return;
        }
        $rows = [];
        foreach ($candidates as $row) {
            if (preg_match(self::INVITE_PATTERN, (string) ($row['invite_url'] ?? '')) !== 1) {
                continue;
            }
            $rows[] = ['id' => (int) $row['id'], 'invite_url' => (string) $row['invite_url'], 'member_count' => (int) $row['member_count']];
        }
        try {
            $key = $this->cacheKey($host, $slug);
            if ($rows === []) {
                $redis->command('DEL', [$key, $key . ':refresh']);
                return;
            }
            $redis->command('SET', [$key, json_encode(['kind' => $kind, 'capacity' => $capacity, 'candidates' => $rows,
                'fresh_until' => time() + self::CACHE_FRESH_SECONDS], JSON_THROW_ON_ERROR), 'EX', self::CACHE_TTL_SECONDS]);
            $redis->command('DEL', [$key . ':refresh']);
        } catch (Throwable) {
            // Without the cache every click takes the full path, as before.
        }
    }

    /** A link that is no longer active must stop being served from the cache. */
    public function forget(string $host, string $slug): void
    {
        $redis = $this->redis();
        if ($redis === null) {
            return;
        }
        try {
            $key = $this->cacheKey($host, $slug);
            $redis->command('DEL', [$key, $key . ':refresh']);
        } catch (Throwable) {
        }
    }

    private function takeRefresh(RedisConnection $redis, string $key): bool
    {
        return $redis->command('SET', [$key . ':refresh', '1', 'NX', 'EX', 5]) === 'OK';
    }

    /**
     * Provisional seats per destination over the reservation window.
     * @param array<mixed> $ids
     * @return array<mixed>
     */
    private function pendingSeats(string $kind, array $ids, ?int $now = null): array
    {
        $redis = $this->redis();
        if ($redis === null || $ids === []) {
            return [];
        }
        $current = intdiv($now ?? time(), self::BUCKET_SECONDS);
        $buckets = intdiv(self::RESERVATION_SECONDS, self::BUCKET_SECONDS);
        $keys = [];
        foreach ($ids as $id) {
            for ($b = 0; $b < $buckets; $b++) {
                $keys[] = $this->seatKey($kind, $id, $current - $b);
            }
        }
        try {
            $values = $redis->command('MGET', $keys);
        } catch (Throwable) {
            return [];
        }
        $pending = [];
        foreach (is_array($values) ? array_values($values) : [] as $index => $value) {
            $id = $ids[intdiv($index, $buckets)] ?? null;
            if ($id !== null) {
                $pending[$id] = ($pending[$id] ?? 0) + max(0, (int) $value);
            }
        }
        return $pending;
    }

    private function seatKey(string $kind, int $id, int $bucket): string
    {
        return ('link-seat:' . $kind . ':' . $id . ':' . $bucket);
    }

    private function cacheKey(string $host, string $slug): string
    {
        return ('link-cache:' . hash('sha256', strtolower($host) . '|' . strtolower($slug)));
    }

    private function redis(): ?RedisConnection
    {
        if (!$this->redisTried) {
            $this->redisTried = true;
            try {
                $this->redis = (bool) config('grupizo.redis_throttles', false) ? Redis::connection() : null;
            } catch (Throwable) {
                $this->redis = null;
            }
        }

        return $this->redis;
    }
}
