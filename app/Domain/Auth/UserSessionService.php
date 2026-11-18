<?php

declare(strict_types=1);

namespace App\Domain\Auth;

use App\Domain\Security\AppKeyResolver;
use App\Domain\Security\RequestFingerprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Persists web sessions in user_sessions using a keyed HMAC hash of the session ID
 * so the raw session cookie value is never stored in the database.
 */
final class UserSessionService
{
    private const ACTIVE_WINDOW_DAYS = 30;
    private const TOUCH_INTERVAL_SECONDS = 60;
    public const SESSION_TOKEN_KEY = '_grupizo_session_token';

    public function __construct(
        private readonly AppKeyResolver $keys,
        private readonly RequestFingerprint $fingerprint,
    ) {
    }

    public function registerCurrent(int $userId, ?Request $request = null): void
    {
        $resolved = $request ?? request();
        $sessionHash = $this->currentHash($resolved, true);
        if ($sessionHash === null) {
            return;
        }

        $now = gmdate('Y-m-d H:i:s');
        DB::table('user_sessions')->upsert(
            [[
                'user_id' => $userId,
                'session_hash' => $sessionHash,
                'user_agent' => $this->fingerprint->userAgent($resolved),
                'ip_hash' => $this->fingerprint->ipHash($resolved),
                'created_at' => $now,
                'last_seen_at' => $now,
                'revoked_at' => null,
            ]],
            ['session_hash'],
            ['user_id', 'user_agent', 'ip_hash', 'last_seen_at', 'revoked_at']
        );

        if ($resolved->hasSession()) {
            $resolved->session()->put('_session_touch_at', time());
        }
    }

    public function validateCurrent(int $userId, ?Request $request = null): bool
    {
        $resolved = $request ?? request();
        if (!$resolved->hasSession()) {
            return false;
        }

        $sessionHash = $this->currentHash($resolved, false);
        if ($sessionHash === null) {
            $this->registerCurrent($userId, $resolved);

            return true;
        }

        $session = DB::table('user_sessions')
            ->where('session_hash', $sessionHash)
            ->first(['user_id', 'revoked_at']);

        if ($session === null) {
            $this->registerCurrent($userId, $resolved);

            return true;
        }

        if ((int) $session->user_id !== $userId || $session->revoked_at !== null) {
            return false;
        }

        $lastTouch = (int) $resolved->session()->get('_session_touch_at', 0);
        if (time() - $lastTouch >= self::TOUCH_INTERVAL_SECONDS) {
            DB::table('user_sessions')
                ->where('session_hash', $sessionHash)
                ->whereNull('revoked_at')
                ->update(['last_seen_at' => gmdate('Y-m-d H:i:s')]);

            $resolved->session()->put('_session_touch_at', time());
        }

        return true;
    }

    /**
     * @return list<array{
     *     id: int,
     *     user_agent: string,
     *     created_at: string,
     *     last_seen_at: string,
     *     is_current: bool,
     *     device_label: string,
     *     device_mobile: bool
     * }>
     */
    public function activeForUser(int $userId, ?Request $request = null): array
    {
        $resolved = $request ?? request();
        $cutoff = gmdate('Y-m-d H:i:s', time() - self::ACTIVE_WINDOW_DAYS * 86400);
        $currentHash = $this->currentHash($resolved);

        $rows = DB::table('user_sessions')
            ->where('user_id', $userId)
            ->whereNull('revoked_at')
            ->where('last_seen_at', '>=', $cutoff)
            ->orderByDesc('last_seen_at')
            ->get(['id', 'session_hash', 'user_agent', 'created_at', 'last_seen_at']);

        $sessions = [];
        foreach ($rows as $row) {
            $userAgent = (string) ($row->user_agent ?? '');
            $device = self::describeDevice($userAgent);
            $sessions[] = [
                'id' => (int) $row->id,
                'user_agent' => $userAgent,
                'created_at' => (string) $row->created_at,
                'last_seen_at' => (string) $row->last_seen_at,
                'is_current' => is_string($currentHash) && hash_equals($currentHash, (string) $row->session_hash),
                'device_label' => $device['label'],
                'device_mobile' => $device['mobile'],
            ];
        }

        usort(
            $sessions,
            static fn (array $left, array $right): int => ((int) $right['is_current']) <=> ((int) $left['is_current'])
        );

        return $sessions;
    }

