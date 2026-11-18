<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\Clients\ClientContext;
use App\Domain\Clients\ClientOnboarding;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

final class DashboardController extends Controller
{
    public function index(Request $request, ClientContext $clientContext): View
    {
        $user = $request->user();
        $appName = (string) config('app.name', 'Grupizo');

        $displayName = $appName;
        $activeClient = null;
        if ($user instanceof User) {
            $candidate = $user->profile_type === 'pj'
                ? trim((string) ($user->company_name ?? ''))
                : trim((string) ($user->first_name ?? ''));
            $displayName = $candidate !== '' ? $candidate : $user->email;
            $activeClient = $clientContext->current((int) $user->id, $request);
        }

        $onboarding = $activeClient !== null
            ? ClientOnboarding::forClient($activeClient['id'])
            : ClientOnboarding::fromCounts(0, 0, 0);

        return view('dashboard', [
            'pageTitle' => __('dashboard.title'),
            'activePage' => 'Dashboard',
            'displayName' => $displayName,
            'onboarding' => $onboarding,
            'flashSuccess' => $request->session()->get('success'),
        ]);
    }
}
