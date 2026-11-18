<?php

declare(strict_types=1);

namespace App\Http\Controllers\Preferences;

use App\Domain\I18n\LocaleResolver;
use App\Http\Controllers\Controller;
use App\Http\Requests\Preferences\UpdateLocaleRequest;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Cookie;

final class LocaleController extends Controller
{
    public function update(UpdateLocaleRequest $request): JsonResponse
    {
        $locale = $request->validatedLocale();
        $user = $request->user();

        if ($user instanceof User) {
            $user->forceFill(['locale' => $locale])->save();
        }

        $request->session()->put('locale', $locale);
        App::setLocale(LocaleResolver::toAppLocale($locale));

        $secure = config('app.env') === 'production' || $request->isSecure();
        Cookie::queue(cookie('grupizo_locale', $locale, 60 * 24 * 365, '/', null, $secure, true, false, 'lax'));

        return response()->json([
            'ok' => true,
            'locale' => $locale,
        ]);
    }
}
