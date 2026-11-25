<?php

declare(strict_types=1);

namespace App\Domain\Mcp;

use App\Domain\Campaigns\CampaignModelWorkflow;
use App\Domain\Campaigns\CampaignRepository;
use App\Domain\Security\AuditLogger;
use App\Support\LegacyDb;
use DomainException;
use InvalidArgumentException;
use Throwable;

/** Saves advanced drafts in the same campaign tables as the panel, never in the connector. */
final class McpAdvancedDraftTools
{
    public function __construct(private McpTokenContext $context)
    {
    }

    /**
     * @param array<string,mixed> $content
     * @param list<int> $communityInstanceIds
     * @return array<string,mixed>
     */
    public function create(
        int $clientId,
        int $campaignId,
        array $content,
        array $communityInstanceIds,
        string $idempotencyKey
    ): array {
        $this->context->requireClient($clientId, McpScopes::EDIT_DRAFTS);
        $canonical = app(McpContentSnapshot::class)->normalize($content);
        if (!in_array($canonical['type'], ['text', 'image', 'audio', 'poll', 'model'], true)) {
            throw new InvalidArgumentException('Este formato ainda não possui rascunho no painel.');
        }
        if ($communityInstanceIds === [] || count($communityInstanceIds) > 100
            || count(array_unique($communityInstanceIds)) !== count($communityInstanceIds)
            || array_filter($communityInstanceIds, static fn ($id): bool => !is_int($id) || $id < 1) !== []) {
            throw new InvalidArgumentException('Selecione entre 1 e 100 comunidades distintas.');
        }
        sort($communityInstanceIds, SORT_NUMERIC);
        $campaign = app(CampaignRepository::class)->forUser($campaignId, $this->context->userId());
        if (!is_array($campaign) || (int) $campaign['client_id'] !== $clientId) {
            throw new DomainException('Campanha não autorizada.');
        }
        $assetPath = null;
        if (isset($canonical['asset_id'])) {
            $asset = app(McpContentAssets::class)->resolve(
                $this->context,
                $clientId,
                McpScopes::EDIT_DRAFTS,
                $canonical['asset_id'],
                $canonical['asset_sha256'],
                $canonical['type'] === 'audio' ? 'audio' : 'image',
                $canonical['type'] === 'model' ? 'model' : 'message'
            );
            $assetPath = $asset['path'];
        }
        return app(McpIdempotency::class)->execute(
            $this->context,
            $clientId,
            McpScopes::EDIT_DRAFTS,
            'grupizo_campaign_draft_content_create',
            $idempotencyKey,
            ['campaign_id' => $campaignId, 'content' => $canonical,
                'community_instance_ids' => $communityInstanceIds],
            function () use ($clientId, $campaignId, $canonical, $communityInstanceIds, $assetPath): array {
                $instances = app(CampaignRepository::class)->activeCommunityInstancesForBroadcast(
                    $campaignId,
                    $this->context->userId(),
                    $communityInstanceIds
                );
                if (count($instances) !== count($communityInstanceIds)) {
                    throw new DomainException('Uma ou mais comunidades não estão disponíveis para a campanha.');
                }
                if (isset($canonical['asset_id'])) {
                    // Recheck content integrity after the campaign lock and before storing a reference.
                    app(McpContentAssets::class)->resolve(
                        $this->context,
                        $clientId,
                        McpScopes::EDIT_DRAFTS,
                        $canonical['asset_id'],
                        $canonical['asset_sha256'],
                        $canonical['type'] === 'audio' ? 'audio' : 'image',
                        $canonical['type'] === 'model' ? 'model' : 'message'
                    );
                }
                if ($canonical['type'] === 'model') {
                    $campaign = app(CampaignRepository::class)->forUser($campaignId, $this->context->userId());
                    if (!is_array($campaign)) {
                        throw new DomainException('Campanha não autorizada.');
                    }
                    $draftId = app(CampaignRepository::class)->createCommunityTemplateUpdateDraft(
                        $campaignId,
                        $this->context->userId(),
                        $canonical['name'],
                        $canonical['description'],
                        $assetPath,
                        max(0, (int) ($campaign['community_template_revision'] ?? 0)),
                        $instances,
                        $canonical['general_chat_enabled']
                    );
                } else {
                    $isPoll = $canonical['type'] === 'poll';
                    $draftId = app(CampaignRepository::class)->createBroadcast(
                        $campaignId,
                        $this->context->userId(),
                        $isPoll ? $canonical['question'] : $canonical['text'],
                        $canonical['type'] === 'image' ? $assetPath : null,
                        'draft',
                        'draft',
                        null,
                        $instances,
                        $isPoll ? false : $canonical['disable_replies'],
                        $isPoll ? $canonical['options'] : null,
                        $isPoll ? $canonical['selectable_count'] : null,
                        $canonical['type'] === 'audio' ? $assetPath : null
                    );
                }
                return ['client_id' => $clientId, 'campaign_id' => $campaignId,
                    'draft_id' => $draftId, 'content_type' => $canonical['type'],
                    'content_sha256' => app(McpContentSnapshot::class)->hash($canonical),
                    'status' => 'draft', 'target_count' => count($instances)];
            },
            'mcp_campaign_advanced_draft_created',
            ['resource_type' => 'campaign_draft', 'campaign_id' => $campaignId]
        );
    }

