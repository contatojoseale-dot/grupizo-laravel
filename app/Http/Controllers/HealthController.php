<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\LegacyConfig;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Throwable;

/**
 * Healthcheck do container e do instalador (antes public/health.php): banco e, quando a instalação usa Redis, o
 * Redis. O identificador da instância deriva da APP_KEY, para o instalador saber que o domínio aponta para esta VPS.
 */
final class HealthController extends Controller
{
    public function __invoke(): JsonResponse
    {
        $databaseAvailable = $this->available(static fn (): bool => DB::selectOne('SELECT 1 AS ok') !== null);
        $redisConfigured = (bool) config('grupizo.redis_throttles', false);
        $redisAvailable = $redisConfigured && $this->available(static function (): bool {
            $reply = Redis::connection()->command('ping');

            return $reply === true || (is_string($reply) && strtoupper($reply) === 'PONG') || (is_object($reply) && (string) $reply === 'PONG');
        });
        $healthy = $databaseAvailable && (!$redisConfigured || $redisAvailable);

        return new JsonResponse([
            'status' => $healthy ? 'ok' : 'unavailable',
            'database' => $databaseAvailable ? 'ok' : 'unavailable',
            'instance' => substr(hash_hmac('sha256', 'selfhost-health', LegacyConfig::appKey()), 0, 24),
            'redis' => !$redisConfigured ? 'not_configured' : ($redisAvailable ? 'ok' : 'unavailable'),
            'time' => gmdate(DATE_ATOM),
        ], $healthy ? 200 : 503, [], JSON_UNESCAPED_SLASHES);
    }

    /** @param callable(): bool $probe */
    private function available(callable $probe): bool
    {
        try {
            return $probe();
        } catch (Throwable) {
            // Indisponibilidade é a própria resposta do healthcheck; o detalhe fica no log do serviço.
            return false;
        }
    }
}
