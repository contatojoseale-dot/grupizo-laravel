<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Domain\Accounts\AccountService;
use App\Domain\Auth\AuthenticatedSessionService;
use App\Domain\Auth\UserSessionService;
use App\Domain\I18n\LocaleResolver;
use App\Domain\Security\RequestFingerprint;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\View;
use Symfony\Component\HttpFoundation\Response;

final class EnforceActiveSession
{
    public function __construct(
        private readonly AuthenticatedSessionService $authSessions,
        private readonly UserSessionService $userSessions,
        private readonly AccountService $accounts,
        private readonly RequestFingerprint $fingerprint,
    ) {
    }

    /**
     * @param Closure(Request): Response $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (!$user instanceof User) {
            return $this->deny($request, __('auth.session.login_required'));
        }

        $freshUser = User::query()->find($user->id);
        if (!$freshUser instanceof User || $freshUser->email_verified_at === null) {
            $this->authSessions->logout($request);

            return $this->deny($request, __('auth.session.ended'));
        }

        $meta = $request->session()->get(AuthenticatedSessionService::SESSION_META_KEY);
        $currentFingerprint = $this->fingerprint->userAgentHash($request);
        if (is_array($meta)) {
            $storedFingerprint = is_string($meta['fingerprint'] ?? null) ? $meta['fingerprint'] : '';
            if (!hash_equals($storedFingerprint, $currentFingerprint)) {
                $this->authSessions->logout($request);

                return $this->deny($request, __('auth.session.login_required'));
            }

            if ((int) ($meta['session_version'] ?? -1) !== (int) $freshUser->session_version) {
                $this->authSessions->logout($request);

                return $this->deny($request, __('auth.session.ended'));
            }
        } else {
            $request->session()->put(AuthenticatedSessionService::SESSION_META_KEY, [
                'session_version' => (int) $freshUser->session_version,
                'fingerprint' => $currentFingerprint,
                'authenticated_at' => time(),
            ]);
        }

        if (!$this->userSessions->validateCurrent((int) $freshUser->id, $request)) {
            $this->authSessions->logout($request);

            return $this->deny($request, __('auth.session.disconnected'));
        }

        $context = $this->accounts->ensureForUser($freshUser);
        if (!$context->isActive()) {
            $this->authSessions->logout($request);

            return $this->deny(
                $request,
                $context->status === 'disabled'
                    ? __('auth.session.disabled')
                    : __('auth.session.invite_required')
            );
        }

        Auth::setUser($freshUser);
        $uiLocale = LocaleResolver::resolve(['locale' => $freshUser->locale], null);
        App::setLocale(LocaleResolver::toAppLocale($uiLocale));
        View::share('uiLocale', $uiLocale);
        View::share('accountContext', $context);
        $request->attributes->set('ui_locale', $uiLocale);
        $request->attributes->set('account_context', $context);

        return $next($request);
    }

    private function deny(Request $request, string $message): Response
    {
        if ($request->expectsJson()) {
            return response()->json(['message' => 'Unauthenticated.', 'error' => $message], 401);
        }

        if ($request->hasSession()) {
            $request->session()->flash('error', $message);
        }

        return redirect()->route('login');
    }
}
