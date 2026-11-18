<?php

declare(strict_types=1);

namespace App\Http\Controllers\Preferences;

use App\Http\Controllers\Controller;
use App\Http\Requests\Preferences\UpdateThemeRequest;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;

final class ThemeController extends Controller
{
    public function update(UpdateThemeRequest $request): JsonResponse
    {
        $theme = $request->validatedTheme();
        $user = $request->user();

        if ($user instanceof User) {
            DB::table('user_settings')->upsert(
                [
                    [
                        'user_id' => $user->id,
                        'appearance_theme' => $theme,
                        'language' => $user->locale,
                        'timezone' => 'America/Sao_Paulo',
                        'created_at' => now(),
                        'updated_at' => now(),
                    ],
                ],
                ['user_id'],
                ['appearance_theme', 'updated_at']
            );
        }

        $request->session()->put('appearance_theme', $theme);

        $secure = config('app.env') === 'production' || $request->isSecure();
        Cookie::queue(cookie('grupizo_theme', $theme, 60 * 24 * 365, '/', null, $secure, true, false, 'lax'));

        return response()->json([
            'ok' => true,
            'theme' => $theme,
        ]);
    }
}
