<?php

declare(strict_types=1);

final class Security
{
    private static ?string $nonce = null;
    private static ?string $requestId = null;

    public static function startSession(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }

        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.use_trans_sid', '0');
        ini_set('session.cookie_httponly', '1');

        $requestPath = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
        $adminRequest = defined('APP_ADMIN_REQUEST') || str_starts_with($requestPath, '/admin');
        // O backoffice usa outro cookie e outro namespace de sessão. Assim, uma
        // sessão válida do cliente nunca é reutilizada como sessão interna.
        session_name($adminRequest ? 'grupizo_admin_session' : 'grupizo_session');
        if (strtolower((string) (Config::get('SESSION_DRIVER', 'files') ?? 'files')) === 'redis') {
            RedisSessionHandler::registerConfigured();
        }
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => $adminRequest ? '/admin' : '/',
            'domain' => '',
            'secure' => Config::isProduction() || self::isHttpsRequest(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);

        session_start();

        if (!isset($_SESSION['_initiated'])) {
            session_regenerate_id(true);
            $_SESSION['_initiated'] = time();
        }
    }

    public static function sendHeaders(?string $formRedirectUri = null): void
    {
        self::$nonce = base64_encode(random_bytes(18));

        $formAction = "form-action 'self'";
        if ($formRedirectUri !== null) {
            $parts = parse_url($formRedirectUri);
            if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])
                || isset($parts['user']) || isset($parts['pass'])
                || !in_array(strtolower($parts['scheme']), ['https', 'http'], true)
                || preg_match('/^[a-z0-9.\-\[\]:]+$/iD', $parts['host']) !== 1) {
                throw new InvalidArgumentException('URI de retorno OAuth inválida para CSP.');
            }
            $scheme = strtolower($parts['scheme']);
            $host = strtolower($parts['host']);
            if ($scheme === 'http' && !in_array($host, ['localhost', '127.0.0.1', '[::1]'], true)) {
                throw new InvalidArgumentException('Retorno OAuth HTTP não local.');
            }
            $formAction .= ' ' . $scheme . '://' . $host . (isset($parts['port']) ? ':' . $parts['port'] : '');
        }

        header('Content-Type: text/html; charset=UTF-8');
        header('Cache-Control: no-store, max-age=0, must-revalidate');
        header('Pragma: no-cache');
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: DENY');
        header('Referrer-Policy: strict-origin-when-cross-origin');
        header('Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=(), usb=()');
        header('Cross-Origin-Opener-Policy: same-origin');
        header('Cross-Origin-Resource-Policy: same-origin');

        $csp = "default-src 'self'; "
            . "base-uri 'self'; object-src 'none'; " . $formAction . "; frame-ancestors 'none'; "
            . "script-src 'self' 'nonce-" . self::$nonce . "' https://challenges.cloudflare.com https://www.google.com https://www.gstatic.com; "
            . "style-src 'self' https://fonts.googleapis.com; "
            . "font-src 'self' https://fonts.gstatic.com; "
            // O navegador cria URLs blob: temporárias para prévias locais de
            // imagens e áudios antes do envio do formulário.
            . "img-src 'self' data: blob: https://*.whatsapp.net https://www.gstatic.com; media-src 'self' blob:; connect-src 'self' https://challenges.cloudflare.com https://www.google.com; "
            . "frame-src 'self' https://challenges.cloudflare.com https://www.google.com https://recaptcha.google.com";

        if (Config::isProduction()) {
            $csp .= '; upgrade-insecure-requests';
            header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
        }

        header('Content-Security-Policy: ' . $csp);
    }

    public static function nonce(): string
    {
        return self::$nonce ?? '';
    }

    public static function isHttpsRequest(): bool
    {
        $https = strtolower((string) ($_SERVER['HTTPS'] ?? ''));
        if ($https !== '' && $https !== 'off' && $https !== '0') {
            return true;
        }

        $forwardedProto = strtolower(trim(explode(',', (string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''))[0] ?? ''));
        return $forwardedProto === 'https';
    }

    public static function escape(mixed $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public static function csrfToken(string $form): string
    {
        $_SESSION['_csrf'] ??= [];
        $_SESSION['_csrf'][$form] ??= bin2hex(random_bytes(32));

        return $_SESSION['_csrf'][$form];
    }

    public static function validateCsrf(string $form, mixed $token): bool
    {
        $stored = $_SESSION['_csrf'][$form] ?? null;
        return is_string($stored) && is_string($token) && hash_equals($stored, $token);
    }

    public static function rotateCsrf(string $form): void
    {
        unset($_SESSION['_csrf'][$form]);
    }

    public static function flash(string $key, string $message): void
    {
        $_SESSION['_flash'][$key] = $message;
    }

    public static function consumeFlash(string $key): ?string
    {
        $message = $_SESSION['_flash'][$key] ?? null;
        unset($_SESSION['_flash'][$key]);

        return is_string($message) ? $message : null;
    }

    public static function normalizeEmail(mixed $email): string
    {
        $email = trim((string) $email);
        return function_exists('mb_strtolower') ? mb_strtolower($email, 'UTF-8') : strtolower($email);
    }

    public static function isValidEmail(string $email): bool
    {
        return strlen($email) <= 254 && filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
    }

    public static function normalizeDocument(mixed $document): string
    {
        return preg_replace('/\D+/', '', (string) $document) ?? '';
    }

    public static function normalizePhone(mixed $phone): string
    {
        return preg_replace('/\D+/', '', (string) $phone) ?? '';
    }

    public static function isValidPhone(string $phone): bool
    {
        return preg_match('/^[1-9]\d{9,14}$/', $phone) === 1;
    }

    public static function isValidCpf(string $cpf): bool
    {
        if (strlen($cpf) !== 11 || preg_match('/^(\d)\1{10}$/', $cpf)) {
            return false;
        }

        for ($position = 9; $position < 11; $position++) {
            $sum = 0;
            for ($index = 0; $index < $position; $index++) {
                $sum += (int) $cpf[$index] * (($position + 1) - $index);
            }
            $remainder = $sum % 11;
            $digit = $remainder < 2 ? 0 : 11 - $remainder;
            if ((int) $cpf[$position] !== $digit) {
                return false;
            }
        }

        return true;
    }

    public static function isValidCnpj(string $cnpj): bool
    {
        if (strlen($cnpj) !== 14 || preg_match('/^(\d)\1{13}$/', $cnpj)) {
            return false;
        }

        $firstWeights = [5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2];
        $secondWeights = [6, 5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2];
        foreach ([[$firstWeights, 12], [$secondWeights, 13]] as [$weights, $position]) {
            $sum = 0;
            foreach ($weights as $index => $weight) {
                $sum += (int) $cnpj[$index] * $weight;
            }
            $remainder = $sum % 11;
            $digit = $remainder < 2 ? 0 : 11 - $remainder;
            if ((int) $cnpj[$position] !== $digit) {
                return false;
            }
        }

        return true;
    }

    public static function stringLength(string $value): int
    {
        return function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen($value);
    }

    public static function requestIp(): string
    {
        $ip = $_SERVER['REMOTE_ADDR'] ?? '';
        return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '0.0.0.0';
    }

    public static function userAgentHash(): string
    {
        return hash_hmac('sha256', substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 500), Config::appKey());
    }

    public static function ipHash(): string
    {
        return hash_hmac('sha256', self::requestIp(), Config::appKey());
    }

    public static function requestId(): string
    {
        if (self::$requestId !== null) {
            return self::$requestId;
        }
        $incoming = trim((string) ($_SERVER['HTTP_X_REQUEST_ID'] ?? ''));
        self::$requestId = preg_match('/^[A-Za-z0-9._:-]{6,64}$/', $incoming) === 1
            ? $incoming
            : 'req_' . bin2hex(random_bytes(12));
        return self::$requestId;
    }

    public static function passwordError(string $password, string $email): ?string
    {
        if (strlen($password) < 8) {
            return __('auth.password.errors.minimum');
        }

        if (strlen($password) > 128) {
            return __('auth.password.errors.maximum');
        }

        $normalized = strtolower($password);
        $blocked = ['password', 'password123!', 'senha123456', '123456789012', 'qwertyuiop', 'admin123456'];
        $emailLocalPart = explode('@', $email)[0] ?? '';
        if (in_array($normalized, $blocked, true) || ($emailLocalPart !== '' && str_contains($normalized, $emailLocalPart))) {
            return __('auth.password.errors.guessable');
        }

        $characterGroups = 0;
        $characterGroups += preg_match('/[a-z]/u', $password) === 1 ? 1 : 0;
        $characterGroups += preg_match('/[A-Z]/u', $password) === 1 ? 1 : 0;
        $characterGroups += preg_match('/\d/u', $password) === 1 ? 1 : 0;
        $characterGroups += preg_match('/[^\p{L}\p{N}\s]/u', $password) === 1 ? 1 : 0;
        if ($characterGroups < 3) {
            return __('auth.password.errors.groups');
        }

        if (preg_match('/(0123|1234|2345|3456|4567|5678|6789|7890|abcd|qwer)/i', $password) === 1) {
            return __('auth.password.errors.sequence');
        }

        return null;
    }

    /** @return array{score: int, label: string} */
    public static function passwordStrength(string $password, string $email = ''): array
    {
        if ($password === '') {
            return ['score' => 0, 'label' => __('auth.password.empty')];
        }

        $score = 0;
        if (strlen($password) >= 8) {
            $score++;
        }
        if (strlen($password) >= 12) {
            $score++;
        }
        $groups = 0;
        $groups += preg_match('/[a-z]/u', $password) === 1 ? 1 : 0;
        $groups += preg_match('/[A-Z]/u', $password) === 1 ? 1 : 0;
        $groups += preg_match('/\d/u', $password) === 1 ? 1 : 0;
        $groups += preg_match('/[^\p{L}\p{N}\s]/u', $password) === 1 ? 1 : 0;
        $score += max(0, $groups - 1);
        if (self::passwordError($password, $email) !== null) {
            $score = min($score, 1);
        }
        $score = min(4, $score);

        return [
            'score' => $score,
            'label' => match ($score) {
                0, 1 => __('auth.password.weak'),
                2 => __('auth.password.fair'),
                3 => __('auth.password.good'),
                default => __('auth.password.strong'),
            },
        ];
    }

    public static function passwordHash(string $password): string
    {
        if (defined('PASSWORD_ARGON2ID')) {
            $hash = password_hash($password, PASSWORD_ARGON2ID, [
                'memory_cost' => 65536,
                'time_cost' => 3,
                'threads' => 1,
            ]);
        } else {
            $hash = password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]);
        }

        if (!is_string($hash)) {
            throw new RuntimeException('Não foi possível proteger a senha.');
        }

        return $hash;
    }

    public static function passwordNeedsRehash(string $hash): bool
    {
        if (defined('PASSWORD_ARGON2ID')) {
            return password_needs_rehash($hash, PASSWORD_ARGON2ID, [
                'memory_cost' => 65536,
                'time_cost' => 3,
                'threads' => 1,
            ]);
        }

        return password_needs_rehash($hash, PASSWORD_BCRYPT, ['cost' => 12]);
    }

    public static function redirect(string $path): never
    {
        header('Location: ' . $path, true, 303);
        exit;
    }
}
