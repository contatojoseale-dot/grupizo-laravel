<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Middleware\SecurityHeaders;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * O consentimento OAuth do MCP libera a origem do redirect_uri do cliente no form-action do CSP, como o original.
 */
final class SecurityHeadersFormActionTest extends TestCase
{
    public function testAllowedRedirectOriginIsAddedToFormAction(): void
    {
        $request = Request::create('/oauth/authorize.php');
        SecurityHeaders::allowFormRedirect($request, 'https://Cliente.example:8443/callback?x=1');

        $csp = (string) (new SecurityHeaders())->handle($request, static fn (): Response => new Response('ok'))->headers->get('Content-Security-Policy');
        self::assertStringContainsString("form-action 'self' https://cliente.example:8443;", $csp);
    }

    public function testPagesWithoutAnAllowedRedirectKeepOnlySelf(): void
    {
        $csp = (string) (new SecurityHeaders())->handle(Request::create('/'), static fn (): Response => new Response('ok'))->headers->get('Content-Security-Policy');
        self::assertStringContainsString("form-action 'self';", $csp);
    }

    public function testInsecureOrMalformedRedirectsAreRefused(): void
    {
        $refused = [];
        foreach (['http://cliente.example/cb', 'https://user:pass@cliente.example/cb', 'javascript:alert(1)', 'https://cli ente.example/'] as $uri) {
            try {
                SecurityHeaders::allowFormRedirect(Request::create('/'), $uri);
            } catch (InvalidArgumentException) {
                $refused[] = $uri;
            }
        }
        self::assertCount(4, $refused);
        $request = Request::create('/');
        SecurityHeaders::allowFormRedirect($request, 'http://127.0.0.1:33418/callback');
        self::assertSame('http://127.0.0.1:33418', $request->attributes->get('csp_form_action_origin'));
    }
}
