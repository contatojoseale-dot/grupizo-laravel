<?php

declare(strict_types=1);

namespace App\Domain\Automations;

use App\Support\LegacyConfig;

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

    public function token(int $automationId): string
    {
        return $this->base64Url(hash_hmac('sha256', 'automation-webhook|' . $automationId, LegacyConfig::appKey(), true));
    }

    public function url(int $automationId): string
    {
        return $this->productionUrl($automationId);
    }

    public function productionUrl(int $automationId): string
    {
        return LegacyConfig::appUrl() . '/api/automation-webhook.php?automation=' . $automationId . '&token=' . rawurlencode($this->token($automationId));
    }

    public function testToken(int $automationId): string
    {
        return $this->base64Url(hash_hmac('sha256', 'automation-webhook-test|' . $automationId, LegacyConfig::appKey(), true));
    }

    public function testUrl(int $automationId): string
    {
        return LegacyConfig::appUrl() . '/api/automation-webhook.php?mode=test&automation=' . $automationId . '&token=' . rawurlencode($this->testToken($automationId));
    }

    public function verify(int $automationId, string $token): bool
    {
        return preg_match('/^[A-Za-z0-9_-]{43}$/', $token) === 1 && hash_equals($this->token($automationId), $token);
    }

    public function verifyTest(int $automationId, string $token): bool
    {
        return preg_match('/^[A-Za-z0-9_-]{43}$/', $token) === 1 && hash_equals($this->testToken($automationId), $token);
    }

    private function base64Url(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
