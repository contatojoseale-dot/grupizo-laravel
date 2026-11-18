<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Domain\Auth\AuthenticatedSessionService;
use App\Domain\Security\AuditLogger;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final class LogoutController extends Controller
{
    public function destroy(
        Request $request,
        AuthenticatedSessionService $authSession,
        AuditLogger $audit,
    ): RedirectResponse {
        $user = $request->user();
        $audit->record('logout', $user instanceof User ? (int) $user->id : null, [], $request);
        $authSession->logout($request);
        $request->session()->flash('success', __('auth.logout.success'));

        return redirect()->to(route('login'), 303);
    }
}
