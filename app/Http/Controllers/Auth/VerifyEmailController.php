<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Domain\Auth\UserAccountTokens;
use App\Domain\Security\AuditLogger;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

final class VerifyEmailController extends Controller
{
    public function verify(
        Request $request,
        UserAccountTokens $userTokens,
        AuditLogger $audit,
    ): RedirectResponse {
        $selector = (string) $request->query('selector', '');
        $token = (string) $request->query('token', '');

        try {
            $userId = $userTokens->confirmEmail($selector, $token);
            if ($userId !== null) {
                $audit->record('email_verified', $userId, [], $request);
                $request->session()->flash('success', __('auth.verify.success'));
            } else {
                $request->session()->flash('error', __('auth.verify.invalid_link'));
            }
        } catch (Throwable $exception) {
            Log::error('Email verification failed.', ['error' => $exception->getMessage()]);
            $request->session()->flash('error', __('auth.verify.failed'));
        }

        return redirect()->to(route('login'), 303);
    }
}
