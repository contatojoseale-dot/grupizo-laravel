<?php

declare(strict_types=1);

/** Shared HTTP plumbing for /api/worker/* (JSON in/out, POST only, bearer token). */
final class ExternalWorkerApi
{
    /** Must match VERSION in public/worker/grupizo-worker.py: workers on another version restart to update. */
    public const LATEST_WORKER_VERSION = 'grupizo-worker/1.2';

    /** @return array<string,mixed> */
    public static function input(): array
    {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        header('X-Grupizo-Worker-Latest: ' . self::LATEST_WORKER_VERSION);
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            self::respond(405, ['error' => 'method_not_allowed']);
        }
        $raw = file_get_contents('php://input', false, null, 0, 2_000_000);
        $data = is_string($raw) && $raw !== '' ? json_decode($raw, true) : [];
        if (!is_array($data)) {
            self::respond(400, ['error' => 'invalid_json']);
        }
        return $data;
    }

    /**
     * Calls from the WhatsApp connector, signed with its callback token (same HMAC as its other callbacks).
     * @return array<string,mixed>
     */
    public static function internalInput(): array
    {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            self::respond(405, ['error' => 'method_not_allowed']);
        }
        $token = (string) (Config::get('WHATSAPP_CONNECTOR_CALLBACK_TOKEN', '') ?: Config::get('WHATSAPP_CONNECTOR_API_TOKEN', ''));
        $signature = (string) ($_SERVER['HTTP_X_GRUPIZO_SIGNATURE'] ?? '');
        $raw = file_get_contents('php://input', false, null, 0, 65_536);
        if (!is_string($raw) || $raw === '' || $token === '' || preg_match('/^[a-f0-9]{64}$/i', $signature) !== 1
            || !hash_equals(hash_hmac('sha256', $raw, $token), $signature)) {
            self::respond(403, ['error' => 'forbidden']);
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            self::respond(400, ['error' => 'invalid_json']);
        }
        return $data;
    }

    /** @return array<string,mixed> */
    public static function requireWorker(string $version = ''): array
    {
        $worker = ExternalWorkerRepository::authenticate(self::authorization(), $version);
        if ($worker === null) {
            self::respond(401, ['error' => 'invalid_token']);
        }
        return $worker;
    }

    /** mod_php does not expose a Bearer Authorization header in $_SERVER; read the request headers. */
    public static function authorization(): ?string
    {
        $header = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? null;
        if (!is_string($header) && function_exists('getallheaders')) {
            foreach (getallheaders() as $name => $value) {
                if (strcasecmp((string) $name, 'Authorization') === 0) {
                    $header = (string) $value;
                    break;
                }
            }
        }
        return is_string($header) ? $header : null;
    }

    /** @param array<string,mixed> $body */
    public static function respond(int $status, array $body = []): never
    {
        http_response_code($status);
        if ($status !== 204) {
            echo json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        }
        exit;
    }
}
