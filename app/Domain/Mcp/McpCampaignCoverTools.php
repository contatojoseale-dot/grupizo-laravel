<?php

declare(strict_types=1);

namespace App\Domain\Mcp;

use App\Domain\Campaigns\CampaignRepository;
use App\Domain\Media\ManagedMedia;
use App\Support\LegacyDb;
use DomainException;
use InvalidArgumentException;
use Throwable;

/** Updates the campaign's local cover only; never changes a WhatsApp community photo. */
final class McpCampaignCoverTools
{
    public function __construct(private McpTokenContext $context)
    {
    }

    /** @return array<mixed> */
    public function update(
        int $clientId,
        int $campaignId,
        string $expectedRevision,
        ?string $imageBase64,
        bool $removeImage,
        string $idempotencyKey
    ): array {
        $this->context->requireClient($clientId, McpScopes::EDIT_CAMPAIGN_COVER);
        if (preg_match('/^[a-f0-9]{64}$/D', $expectedRevision) !== 1
            || ($removeImage && $imageBase64 !== null) || (!$removeImage && $imageBase64 === null)) {
            throw new InvalidArgumentException('Informe a revisão e exatamente uma imagem ou a remoção da capa.');
        }
        $bytes = null;
        if ($imageBase64 !== null) {
            if ($imageBase64 === '' || strlen($imageBase64) > 7_000_000
                || preg_match('/^[A-Za-z0-9+\/=]+$/D', $imageBase64) !== 1) {
                throw new InvalidArgumentException('Imagem base64 inválida ou maior que 5 MB.');
            }
            $bytes = base64_decode($imageBase64, true);
            if (!is_string($bytes) || strlen($bytes) > 5 * 1024 * 1024) {
                throw new InvalidArgumentException('Imagem base64 inválida ou maior que 5 MB.');
            }
        }
        $newPath = null;
        $oldPath = null;
        try {
            $result = app(McpIdempotency::class)->execute(
                $this->context,
                $clientId,
                McpScopes::EDIT_CAMPAIGN_COVER,
                'grupizo_campaign_cover_update',
                $idempotencyKey,
                ['campaign_id' => $campaignId,'expected_revision' => $expectedRevision,
                    'image_sha256' => $bytes === null ? null : hash('sha256', $bytes),'remove_image' => $removeImage],
                function () use ($clientId, $campaignId, $expectedRevision, $bytes, $removeImage, &$newPath, &$oldPath): array {
                    $pdo = LegacyDb::connection();
                    $lock = $pdo->prepare('SELECT campaigns.name,campaigns.campaign_image_path FROM campaigns '
                        . 'WHERE campaigns.id=? AND campaigns.client_id=?'
                        . (LegacyDb::supportsForUpdate() ? ' FOR UPDATE' : ''));
                    $lock->execute([$campaignId,$clientId]);
                    $current = $lock->fetch();
                    if (!is_array($current) || app(CampaignRepository::class)->forUser($campaignId, $this->context->userId()) === false) {
                        throw new DomainException('Campanha não autorizada.');
                    }
                    $oldPath = is_string($current['campaign_image_path']) ? $current['campaign_image_path'] : null;
                    if (!hash_equals($expectedRevision, hash('sha256', (string)$oldPath))) {
                        throw new DomainException('A capa foi alterada. Consulte a campanha novamente.');
                    }
                    if ($removeImage && $oldPath === null) {
                        return ['client_id' => $clientId,'campaign_id' => $campaignId,'changed' => false,
                            'has_cover' => false,'cover_revision' => $expectedRevision];
                    }
                    if (!$removeImage) {
                        $newPath = app(ManagedMedia::class)->stageImageBytes((string)$bytes, 'campaign-images');
                    }
                    if (!app(CampaignRepository::class)->updateDetails(
                        $campaignId,
                        $this->context->userId(),
                        (string)$current['name'],
                        $newPath,
                        true,
                        (string)$current['name']
                    )) {
                        throw new DomainException('A campanha foi alterada durante a edição da capa.');
                    }
                    return ['client_id' => $clientId,'campaign_id' => $campaignId,'changed' => true,
                        'has_cover' => !$removeImage,'cover_revision' => hash('sha256', (string)$newPath)];
                },
                'mcp_campaign_cover_updated',
                ['resource_type' => 'campaign']
            );
        } catch (Throwable $error) {
            if (is_string($newPath)) {
                $staged = app(ManagedMedia::class)->resolveStoredPath($newPath, 'campaign-images');
                if ($staged !== null) {
                    @unlink($staged);
                }
            }
            throw $error;
        }
        if ($result['changed'] && is_string($oldPath)) {
            $previous = app(ManagedMedia::class)->resolveStoredPath($oldPath, 'campaign-images');
            if ($previous !== null) {
                @unlink($previous);
            }
        }
        return $result;
    }
}
