<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\View;
use Symfony\Component\HttpFoundation\Response;

final class SecurityHeaders
{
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
            $csp = "default-src 'self'; "
                . "base-uri 'self'; object-src 'none'; form-action 'self'; frame-ancestors 'none'; "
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
}
