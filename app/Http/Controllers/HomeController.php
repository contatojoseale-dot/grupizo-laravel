<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

final class HomeController extends Controller
{
    public function index(Request $request): View
    {
        $user = $request->user();
        $appName = (string) config('app.name', 'Grupizo');

        $displayName = $appName;
        if ($user instanceof User) {
            $candidate = $user->profile_type === 'pj'
                ? trim((string) ($user->company_name ?? ''))
                : trim((string) ($user->first_name ?? ''));
            $displayName = $candidate !== '' ? $candidate : $user->email;
        }

        return view('welcome', [
            'pageTitle' => __('dashboard.title'),
            'activePage' => 'Dashboard',
            'displayName' => $displayName,
        ]);
    }
}
