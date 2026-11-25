<?php

declare(strict_types=1);

namespace App\Domain\Mcp;

use DomainException;
use InvalidArgumentException;
use Throwable;

/** Uploads only private images; no send, schedule or external action occurs. */
final class McpContentAssetTools
{
    public function __construct(private McpTokenContext $context)
    {
    }

    /** @return array<string,mixed> */
    public function imageUploadForMcp(int $clientId, string $purpose, string $filename, string $imageBase64, string $idempotencyKey): array
    {
        try {
            return $this->imageUpload($clientId, $purpose, $filename, $imageBase64, $idempotencyKey);
        } catch (DomainException|InvalidArgumentException $error) {
            throw new \Mcp\Exception\ToolCallException($error->getMessage(), previous: $error);
        }
    }

    /** @return array<string,mixed> */
    public function audioUploadForMcp(int $clientId, string $filename, string $audioBase64, string $idempotencyKey): array
    {
        try {
            return $this->audioUpload($clientId, $filename, $audioBase64, $idempotencyKey);
        } catch (DomainException|InvalidArgumentException $error) {
            throw new \Mcp\Exception\ToolCallException($error->getMessage(), previous: $error);
        }
    }

    /** @return array{client_id:int,asset_id:int,asset_sha256:string,mime_type:string,byte_size:int} */
    public function imageUpload(int $clientId, string $purpose, string $filename, string $imageBase64, string $idempotencyKey): array
    {
        $scope = $this->uploadScope($clientId);
        if ($imageBase64 === '' || strlen($imageBase64) > 7_000_000
            || preg_match('/^[A-Za-z0-9+\/=]+$/D', $imageBase64) !== 1) {
            throw new InvalidArgumentException('Imagem base64 inválida ou maior que 5 MB.');
        }
        $bytes = base64_decode($imageBase64, true);
        if (!is_string($bytes) || strlen($bytes) > 5 * 1024 * 1024) {
            throw new InvalidArgumentException('Imagem base64 inválida ou maior que 5 MB.');
        }
        $stagedPath = null;
        try {
            return app(McpIdempotency::class)->execute(
                $this->context,
                $clientId,
                $scope,
                'grupizo_campaign_content_image_upload',
                $idempotencyKey,
                ['purpose' => $purpose, 'filename' => $filename, 'sha256' => hash('sha256', $bytes)],
                function () use ($clientId, $scope, $purpose, $bytes, $filename, &$stagedPath): array {
                    $asset = app(McpContentAssets::class)->stageImage($this->context, $clientId, $scope, $purpose, $bytes, $filename);
                    $stagedPath = $asset['path'];
                    return ['client_id' => $clientId, 'asset_id' => $asset['id'],
                        'asset_sha256' => $asset['sha256'], 'mime_type' => $asset['mime_type'],
                        'byte_size' => $asset['byte_size']];
                },
                'mcp_content_image_uploaded',
                ['resource_type' => 'mcp_content_asset']
            );
        } catch (Throwable $error) {
            if (is_string($stagedPath)) {
                app(McpContentAssets::class)->removePath($stagedPath, 'image', $purpose);
            }
            throw $error;
        }
    }

    /** @return array{client_id:int,asset_id:int,asset_sha256:string,mime_type:string,byte_size:int} */
    public function audioUpload(int $clientId, string $filename, string $audioBase64, string $idempotencyKey): array
    {
        $scope = $this->uploadScope($clientId);
        if ($audioBase64 === '' || strlen($audioBase64) > 22_400_000
            || preg_match('/^[A-Za-z0-9+\/=]+$/D', $audioBase64) !== 1) {
            throw new InvalidArgumentException('Áudio base64 inválido ou maior que 16 MB.');
        }
        $bytes = base64_decode($audioBase64, true);
        if (!is_string($bytes) || strlen($bytes) > 16 * 1024 * 1024) {
            throw new InvalidArgumentException('Áudio base64 inválido ou maior que 16 MB.');
        }
        $stagedPath = null;
        try {
            return app(McpIdempotency::class)->execute(
                $this->context,
                $clientId,
                $scope,
                'grupizo_campaign_content_audio_upload',
                $idempotencyKey,
                ['filename' => $filename, 'sha256' => hash('sha256', $bytes)],
                function () use ($clientId, $scope, $bytes, $filename, &$stagedPath): array {
                    $asset = app(McpContentAssets::class)->stageAudio($this->context, $clientId, $scope, $bytes, $filename);
                    $stagedPath = $asset['path'];
                    return ['client_id' => $clientId, 'asset_id' => $asset['id'],
                        'asset_sha256' => $asset['sha256'], 'mime_type' => $asset['mime_type'],
                        'byte_size' => $asset['byte_size']];
                },
                'mcp_content_audio_uploaded',
                ['resource_type' => 'mcp_content_asset']
            );
        } catch (Throwable $error) {
            if (is_string($stagedPath)) {
                app(McpContentAssets::class)->removePath($stagedPath, 'audio');
            }
            throw $error;
        }
    }

    private function uploadScope(int $clientId): string
    {
        foreach ([McpScopes::EDIT_DRAFTS, McpScopes::CREATE_SCHEDULES,
            McpScopes::EDIT_SCHEDULES, McpScopes::SEND_BROADCASTS,
            McpScopes::EDIT_CAMPAIGNS, McpScopes::EDIT_CAMPAIGN_MODEL] as $scope) {
            try {
                $this->context->requireClient($clientId, $scope);
                return $scope;
            } catch (DomainException) { /* Another explicitly granted content scope may apply. */
            }
        }
        throw new DomainException('A integração não possui permissão para conteúdo de campanha deste cliente.');
    }
}
