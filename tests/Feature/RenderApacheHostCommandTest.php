<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

final class RenderApacheHostCommandTest extends TestCase
{
    public function testCommandRendersSafeApacheDirectivesFromConfiguredUrls(): void
    {
        config()->set('app.url', 'https://painel.grupizo.test');
        config()->set('grupizo.whatsapp.connector_url', 'http://whatsapp:3333');

        $exitCode = Artisan::call('grupizo:render-apache-host');
        $output = Artisan::output();

        self::assertSame(0, $exitCode);
        self::assertStringContainsString('Define GRUPIZO_APP_HOST_REGEX "painel\\.grupizo\\.test"', $output);
        self::assertStringContainsString('Define GRUPIZO_CONNECTOR_TUNNEL "ws://whatsapp:3333/worker/tunnel"', $output);
    }

    public function testCommandFailsWhenAppUrlContainsUnsafeHost(): void
    {
        config()->set('app.url', 'https://bad_host!.test');

        $exitCode = Artisan::call('grupizo:render-apache-host');

        self::assertSame(1, $exitCode);
    }
}
