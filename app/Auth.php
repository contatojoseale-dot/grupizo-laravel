<?php

declare(strict_types=1);

final class Auth
{
    public static function guestOnly(): void
    {
        if (self::check()) {
            Security::redirect('/dashboard.php');
        }
    }

    public static function check(): bool
    {
        $userId = $_SESSION['auth']['id'] ?? null;
        $fingerprint = $_SESSION['auth']['fingerprint'] ?? null;
        if (!is_int($userId) || !is_string($fingerprint)) {
            return false;
        }

        if (!hash_equals($fingerprint, Security::userAgentHash())) {
            self::logout();
            return false;
        }

        return true;
    }

    /** @return array<string, mixed> */
    public static function requireUser(): array
    {
        if (!self::check()) {
            Security::flash('error', __('auth.session.login_required'));
            Security::redirect('/login.php');
        }

        $user = UserRepository::findById((int) $_SESSION['auth']['id']);
        if (!$user || $user['email_verified_at'] === null || (int) $user['session_version'] !== (int) $_SESSION['auth']['session_version']) {
            self::logout();
            Security::flash('error', __('auth.session.ended'));
            Security::redirect('/login.php');
        }

        if (!UserSessionRepository::validateCurrent((int) $user['id'])) {
            self::logout();
            Security::flash('error', __('auth.session.disconnected'));
            Security::redirect('/login.php');
        }

        $membership = AccountRepository::ensureForUser($user);
        if (($membership['status'] ?? null) !== 'active') {
            self::logout();
            Security::flash('error', ($membership['status'] ?? null) === 'disabled'
                ? __('auth.session.disabled')
                : __('auth.session.invite_required'));
            Security::redirect('/login.php');
        }

        $user['organization_id'] = (int) $membership['organization_id'];
        $user['account_member_id'] = (int) $membership['id'];
        $user['account_owner_id'] = (int) $membership['owner_user_id'];
        $user['account_role'] = (string) $membership['role'];
        $user['all_clients'] = (bool) $membership['all_clients'];
        $user['organization_name'] = (string) $membership['organization_name'];
        // Effective capabilities belong to the independent installation, not billing.
        // Never rewrite historical/commercial users.plan_code during authentication.
        $user['plan_code'] = InstallationPolicy::CODE;

        Translation::setLocale(LocaleResolver::resolve($user, null));

        return $user;
    }

    /** @param array<string, mixed> $user */
    public static function login(array $user): void
    {
        session_regenerate_id(true);
        $_SESSION['auth'] = [
            'id' => (int) $user['id'],
            'session_version' => (int) $user['session_version'],
            'fingerprint' => Security::userAgentHash(),
            'authenticated_at' => time(),
        ];
        UserSessionRepository::registerCurrent((int) $user['id']);
        Translation::setLocale(LocaleResolver::resolve($user, null));
    }

    public static function logout(): void
    {
        $userId = $_SESSION['auth']['id'] ?? null;
        if (is_int($userId)) {
            try {
                UserSessionRepository::revokeCurrent($userId);
            } catch (Throwable $exception) {
                error_log('Falha ao revogar sessão no logout: ' . $exception->getMessage());
            }
        }
        unset($_SESSION['auth']);
        session_regenerate_id(true);
    }
}
