<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Domain\Clients\ClientContext;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class IntegrationsSettingsController extends Controller
{
    public function show(Request $request, ClientContext $clientContext): View
    {
        /** @var User $user */
        $user = $request->user();
        $activeClient = $clientContext->current((int) $user->id, $request);

        $googleConnectionsCount = 0;
        if ($activeClient !== null) {
            $googleConnectionsCount = DB::table('automation_google_connections')
                ->where('client_id', $activeClient['id'])
                ->count();
        }

        return view('settings.integrations', [
            'googleConnectionsCount' => $googleConnectionsCount,
        ]);
    }
}