    /**
     * Returns a revision without exposing private server paths.
     * @return array<mixed>
     */
    public function get(int $clientId, int $campaignId, int $draftId, string $draftType): array
    {
        $this->context->requireClient($clientId, McpScopes::EDIT_DRAFTS);
        $row = $this->load($clientId, $campaignId, $draftId, $draftType, false);
        return ['client_id' => $clientId, 'campaign_id' => $campaignId, 'draft_id' => $draftId,
            'draft_type' => $draftType, 'revision' => self::revision($row),
            'content_type' => self::contentType($row, $draftType),
            'has_media' => !empty($row[$draftType === 'model' ? 'model_image_path' : 'image_path'])
                || !empty($row['audio_path']),
            'target_count' => (int) ($row['target_count'] ?? 0)];
    }

    /**
     * @param array<string,mixed> $content
     * @return array<mixed>
     */
    public function update(
        int $clientId,
        int $campaignId,
        int $draftId,
        string $draftType,
        string $expectedRevision,
        array $content,
        string $idempotencyKey
    ): array {
        $this->context->requireClient($clientId, McpScopes::EDIT_DRAFTS);
        if (preg_match('/^[a-f0-9]{64}$/D', $expectedRevision) !== 1) {
            throw new InvalidArgumentException('Revisão do rascunho inválida.');
        }
        $canonical = app(McpContentSnapshot::class)->normalize($content);
        if ($draftType === 'model' ? $canonical['type'] !== 'model'
            : !in_array($canonical['type'], ['text', 'image', 'audio', 'poll'], true)) {
            throw new InvalidArgumentException('Formato incompatível com o tipo de rascunho.');
        }
        $assetPath = null;
        if (isset($canonical['asset_id'])) {
            $assetPath = app(McpContentAssets::class)->resolve(
                $this->context,
                $clientId,
                McpScopes::EDIT_DRAFTS,
                $canonical['asset_id'],
                $canonical['asset_sha256'],
                $canonical['type'] === 'audio' ? 'audio' : 'image',
                $canonical['type'] === 'model' ? 'model' : 'message'
            )['path'];
        }
        return app(McpIdempotency::class)->execute(
            $this->context,
            $clientId,
            McpScopes::EDIT_DRAFTS,
            'grupizo_campaign_draft_content_update',
            $idempotencyKey,
            ['campaign_id' => $campaignId, 'draft_id' => $draftId,
                'draft_type' => $draftType, 'expected_revision' => $expectedRevision, 'content' => $canonical],
            function () use (
                $clientId,
                $campaignId,
                $draftId,
                $draftType,
                $expectedRevision,
                $canonical,
                $assetPath
            ): array {
                $row = $this->load($clientId, $campaignId, $draftId, $draftType, true);
                if (!hash_equals($expectedRevision, self::revision($row))) {
                    throw new DomainException('O rascunho foi alterado. Consulte-o novamente.');
                }
                if (isset($canonical['asset_id'])) {
                    app(McpContentAssets::class)->resolve(
                        $this->context,
                        $clientId,
                        McpScopes::EDIT_DRAFTS,
                        $canonical['asset_id'],
                        $canonical['asset_sha256'],
                        $canonical['type'] === 'audio' ? 'audio' : 'image',
                        $canonical['type'] === 'model' ? 'model' : 'message'
                    );
                }
                $pdo = LegacyDb::connection();
                if ($draftType === 'model') {
                    $update = $pdo->prepare('UPDATE campaign_community_model_updates SET '
                        . 'model_name=:name,model_description=:description,model_image_path=:image_path,'
                        . 'general_chat_enabled=:general_chat_enabled,updated_at=CURRENT_TIMESTAMP '
                        . "WHERE id=:id AND campaign_id=:campaign_id AND status='draft'");
                    $update->execute(['name' => $canonical['name'], 'description' => $canonical['description'],
                        'image_path' => $assetPath, 'general_chat_enabled' => $canonical['general_chat_enabled'] ? 1 : 0,
                        'id' => $draftId, 'campaign_id' => $campaignId]);
                } else {
                    $isPoll = $canonical['type'] === 'poll';
                    $update = $pdo->prepare('UPDATE campaign_broadcasts SET message_text=:message,'
                        . 'image_path=:image_path,audio_path=:audio_path,disable_replies=:disable_replies,'
                        . 'poll_options_json=:poll_options,poll_selectable_count=:selectable_count,updated_at=CURRENT_TIMESTAMP '
                        . "WHERE id=:id AND campaign_id=:campaign_id AND status='draft' AND delivery_mode='draft'");
                    $update->execute(['message' => $isPoll ? $canonical['question'] : $canonical['text'],
                        'image_path' => $canonical['type'] === 'image' ? $assetPath : null,
                        'audio_path' => $canonical['type'] === 'audio' ? $assetPath : null,
                        'disable_replies' => $isPoll ? 0 : ($canonical['disable_replies'] ? 1 : 0),
                        'poll_options' => $isPoll ? json_encode($canonical['options'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) : null,
                        'selectable_count' => $isPoll ? $canonical['selectable_count'] : null,
                        'id' => $draftId, 'campaign_id' => $campaignId]);
                }
                if ($update->rowCount() !== 1) {
                    throw new DomainException('O rascunho deixou de estar disponível.');
                }
                $current = $this->load($clientId, $campaignId, $draftId, $draftType, false);
                return ['client_id' => $clientId, 'campaign_id' => $campaignId,
                    'draft_id' => $draftId, 'draft_type' => $draftType,
                    'revision' => self::revision($current), 'content_type' => $canonical['type'],
                    'content_sha256' => app(McpContentSnapshot::class)->hash($canonical), 'status' => 'draft'];
            },
            'mcp_campaign_advanced_draft_updated',
            ['resource_type' => 'campaign_draft', 'campaign_id' => $campaignId]
        );
    }

    /**
     * Local-only deletion through the panel repository, protected by the exact draft revision.
     * @return array<mixed>
     */
    public function deleteModel(int $clientId, int $campaignId, int $draftId, string $expectedRevision): array
    {
        $this->context->requireClient($clientId, McpScopes::DELETE_DRAFTS);
        if (preg_match('/^[a-f0-9]{64}$/D', $expectedRevision) !== 1) {
            throw new InvalidArgumentException('Informe a revisão atual do rascunho de modelo.');
        }
        $pdo = LegacyDb::connection();
        LegacyDb::begin();
        try {
            $row = $this->load($clientId, $campaignId, $draftId, 'model', true);
            if (!hash_equals(self::revision($row), $expectedRevision)) {
                throw new DomainException('O rascunho foi alterado. Consulte-o novamente.');
            }
            if (!app(CampaignRepository::class)->deleteCommunityTemplateDraftForUser($draftId, $campaignId, $this->context->userId())) {
                throw new DomainException('Rascunho indisponível para exclusão.');
            }
            app(AuditLogger::class)->recordStrict('mcp_campaign_draft_deleted', $this->context->userId(), [
                'client_id' => $clientId,'campaign_id' => $campaignId,'resource_type' => 'model_draft',
                'resource_id' => $draftId,'mcp_tool' => 'grupizo_campaign_draft_delete',
                'mcp_grant_id' => $this->context->authorizationId(),
                'mcp_app_hash' => hash('sha256', $this->context->oauthClientId()),
            ]);
            LegacyDb::commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                LegacyDb::rollBack();
            }
            throw $error;
        }
        return ['client_id' => $clientId,'campaign_id' => $campaignId,'draft_id' => $draftId,'draft_type' => 'model','deleted' => true];
    }

