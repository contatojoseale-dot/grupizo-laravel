<?php

declare(strict_types=1);

/**
 * Outbound HTTP calls that must not reveal this server's IP when the installation has external workers:
 * Google APIs, MCP client metadata (CIMD) and media given by URL. Returns null when there are no workers,
 * so the caller keeps its own direct call exactly as before.
 */
final class EgressHttp
{
    /**
     * @param array<string,string> $headers
     * @return array{status:int,content_type:string,body:string}|null
     */
    public static function request(string $method, string $url, array $headers, ?string $body, int $timeoutSeconds, int $maxBytes, int $maxRedirects = 0): ?array
    {
        if (!EgressGateway::shouldUseWorkers()) {
            return null;
        }
        $result = EgressGateway::run('http', [
            'method' => $method, 'url' => $url, 'headers' => $headers,
            'body_b64' => $body !== null && $method !== 'GET' ? base64_encode($body) : null,
            'max_response_bytes' => $maxBytes, 'max_redirects' => $maxRedirects,
        ], $timeoutSeconds);
        if (($result['blocked'] ?? null) !== null) {
            throw new RuntimeException((string) $result['blocked']);
        }
        $raw = base64_decode((string) ($result['body_b64'] ?? ''), true);
        $raw = is_string($raw) ? $raw : '';
        if (strlen($raw) > $maxBytes) {
            throw new RuntimeException('A resposta externa ultrapassou o limite permitido.');
        }
        return ['status' => (int) ($result['status'] ?? 0), 'content_type' => mb_substr((string) ($result['content_type'] ?? ''), 0, 120), 'body' => $raw];
    }

    /** Media types the WhatsApp connector accepts, by message type (mirrors the connector's list). */
    private const MEDIA_EXTENSIONS = [
        'image' => ['jpg', 'jpeg', 'png', 'webp'],
        'video' => ['mp4'],
        'audio' => ['mp3', 'ogg', 'm4a', 'wav'],
        'document' => ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'csv', 'txt', 'zip'],
    ];
    private const MAX_MEDIA_BYTES = 16 * 1024 * 1024;

    /**
     * With workers, media given by URL is downloaded by a worker and handed to the connector as a managed
     * file, so the connector never fetches the URL itself. The file name is derived from the URL, so a
     * retried send keeps the same parameters for the connector's idempotent operation.
     */
    public static function localizeMedia(?string $media, string $messageType): ?string
    {
        if ($media === null || preg_match('#^https://#i', trim($media)) !== 1 || !isset(self::MEDIA_EXTENSIONS[$messageType])) {
            return $media;
        }
        $url = trim($media);
        $extension = strtolower(pathinfo((string) parse_url($url, PHP_URL_PATH), PATHINFO_EXTENSION));
        if (!in_array($extension, self::MEDIA_EXTENSIONS[$messageType], true)) {
            return $media;
        } // the connector rejects it with its own message
        $response = self::request('GET', $url, ['Accept' => '*/*'], null, 30, self::MAX_MEDIA_BYTES);
        if ($response === null) {
            return $media;
        }
        if ($response['status'] < 200 || $response['status'] >= 300 || $response['body'] === '') {
            throw new RuntimeException('A mídia da URL não pôde ser carregada pelo worker externo.');
        }
        $directory = APP_ROOT . '/storage/campaign-message-uploads';
        if (!is_dir($directory) && !mkdir($directory, 0770, true) && !is_dir($directory)) {
            throw new RuntimeException('Não foi possível preparar o armazenamento da mídia.');
        }
        self::purgeOldMedia($directory);
        $destination = $directory . DIRECTORY_SEPARATOR . 'egress-' . hash('sha256', $url) . '.' . $extension;
        $temporary = $destination . '.' . bin2hex(random_bytes(6)) . '.tmp';
        if (file_put_contents($temporary, $response['body'], LOCK_EX) !== strlen($response['body']) || !rename($temporary, $destination)) {
            @unlink($temporary);
            throw new RuntimeException('Não foi possível salvar a mídia baixada pelo worker externo.');
        }
        @chmod($destination, 0660);
        return $destination;
    }

    /** Downloaded copies are only needed for the send that asked for them. */
    private static function purgeOldMedia(string $directory): void
    {
        if (random_int(1, 20) !== 1) {
            return;
        }
        foreach (glob($directory . DIRECTORY_SEPARATOR . 'egress-*') ?: [] as $file) {
            if (is_file($file) && filemtime($file) < time() - 86400) {
                @unlink($file);
            }
        }
    }
}
