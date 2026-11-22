<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Middleware\PreventRequestForgery;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use ReflectionMethod;
use Tests\TestCase;

/**
 * O CSRF do Laravel também lê o campo `csrf_token`, que os scripts copiados do original enviam.
 */
final class PreventRequestForgeryTest extends TestCase
{
    public function testTheWebGroupUsesTheGrupizoMiddleware(): void
    {
        self::assertContains(PreventRequestForgery::class, $this->app->make(Kernel::class)->getMiddlewareGroups()['web']);
    }

    public function testTokenIsReadFromTheLaravelFieldThenFromTheLegacyField(): void
    {
        self::assertSame('laravel', $this->token(Request::create('/', 'POST', ['_token' => 'laravel', 'csrf_token' => 'legado'])));
        self::assertSame('legado', $this->token(Request::create('/', 'POST', ['csrf_token' => 'legado'])));
        $json = Request::create('/', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], (string) json_encode(['csrf_token' => 'json']));
        self::assertSame('json', $this->token($json));
        self::assertNull($this->token(Request::create('/', 'POST', ['csrf_token' => ['lista']])));
    }

    private function token(Request $request): ?string
    {
        $method = new ReflectionMethod(PreventRequestForgery::class, 'getTokenFromRequest');

        $token = $method->invoke($this->app->make(PreventRequestForgery::class), $request);

        return is_string($token) ? $token : null;
    }
}
