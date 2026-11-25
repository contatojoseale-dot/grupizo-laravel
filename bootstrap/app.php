<?php

declare(strict_types=1);

use App\Http\Middleware\EnforceActiveSession;
use App\Http\Middleware\PreventRequestForgery;
use App\Http\Middleware\RequireFullClientAccess;
use App\Http\Middleware\RequireInstallationAdministrator;
use App\Http\Middleware\RequireOrganizationOwner;
use App\Http\Middleware\ResolvePreferences;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\UploadProgressRedirects;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery as FrameworkPreventRequestForgery;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__ . '/../routes/web.php',
        api: __DIR__ . '/../routes/api.php',
        commands: __DIR__ . '/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->redirectGuestsTo(fn (): string => route('login'));
        $middleware->redirectUsersTo(fn (): string => route('dashboard'));

        $middleware->encryptCookies(except: [
            'grupizo_device',
            'grupizo_2fa_trust',
        ]);

        $middleware->alias([
            'grupizo.auth' => EnforceActiveSession::class,
            'grupizo.owner' => RequireOrganizationOwner::class,
            'grupizo.full-access' => RequireFullClientAccess::class,
            'grupizo.admin' => RequireInstallationAdministrator::class,
        ]);

        $middleware->web(replace: [
            FrameworkPreventRequestForgery::class => PreventRequestForgery::class,
        ], append: [
            ResolvePreferences::class,
            SecurityHeaders::class,
            UploadProgressRedirects::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request): bool => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
