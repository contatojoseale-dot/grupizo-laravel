<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\TestCase;

/**
 * O cookie de sessão só trafega por HTTPS em produção, mesmo sem SESSION_SECURE_COOKIE (como no sistema original).
 */
final class SessionCookieSecurityTest extends TestCase
{
    /** @var array<string, string|false> */
    private array $saved = [];

    protected function tearDown(): void
    {
        foreach ($this->saved as $name => $value) {
            $this->setEnv($name, $value === false ? null : $value);
        }
        parent::tearDown();
    }

    public function testSecureByDefaultInProduction(): void
    {
        self::assertTrue($this->sessionConfig(['APP_ENV' => 'production', 'SESSION_SECURE_COOKIE' => null])['secure']);
    }

    public function testNotForcedOutsideProduction(): void
    {
        self::assertFalse($this->sessionConfig(['APP_ENV' => 'local', 'SESSION_SECURE_COOKIE' => null])['secure']);
    }

    public function testExplicitValueWins(): void
    {
        self::assertFalse($this->sessionConfig(['APP_ENV' => 'production', 'SESSION_SECURE_COOKIE' => 'false'])['secure']);
        self::assertTrue($this->sessionConfig(['APP_ENV' => 'local', 'SESSION_SECURE_COOKIE' => 'true'])['secure']);
    }

    /**
     * @param array<string, ?string> $variables
     * @return array<string, mixed>
     */
    private function sessionConfig(array $variables): array
    {
        foreach ($variables as $name => $value) {
            if (!array_key_exists($name, $this->saved)) {
                $this->saved[$name] = getenv($name);
            }
            $this->setEnv($name, $value);
        }

        /** @var array<string, mixed> $config */
        $config = require base_path('config/session.php');

        return $config;
    }

    private function setEnv(string $name, ?string $value): void
    {
        if ($value === null) {
            putenv($name);
            unset($_ENV[$name], $_SERVER[$name]);

            return;
        }
        putenv($name . '=' . $value);
        $_ENV[$name] = $value;
        $_SERVER[$name] = $value;
    }
}
