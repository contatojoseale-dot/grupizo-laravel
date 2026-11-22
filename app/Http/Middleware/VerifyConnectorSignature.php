<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Callbacks do conector do WhatsApp: o corpo precisa vir assinado com HMAC-SHA256 no cabeçalho X-Grupizo-Signature,
 * com o token de callback (ou, sem ele, o token da API). Corpo vazio ou acima do limite da rota é recusado, como no
 * original, que só lia até esse tamanho.
 */
final class VerifyConnectorSignature
{
    public function handle(Request $request, Closure $next, string $maxBytes): Response
    {
        $body = $request->getContent();
        $token = (string) (config('grupizo.whatsapp.callback_token') ?: config('grupizo.whatsapp.api_token'));
        $signature = strtolower((string) $request->header('X-Grupizo-Signature', ''));
        if (
            $body === '' || strlen($body) >= (int) $maxBytes || $token === ''
            || preg_match('/^[a-f0-9]{64}$/D', $signature) !== 1
            || !hash_equals(hash_hmac('sha256', $body, $token), $signature)
        ) {
            return new JsonResponse(['error' => 'forbidden'], 403);
        }

        return $next($request);
    }
}
