<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Domain\Accounts\AccountContext;
use App\Domain\Accounts\AccountService;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Áreas que valem para todos os clientes da empresa (como a Lista de Bloqueio): só o dono ou membros com acesso a todos
 * os clientes entram. Os demais recebem 403, como no sistema original (AccountRepository::requireFullClientAccess).
 */
final class RequireFullClientAccess
{
    public function __construct(
        private readonly AccountService $accounts,
    ) {
    }

    /**
     * @param Closure(Request): Response $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $context = $request->attributes->get('account_context');
        if (!$context instanceof AccountContext) {
            $user = $request->user();
            if (!$user instanceof User) {
                abort(403);
            }
            $context = $this->accounts->ensureForUser($user);
            $request->attributes->set('account_context', $context);
        }

        if (!$context->hasFullClientAccess()) {
            if ($request->expectsJson()) {
                return response()->json(['message' => __('public.forbidden.title')], 403);
            }

            return response()->view('errors.403', [], 403);
        }

        return $next($request);
    }
}
