<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Illuminate\Support\Facades\View;
use Symfony\Component\HttpFoundation\Response;

final class SecurityHeaders
{
    private const FORM_ACTION_ATTRIBUTE = 'csp_form_action_origin';

    /**
     * @param Closure(Request): Response $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $nonce = bin2hex(random_bytes(16));
        $request->attributes->set('csp_nonce', $nonce);
        View::share('cspNonce', $nonce);

        $response = $next($request);

        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Frame-Options', 'DENY');
        if (!$response->headers->has('Referrer-Policy')) {
            $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        }
        $response->headers->set('Permissions-Policy', 'camera=(), microphone=(self), geolocation=(), payment=()');
        $response->headers->set('Cross-Origin-Opener-Policy', 'same-origin');
        $response->headers->set('Cross-Origin-Resource-Policy', 'same-origin');

        if (!$response->headers->has('Content-Security-Policy')) {
            $formAction = "form-action 'self'" . $this->extraFormAction($request);
            $csp = "default-src 'self'; "
                . "base-uri 'self'; object-src 'none'; " . $formAction . "; frame-ancestors 'none'; "
                . "script-src 'self' 'nonce-{$nonce}' https://challenges.cloudflare.com https://www.google.com https://www.gstatic.com; "
                . "style-src 'self' https://fonts.googleapis.com; "
                . "font-src 'self' https://fonts.gstatic.com; "
                . "img-src 'self' data: blob: https://*.whatsapp.net https://www.gstatic.com; "
                . "media-src 'self' blob:; "
                . "connect-src 'self' https://challenges.cloudflare.com https://www.google.com; "
                . "frame-src 'self' https://challenges.cloudflare.com https://www.google.com https://recaptcha.google.com";

            if (config('app.env') === 'production') {
                $csp .= '; upgrade-insecure-requests';
                $response->headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
            }

            $response->headers->set('Content-Security-Policy', $csp);
        }

        return $response;
    }

    /**
     * Libera um destino de formulário além do próprio painel. Usado só pelo consentimento OAuth do MCP: depois de
     * aprovar, o navegador é levado ao redirect_uri do cliente, e o Chrome aplica form-action também ao redirecionamento.
     *
     * @throws InvalidArgumentException quando a URI não é https (ou http local) com host válido
     */
    public static function allowFormRedirect(Request $request, string $uri): void
    {
        $parts = parse_url($uri);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host']) || isset($parts['user']) || isset($parts['pass'])
            || !in_array(strtolower($parts['scheme']), ['https', 'http'], true)
            || preg_match('/^[a-z0-9.\-\[\]:]+$/iD', $parts['host']) !== 1) {
            throw new InvalidArgumentException('URI de retorno OAuth inválida para CSP.');
        }
        $scheme = strtolower($parts['scheme']);
        $host = strtolower($parts['host']);
        if ($scheme === 'http' && !in_array($host, ['localhost', '127.0.0.1', '[::1]'], true)) {
            throw new InvalidArgumentException('Retorno OAuth HTTP não local.');
        }
        $request->attributes->set(self::FORM_ACTION_ATTRIBUTE, $scheme . '://' . $host . (isset($parts['port']) ? ':' . $parts['port'] : ''));
    }

    private function extraFormAction(Request $request): string
    {
        $origin = $request->attributes->get(self::FORM_ACTION_ATTRIBUTE);

        return is_string($origin) && $origin !== '' ? ' ' . $origin : '';
    }
}
