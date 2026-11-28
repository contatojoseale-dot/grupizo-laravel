<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\ConfigurationUrlParser;
use Tests\TestCase;

final class RedisCacheConfigurationTest extends TestCase
{
    public function testCacheDatabaseIsIndependentOfTheSharedRedisUrl(): void
    {
        $variables = [
            'REDIS_URL' => 'rediss://cache-user:fixture%40pass@redis.example.test:6380/0?database=0',
            'REDIS_CACHE_DB' => '2',
        ];
        $savedEnv = $_ENV;
        $savedServer = $_SERVER;

        try {
            $_ENV = array_replace($_ENV, $variables);
            $_SERVER = array_replace($_SERVER, $variables);

            $config = require base_path('config/database.php');
            $parser = new ConfigurationUrlParser();
            $default = $parser->parseConfiguration($config['redis']['default']);
            $cache = $parser->parseConfiguration($config['redis']['cache']);

            self::assertSame(0, (int) $default['database']);
            self::assertSame(2, (int) $cache['database']);
            self::assertSame('tls', $cache['driver']);
            self::assertSame('redis.example.test', $cache['host']);
            self::assertSame(6380, $cache['port']);
            self::assertSame('cache-user', $cache['username']);
            self::assertSame('fixture@pass', $cache['password']);
        } finally {
            $_ENV = $savedEnv;
            $_SERVER = $savedServer;
        }
    }
}
