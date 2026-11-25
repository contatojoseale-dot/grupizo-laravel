<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Formulários com arquivo são enviados por XHR para o painel mostrar o progresso real do upload
 * (public/assets/js/feedback.js). O XHR seguiria o redirecionamento sozinho e consumiria a mensagem da sessão antes
 * de a página abrir; por isso, nesses envios, o redirecionamento vira um JSON com o destino e o navegador faz a
 * navegação. A validação, as mensagens e os erros continuam vindo da sessão, como num envio comum.
 */
final class UploadProgressRedirects
{
    public const HEADER = 'X-Grupizo-Upload';

    /**
     * @param Closure(Request): Response $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if ($request->headers->get(self::HEADER) !== '1' || !$response instanceof RedirectResponse) {
            return $response;
        }

        $json = new JsonResponse(['redirect' => $response->getTargetUrl()], Response::HTTP_OK, [
            'Cache-Control' => 'no-store',
        ]);
        foreach ($response->headers->getCookies() as $cookie) {
            $json->headers->setCookie($cookie);
        }

        return $json;
    }
}