    /**
     * @return array{revoked: bool, current: bool}
     */
    public function revokeById(int $userId, int $sessionId, ?Request $request = null): array
    {
        $resolved = $request ?? request();
        $currentHash = $this->currentHash($resolved);

        $session = DB::table('user_sessions')
            ->where('id', $sessionId)
            ->where('user_id', $userId)
            ->first(['session_hash', 'revoked_at']);

        if ($session === null || $session->revoked_at !== null) {
            return ['revoked' => false, 'current' => false];
        }

        $updated = DB::table('user_sessions')
            ->where('id', $sessionId)
            ->where('user_id', $userId)
            ->whereNull('revoked_at')
            ->update(['revoked_at' => gmdate('Y-m-d H:i:s')]);

        return [
            'revoked' => $updated === 1,
            'current' => is_string($currentHash) && hash_equals($currentHash, (string) $session->session_hash),
        ];
    }

    public function revokeOthers(int $userId, ?Request $request = null): int
    {
        $resolved = $request ?? request();
        $currentHash = $this->currentHash($resolved);
        if ($currentHash === null) {
            return 0;
        }

        return DB::table('user_sessions')
            ->where('user_id', $userId)
            ->where('session_hash', '<>', $currentHash)
            ->whereNull('revoked_at')
            ->update(['revoked_at' => gmdate('Y-m-d H:i:s')]);
    }

    public function revokeCurrent(int $userId, ?Request $request = null): void
    {
        $resolved = $request ?? request();
        $currentHash = $this->currentHash($resolved);
        if ($currentHash === null) {
            return;
        }

        DB::table('user_sessions')
            ->where('user_id', $userId)
            ->where('session_hash', $currentHash)
            ->whereNull('revoked_at')
            ->update(['revoked_at' => gmdate('Y-m-d H:i:s')]);
    }

    /**
     * @return array{label: string, mobile: bool}
     */
    public static function describeDevice(string $userAgent): array
    {
        $browser = str_contains($userAgent, 'Edg/') ? 'Microsoft Edge'
            : (str_contains($userAgent, 'Chrome/') ? 'Google Chrome'
            : (str_contains($userAgent, 'Firefox/') ? 'Mozilla Firefox'
            : (str_contains($userAgent, 'Safari/') ? 'Safari' : __('settings.security.unknown_browser'))));

        $mobile = str_contains($userAgent, 'Android')
            || str_contains($userAgent, 'iPhone')
            || str_contains($userAgent, 'Mobile');

        $system = str_contains($userAgent, 'Windows') ? 'Windows'
            : (str_contains($userAgent, 'Android') ? 'Android'
            : (str_contains($userAgent, 'iPhone') || str_contains($userAgent, 'iPad') ? 'iOS'
            : (str_contains($userAgent, 'Macintosh') ? 'macOS'
            : (str_contains($userAgent, 'Linux') ? 'Linux' : __('settings.security.unknown_device')))));

        return [
            'label' => $browser . ' — ' . $system,
            'mobile' => $mobile,
        ];
    }

    public function currentHash(?Request $request = null, bool $createIfMissing = false): ?string
    {
        $resolved = $request ?? request();
        if (!$resolved->hasSession()) {
            return null;
        }

        $token = $resolved->session()->get(self::SESSION_TOKEN_KEY);
        if (!is_string($token) || strlen($token) < 32) {
            if (!$createIfMissing) {
                return null;
            }
            $token = bin2hex(random_bytes(32));
            $resolved->session()->put(self::SESSION_TOKEN_KEY, $token);
        }

        return hash_hmac('sha256', $token, $this->keys->appKey());
    }
}
