<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Illuminate\Foundation\Http\Middleware\PreventRequestForgery as FrameworkPreventRequestForgery;
use Illuminate\Http\Request;

/**
 * Proteção CSRF do Laravel, aceitando também o campo `csrf_token`. Os scripts da tela de campanha, copiados sem
 * mudança do sistema original, enviam o token com esse nome (em formulários e no corpo JSON) e o atualizam com o
 * `csrf_token` que as respostas devolvem. A comparação continua sendo a do Laravel, contra o token da sessão.
 */
final class PreventRequestForgery extends FrameworkPreventRequestForgery
{
    /**
     * @param Request $request
     */
    protected function getTokenFromRequest($request): ?string
    {
        $token = parent::getTokenFromRequest($request);
        if (is_string($token) && $token !== '') {
            return $token;
        }
        $legacyToken = $request->input('csrf_token');

        return is_string($legacyToken) ? $legacyToken : null;
    }
}
