<?php

declare(strict_types=1);

/**
 * URLs de webhook com capacidades separadas para teste e produção.
 *
 * A URL de produção mantém o token legado para não invalidar integrações já
 * configuradas. A URL de teste usa outra assinatura e só funciona enquanto
 * houver uma escuta efêmera registrada no banco.
 */
final class AutomationWebhook
{
    public const TEST_WINDOW_SECONDS = 120;

    public static function token(int $automationId): string
    {
        return self::base64Url(hash_hmac('sha256', 'automation-webhook|' . $automationId, Config::appKey(), true));
    }

    public static function url(int $automationId): string
    {
        return self::productionUrl($automationId);
    }

    public static function productionUrl(int $automationId): string
    {
        return Config::appUrl() . '/api/automation-webhook.php?automation=' . $automationId . '&token=' . rawurlencode(self::token($automationId));
    }

    public static function testToken(int $automationId): string
    {
        return self::base64Url(hash_hmac('sha256', 'automation-webhook-test|' . $automationId, Config::appKey(), true));
    }

    public static function testUrl(int $automationId): string
    {
        return Config::appUrl() . '/api/automation-webhook.php?mode=test&automation=' . $automationId . '&token=' . rawurlencode(self::testToken($automationId));
    }

    public static function verify(int $automationId, string $token): bool
    {
        return preg_match('/^[A-Za-z0-9_-]{43}$/', $token) === 1 && hash_equals(self::token($automationId), $token);
    }

    public static function verifyTest(int $automationId, string $token): bool
    {
        return preg_match('/^[A-Za-z0-9_-]{43}$/', $token) === 1 && hash_equals(self::testToken($automationId), $token);
    }

    private static function base64Url(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
