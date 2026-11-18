<?php

declare(strict_types=1);

namespace App\Domain\Workers;

use RuntimeException;

/**
 * Outbound HTTP calls that must not reveal this server's IP when external workers are active:
 * Google APIs, MCP client metadata (CIMD), and media given by URL. Returns null when direct
 * calls are active so callers keep their direct HTTP path unchanged.
 */
final class EgressHttp
{
    /**
     * Media extensions accepted by the WhatsApp connector per message type.
     *
     * @var array<string, list<string>>
     */
    private const MEDIA_EXTENSIONS = [
        'image' => ['jpg', 'jpeg', 'png', 'webp'],
        'video' => ['mp4'],
        'audio' => ['mp3', 'ogg', 'm4a', 'wav'],
        'document' => ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'csv', 'txt', 'zip'],
    ];

    private const MAX_MEDIA_BYTES = 16 * 1024 * 1024;

    public function __construct(
        private readonly EgressGateway $gateway,
        private readonly ?string $storageDirectory = null,
        private readonly int $purgeProbabilityDenominator = 20,
    ) {
    }

    /**
     * @param array<string, string> $headers
     * @return array{status: int, content_type: string, body: string}|null
     */
    public function request(
        string $method,
        string $url,
        array $headers,
        ?string $body,
        int $timeoutSeconds,
        int $maxBytes,
        int $maxRedirects = 0,
    ): ?array {
        if (!$this->gateway->shouldUseWorkers()) {
            return null;
        }

        $result = $this->gateway->run('http', [
            'method' => $method,
            'url' => $url,
            'headers' => $headers,
            'body_b64' => $body !== null && $method !== 'GET' ? base64_encode($body) : null,
            'max_response_bytes' => $maxBytes,
            'max_redirects' => $maxRedirects,
        ], $timeoutSeconds);

        if (($result['blocked'] ?? null) !== null) {
            throw new RuntimeException((string) $result['blocked']);
        }

        $decoded = base64_decode((string) ($result['body_b64'] ?? ''), true);
        $raw = is_string($decoded) ? $decoded : '';
        if (strlen($raw) > $maxBytes) {
            throw new RuntimeException('A resposta externa ultrapassou o limite permitido.');
        }

        return [
            'status' => (int) ($result['status'] ?? 0),
            'content_type' => mb_substr((string) ($result['content_type'] ?? ''), 0, 120),
            'body' => $raw,
        ];
    }

    /**
     * With workers enabled, HTTPS media URLs are fetched by a worker and stored locally under a
     * deterministic SHA-256 filename so retried sends remain idempotent on the connector.
     */
    public function localizeMedia(?string $media, string $messageType): ?string
    {
        if ($media === null || preg_match('#^https://#i', trim($media)) !== 1 || !isset(self::MEDIA_EXTENSIONS[$messageType])) {
            return $media;
        }

        $url = trim($media);
        $extension = strtolower(pathinfo((string) parse_url($url, PHP_URL_PATH), PATHINFO_EXTENSION));
        if (!in_array($extension, self::MEDIA_EXTENSIONS[$messageType], true)) {
            return $media;
        }

        $response = $this->request('GET', $url, ['Accept' => '*/*'], null, 30, self::MAX_MEDIA_BYTES);
        if ($response === null) {
            return $media;
        }
        if ($response['status'] < 200 || $response['status'] >= 300 || $response['body'] === '') {
            throw new RuntimeException('A mídia da URL não pôde ser carregada pelo worker externo.');
        }

        $directory = $this->storageDirectory ?? storage_path('campaign-message-uploads');
        if (!is_dir($directory) && !mkdir($directory, 0770, true) && !is_dir($directory)) {
            throw new RuntimeException('Não foi possível preparar o armazenamento da mídia.');
        }

        $this->purgeOldMedia($directory);

        $destination = $directory . DIRECTORY_SEPARATOR . 'egress-' . hash('sha256', $url) . '.' . $extension;
        $temporary = $destination . '.' . bin2hex(random_bytes(6)) . '.tmp';
        if (file_put_contents($temporary, $response['body'], LOCK_EX) !== strlen($response['body']) || !rename($temporary, $destination)) {
            @unlink($temporary);
            throw new RuntimeException('Não foi possível salvar a mídia baixada pelo worker externo.');
        }
        @chmod($destination, 0660);

        return $destination;
    }

    private function purgeOldMedia(string $directory): void
    {
        $denominator = max(1, $this->purgeProbabilityDenominator);
        if ($denominator > 1 && random_int(1, $denominator) !== 1) {
            return;
        }

        foreach (glob($directory . DIRECTORY_SEPARATOR . 'egress-*') ?: [] as $file) {
            if (is_file($file) && (int) filemtime($file) < time() - 86400) {
                @unlink($file);
            }
        }
    }
}
