<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Support\LegacyConfig;
use Illuminate\Support\Facades\Redis;
use RuntimeException;
use Tests\TestCase;

/**
 * Healthcheck (antes public/health.php), chamado pelo compose da VPS e pelo instalador.
 */
final class HealthTest extends TestCase
{
    public function testHealthyWithoutRedis(): void
    {
        config(['grupizo.redis_throttles' => false]);

        $this->get('/health.php')
            ->assertOk()
            ->assertJson([
                'status' => 'ok',
                'database' => 'ok',
                'redis' => 'not_configured',
                'instance' => substr(hash_hmac('sha256', 'selfhost-health', LegacyConfig::appKey()), 0, 24),
            ])
            ->assertCookieMissing((string) config('session.cookie'));
    }

    public function testUnavailableRedisMakesTheServiceUnhealthy(): void
    {
        config(['grupizo.redis_throttles' => true]);
        Redis::shouldReceive('connection')->andThrow(new RuntimeException('sem redis'));

        $this->get('/health.php')->assertStatus(503)->assertJson(['status' => 'unavailable', 'database' => 'ok', 'redis' => 'unavailable']);
    }
}
