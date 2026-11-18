<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Domain\I18n\LocaleResolver;
use App\Domain\Preferences\ThemeResolver;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\View;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class ResolvePreferences
{
    /**
     * @param Closure(Request): Response $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $userData = $user instanceof User ? ['locale' => $user->locale] : null;
        $explicitLocale = $request->cookie('grupizo_locale')
            ?? ($request->hasSession() ? $request->session()->get('locale') : null);

        $uiLocale = LocaleResolver::resolve(
            $userData,
            $explicitLocale,
            (string) $request->header('Accept-Language', '')
        );

        App::setLocale(LocaleResolver::toAppLocale($uiLocale));

        $rawTheme = $request->cookie('grupizo_theme')
            ?? ($request->hasSession() ? $request->session()->get('appearance_theme') : null);

        if ($user instanceof User) {
            try {
                $storedTheme = DB::table('user_settings')
                    ->where('user_id', $user->id)
                    ->value('appearance_theme');
                if (is_string($storedTheme)) {
                    $rawTheme = $storedTheme;
                }
            } catch (Throwable) {
                // Keep cookie/session theme fallback available before database setup completes.
            }
        }

        $appearanceTheme = ThemeResolver::normalize($rawTheme);

        $request->attributes->set('ui_locale', $uiLocale);
        $request->attributes->set('appearance_theme', $appearanceTheme);

        View::share('uiLocale', $uiLocale);
        View::share('appearanceTheme', $appearanceTheme);

        return $next($request);
    }
}
