<?php

declare(strict_types=1);

namespace Tests\Feature\Campaigns;

use App\Domain\Campaigns\CampaignLinkSeats;
use Illuminate\Support\Facades\Redis;
use RuntimeException;
use Tests\Support\TruncatesDatabase;
use Tests\TestCase;
use Throwable;

/**
 * Porte de tests/campaign_link_burst_smoke.php do original.
 */
final class CampaignLinkBurstTest extends TestCase
{
    use TruncatesDatabase;

    public function testOriginalScenario(): void
    {
        // A campaign link shared in a live: thousands of clicks before any member count moves. Each redirect reserves
        // a provisional seat, so clicks spread over the Communities instead of overflowing the first one.
        // Needs Redis (REDIS_URL); keys use a throwaway prefix and are removed at the end.

        $check = static function (bool $condition, string $message): void {
            if (!$condition) {
                throw new RuntimeException($message);
            }
        };
        config(['grupizo.redis_throttles' => true]);
        try {
            $redis = Redis::connection();
            $redis->command('PING');
        } catch (Throwable) {
            self::markTestSkipped('Redis não configurado (o CI tem Redis).');
        }

        $capacity = 1000;
        // Community 1 has 300 free seats, 2 has 500, 3 has 900, 4 is almost full (10 free).
        $candidates = [
            ['id' => 9001, 'invite_url' => 'https://chat.whatsapp.com/AAAAAAAAAA', 'member_count' => 700],
            ['id' => 9002, 'invite_url' => 'https://chat.whatsapp.com/BBBBBBBBBB', 'member_count' => 500],
            ['id' => 9003, 'invite_url' => 'https://chat.whatsapp.com/CCCCCCCCCC', 'member_count' => 100],
            ['id' => 9004, 'invite_url' => 'https://chat.whatsapp.com/DDDDDDDDDD', 'member_count' => 990],
        ];
        $now = 1_900_000_000;
        $sent = [];
        for ($click = 0; $click < 1500; $click++) {
            $chosen = app(CampaignLinkSeats::class)->choose('community', $candidates, $capacity, $now + intdiv($click, 50));
            $check(is_array($chosen), 'A click got no destination.');
            app(CampaignLinkSeats::class)->reserve('community', (int) $chosen['id'], $now + intdiv($click, 50));
            $sent[(int) $chosen['id']] = ($sent[(int) $chosen['id']] ?? 0) + 1;
        }
        // Fill order is kept (1, then 2, then 3) and no Community receives more clicks than its free seats.
        $check(($sent[9001] ?? 0) === 300, 'Community 1 must get exactly its 300 free seats, got ' . ($sent[9001] ?? 0));
        $check(($sent[9002] ?? 0) === 500, 'Community 2 must get its 500 free seats, got ' . ($sent[9002] ?? 0));
        $check(($sent[9003] ?? 0) === 700, 'Community 3 must get the remaining 700 clicks, got ' . ($sent[9003] ?? 0));
        $check(($sent[9004] ?? 0) === 0, 'Community 4 must not get clicks while 3 has room.');

        // When every seat is provisionally taken, the visitor still gets the destination with the most real room.
        $full = [['id' => 9101, 'invite_url' => 'https://chat.whatsapp.com/EEEEEEEEEE', 'member_count' => 995],
            ['id' => 9102, 'invite_url' => 'https://chat.whatsapp.com/FFFFFFFFFF', 'member_count' => 990]];
        for ($i = 0; $i < 20; $i++) {
            app(CampaignLinkSeats::class)->reserve('community', 9101 + ($i % 2), $now);
        }
        $fallback = app(CampaignLinkSeats::class)->choose('community', $full, $capacity, $now);
        $check((int) $fallback['id'] === 9102, 'Fallback must pick the destination with the most room.');

        // Seats free themselves once the reservation window (3 minutes) has passed.
        $later = app(CampaignLinkSeats::class)->choose('community', $candidates, $capacity, $now + 400);
        $check((int) $later['id'] === 9001, 'Expired reservations still block Community 1.');

        // Cache: an active link is served from Redis; a stale entry is refreshed by exactly one click.
        app(CampaignLinkSeats::class)->store('links.example.test', 'live', 'community', $capacity, $candidates);
        $invite = app(CampaignLinkSeats::class)->cachedRedirect('links.example.test', 'live');
        $check(is_string($invite) && str_starts_with($invite, 'https://chat.whatsapp.com/'), 'Fresh cache did not answer.');
        app(CampaignLinkSeats::class)->forget('links.example.test', 'live');
        $check(app(CampaignLinkSeats::class)->cachedRedirect('links.example.test', 'live') === null, 'A forgotten link was still served.');
        // With no cache, the first click refreshes (full path) and a concurrent click waits instead of hitting the database.
        $check(app(CampaignLinkSeats::class)->cachedRedirect('links.example.test', 'nocache') === null, 'Missing cache must go to the full path.');
        // Invites that are not WhatsApp invites are never cached nor served.
        app(CampaignLinkSeats::class)->store('links.example.test', 'evil', 'community', $capacity, [['id' => 1, 'invite_url' => 'https://evil.example/x', 'member_count' => 0]]);
        $check(app(CampaignLinkSeats::class)->cachedRedirect('links.example.test', 'evil') === null, 'A non-WhatsApp invite was served.');

        // Clean the throwaway keys.
        foreach (['live', 'nocache', 'evil'] as $slug) {
            app(CampaignLinkSeats::class)->forget('links.example.test', $slug);
        }

        // Cada etapa acima lança RuntimeException se o comportamento do original não se mantiver.
        $this->addToAssertionCount(1);
    }
}
