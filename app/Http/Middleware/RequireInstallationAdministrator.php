<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Domain\Accounts\InstallationAdministration;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class RequireInstallationAdministrator
{
    public function __construct(
        private readonly InstallationAdministration $administration,
    ) {
    }

    /**
     * @param Closure(Request): Response $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (!$user instanceof User || !$this->administration->isAdministrator((int) $user->id)) {
            if ($request->expectsJson()) {
                return response()->json(['message' => __('public.forbidden.title')], 403);
            }

            return response()->view('errors.403', [], 403);
        }

        return $next($request);
    }
}