    /** @return array<string,mixed> */
    private function load(int $clientId, int $campaignId, int $draftId, string $draftType, bool $lock): array
    {
        if ($draftId < 1 || !in_array($draftType, ['broadcast', 'model'], true)) {
            throw new InvalidArgumentException('Identificador ou tipo de rascunho inválido.');
        }
        $table = $draftType === 'model' ? 'campaign_community_model_updates' : 'campaign_broadcasts';
        $condition = $draftType === 'model' ? '' : " AND d.delivery_mode='draft'";
        $query = LegacyDb::connection()->prepare('SELECT d.* FROM ' . $table . ' AS d '
            . 'INNER JOIN campaigns AS c ON c.id=d.campaign_id '
            . 'WHERE d.id=:id AND d.campaign_id=:campaign_id AND c.client_id=:client_id '
            . "AND d.status='draft'" . $condition
            . (LegacyDb::supportsForUpdate() && $lock ? ' FOR UPDATE' : ''));
        $query->execute(['id' => $draftId, 'campaign_id' => $campaignId, 'client_id' => $clientId]);
        $row = $query->fetch();
        if (!is_array($row) || app(CampaignRepository::class)->forUser($campaignId, $this->context->userId()) === false) {
            throw new DomainException('Rascunho não autorizado ou indisponível.');
        }
        if ($lock && $draftType === 'model') {
            CampaignModelWorkflow::assertAvailable(LegacyDb::connection(), $campaignId);
        }
        return $row;
    }

    /** @param array<string,mixed> $row */
    private static function revision(array $row): string
    {
        unset($row['updated_at']);
        return hash('sha256', json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    /** @param array<string,mixed> $row */
    private static function contentType(array $row, string $draftType): string
    {
        if ($draftType === 'model') {
            return 'model';
        }
        if (($row['poll_options_json'] ?? null) !== null) {
            return 'poll';
        }
        if (($row['audio_path'] ?? null) !== null) {
            return 'audio';
        }
        return ($row['image_path'] ?? null) !== null ? 'image' : 'text';
    }
}
