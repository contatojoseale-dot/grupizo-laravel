<?php

declare(strict_types=1);

namespace App\Domain\Mcp;

use App\Domain\Accounts\InstallationPolicy;
use App\Domain\Automations\AutomationRepository;
use App\Domain\Campaigns\CampaignRepository;
use App\Domain\Campaigns\CampaignSmartLinkRepository;
use App\Domain\Campaigns\CampaignWhatsAppAccountRepository;
use App\Domain\Contacts\ContactRepository;
use App\Domain\Reports\ReportRepository;
use App\Domain\Reports\ReportService;
use App\Domain\Security\AuditLogger;
use App\Support\LegacyDb;
use DomainException;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/** Escrita MCP limitada às ações que já possuem serviço de negócio no painel. */
final class McpWriteTools
{
    public function __construct(private McpTokenContext $context)
    {
    }

    /** @return array{client_id:int,campaign_id:int,status:string} */
    public function campaignCreate(int $clientId, int $whatsappAccountId, string $name, string $idempotencyKey): array
    {
        $this->context->requireClient($clientId, McpScopes::CREATE_CAMPAIGNS);
        $name = trim($name);
        if ($whatsappAccountId < 1 || mb_strlen($name) < 2 || mb_strlen($name) > 120
            || preg_match('/[\p{C}]/u', $name) === 1) {
            throw new InvalidArgumentException('Informe um número conectado e um nome de 2 a 120 caracteres.');
        }
        $planQuery = LegacyDb::connection()->prepare(
            'SELECT owner.plan_code FROM clients INNER JOIN users AS owner ON owner.id = clients.user_id '
            . 'WHERE clients.id = :client_id LIMIT 1'
        );
        $planQuery->execute(['client_id' => $clientId]);
        if (!InstallationPolicy::allows('mcp')) {
            throw new DomainException('A criação de campanhas exige o plano Plus.');
        }
        /** @var array{client_id:int,campaign_id:int,status:string} $result */
        $result = app(McpIdempotency::class)->execute(
            $this->context,
            $clientId,
            McpScopes::CREATE_CAMPAIGNS,
            'grupizo_campaign_create',
            $idempotencyKey,
            ['whatsapp_account_id' => $whatsappAccountId, 'name' => $name],
            function () use ($clientId, $whatsappAccountId, $name): array {
                $campaignId = app(CampaignRepository::class)->createDraft(
                    $this->context->userId(),
                    $clientId,
                    $whatsappAccountId,
                    $name,
                    null
                );
                $created = app(CampaignRepository::class)->forUser($campaignId, $this->context->userId());
                if (!is_array($created) || (int) $created['client_id'] !== $clientId) {
                    throw new RuntimeException('A campanha criada não foi encontrada.');
                }
                return ['client_id' => $clientId, 'campaign_id' => $campaignId, 'status' => (string) $created['status']];
            },
            'mcp_campaign_created',
            ['resource_type' => 'campaign']
        );
        return $result;
    }

    /** @return array{client_id:int,contact_id:int,created:bool,updated:bool} */
    public function contactCreate(int $clientId, string $phone, string $name, string $idempotencyKey): array
    {
        $this->context->requireClient($clientId, McpScopes::CREATE_CONTACTS);
        // O importador também atualiza contatos equivalentes; criação isolada não autoriza esse efeito.
        $this->context->requireClient($clientId, McpScopes::EDIT_CONTACTS);
        $normalizedPhone = app(ContactRepository::class)->normalizePhone($phone);
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
        if ($normalizedPhone === null || mb_strlen($name) > 120
            || preg_match('/[\p{C}]/u', $name) === 1
            || ($name !== '' && (preg_replace('/\D+/', '', $name) ?? '') === $normalizedPhone)) {
            throw new InvalidArgumentException('Telefone ou nome de contato inválido.');
        }
        /** @var array{client_id:int,contact_id:int,created:bool,updated:bool} $result */
        $result = app(McpIdempotency::class)->execute(
            $this->context,
            $clientId,
            McpScopes::CREATE_CONTACTS,
            'grupizo_contact_create',
            $idempotencyKey,
            ['phone' => $normalizedPhone, 'name' => $name],
            function () use ($clientId, $normalizedPhone, $name): array {
                $this->context->requireClient($clientId, McpScopes::EDIT_CONTACTS);
                $stats = app(ContactRepository::class)->importForClient(
                    $clientId,
                    $this->context->userId(),
                    [['name' => $name !== '' ? $name : null, 'phone' => $normalizedPhone]],
                    null
                );
                if ($stats['skipped'] !== 0 || $stats['new'] + $stats['updated'] !== 1) {
                    throw new RuntimeException('O contato não pôde ser cadastrado.');
                }
                $contactId = app(ContactRepository::class)->equivalentContactId($clientId, $normalizedPhone);
                if ($contactId === null) {
                    throw new RuntimeException('O contato cadastrado não foi encontrado.');
                }
                return ['client_id' => $clientId, 'contact_id' => $contactId, 'created' => $stats['new'] === 1, 'updated' => $stats['updated'] === 1];
            },
            'mcp_contact_created_or_updated',
            ['resource_type' => 'contact']
        );
        return $result;
    }

    /** @return array{client_id:int,contact_id:int,tag_id:int,changed:bool} */
    public function contactTagAdd(int $clientId, int $contactId, int $tagId): array
    {
        return $this->contactTagChange($clientId, $contactId, $tagId, false);
    }

    /** @return array{client_id:int,contact_id:int,tag_id:int,changed:bool} */
    public function contactTagRemove(int $clientId, int $contactId, int $tagId): array
    {
        return $this->contactTagChange($clientId, $contactId, $tagId, true);
    }

    /** @return array{approval_id:string,approval_url:string,expires_at_epoch:int,status:string,expected_name:string,expected_phone:string} */
    public function contactDeletePrepare(int $clientId, int $contactId, string $idempotencyKey): array
    {
        $this->context->requireClient($clientId, McpScopes::DELETE_CONTACTS);
        $contact = app(ContactRepository::class)->detailsForClient($contactId, $clientId, $this->context->userId());
        if (!is_array($contact)) {
            throw new DomainException('Contato não autorizado.');
        }
        $expectedName = (string) ($contact['name'] ?? '');
        $expectedPhone = (string) $contact['phone'];
        $prepared = app(McpApprovals::class)->prepare(
            $this->context,
            $clientId,
            McpScopes::DELETE_CONTACTS,
            'grupizo_contact_delete',
            ['contact_id' => $contactId, 'expected_name' => $expectedName, 'expected_phone' => $expectedPhone],
            ['action_key' => 'contact_delete', 'resource' => ($expectedName !== '' ? $expectedName . ' · ' : '') . $expectedPhone . ' (#' . $contactId . ')'],
            $idempotencyKey,
        );
        return [...$prepared, 'expected_name' => $expectedName, 'expected_phone' => $expectedPhone];
    }

    /** @return array{client_id:int,contact_id:int,deleted:bool} */
    public function contactDelete(int $clientId, int $contactId, string $expectedName, string $expectedPhone, string $approvalId): array
    {
        $this->context->requireClient($clientId, McpScopes::DELETE_CONTACTS);
        $pdo = LegacyDb::connection();
        LegacyDb::begin();
        try {
            app(McpApprovals::class)->consume(
                $this->context,
                $approvalId,
                $clientId,
                McpScopes::DELETE_CONTACTS,
                'grupizo_contact_delete',
                ['contact_id' => $contactId, 'expected_name' => $expectedName, 'expected_phone' => $expectedPhone]
            );
            if (!app(ContactRepository::class)->deleteForClientIfCurrent($contactId, $clientId, $this->context->userId(), $expectedName, $expectedPhone)) {
                throw new DomainException('Contato alterado ou indisponível. Consulte-o novamente.');
            }
            app(AuditLogger::class)->recordStrict('mcp_contact_deleted', $this->context->userId(), [
                'client_id' => $clientId, 'resource_type' => 'contact', 'resource_id' => $contactId,
                'mcp_tool' => 'grupizo_contact_delete', 'mcp_grant_id' => $this->context->authorizationId(),
                'mcp_app_hash' => hash('sha256', $this->context->oauthClientId()),
                'mcp_approval_hash' => hash('sha256', $approvalId),
            ]);
            LegacyDb::commit();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                LegacyDb::rollBack();
            }
            throw $exception;
        }
        return ['client_id' => $clientId, 'contact_id' => $contactId, 'deleted' => true];
    }

    /**
     * @param list<int> $communityInstanceIds
     * @return array<mixed>
     */
    public function campaignContactsSettingsUpdate(
        int $clientId,
        int $campaignId,
        string $expectedRevision,
        bool $automaticCapture,
        string $monitorMode,
        ?int $automaticTagId,
        array $communityInstanceIds,
    ): array {
        $this->context->requireClient($clientId, McpScopes::CONFIGURE_CONTACT_CAPTURE);
        if (!in_array($monitorMode, ['all', 'selected'], true)
            || count($communityInstanceIds) > 100
            || count(array_unique($communityInstanceIds)) !== count($communityInstanceIds)
            || array_filter($communityInstanceIds, static fn ($id): bool => !is_int($id) || $id < 1) !== []
            || ($monitorMode === 'selected' && $communityInstanceIds === [])
            || ($monitorMode === 'all' && $communityInstanceIds !== [])
            || ($automaticTagId !== null && $automaticTagId < 1)
            || preg_match('/^[a-f0-9]{64}$/D', $expectedRevision) !== 1) {
            throw new InvalidArgumentException('Configuração de captura inválida.');
        }
        $pdo = LegacyDb::connection();
        LegacyDb::begin();
        try {
            $lock = $pdo->prepare('SELECT id FROM campaigns WHERE id = :campaign_id AND client_id = :client_id'
                . (LegacyDb::supportsForUpdate() ? ' FOR UPDATE' : ''));
            $lock->execute(['campaign_id' => $campaignId, 'client_id' => $clientId]);
            if ($lock->fetchColumn() === false || !is_array(app(CampaignRepository::class)->forUser($campaignId, $this->context->userId()))) {
                throw new DomainException('Campanha não autorizada.');
            }
            $current = app(ContactRepository::class)->captureConfiguration($campaignId, $this->context->userId());
            if (!hash_equals($current['revision'], $expectedRevision)) {
                throw new DomainException('Configuração alterada. Consulte-a novamente.');
            }
            app(ContactRepository::class)->saveCampaignConfiguration(
                $campaignId,
                $this->context->userId(),
                $automaticCapture,
                $monitorMode,
                $automaticTagId,
                $communityInstanceIds,
            );
            app(AuditLogger::class)->recordStrict('mcp_campaign_contact_capture_configured', $this->context->userId(), [
                'client_id' => $clientId, 'resource_type' => 'campaign', 'resource_id' => $campaignId,
                'mcp_tool' => 'grupizo_campaign_contacts_settings_update',
                'mcp_grant_id' => $this->context->authorizationId(),
                'mcp_app_hash' => hash('sha256', $this->context->oauthClientId()),
            ]);
            $updated = app(ContactRepository::class)->captureConfiguration($campaignId, $this->context->userId());
            LegacyDb::commit();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                LegacyDb::rollBack();
            }
            throw $exception;
        }
        return ['client_id' => $clientId, 'campaign_id' => $campaignId, ...$updated];
    }

    /**
     * Changes only the panel's execution weights; existing routed jobs are untouched.
     * @param list<array<string,mixed>> $expectedWeights
     * @param list<array<string,mixed>> $weights
     * @param string $distributionMode equal stores unit weights for every active account; custom requires integer percentages totaling 100. expectedWeights always contains stored weights, not rounded display values.
     * @return array<string,mixed>
     */
    public function campaignNumbersSettingsUpdate(int $clientId, int $campaignId, array $expectedWeights, array $weights, string $distributionMode = 'custom'): array
    {
        $this->context->requireClient($clientId, McpScopes::CONFIGURE_CAMPAIGN_NUMBERS);
        if ($campaignId < 1) {
            throw new InvalidArgumentException('Campanha inválida.');
        }
        $campaign = app(CampaignRepository::class)->forUser($campaignId, $this->context->userId());
        if (!is_array($campaign) || (int) $campaign['client_id'] !== $clientId) {
            throw new DomainException('Campanha não autorizada.');
        }
        $expected = self::numberWeights($expectedWeights);
        $next = self::numberWeights($weights);
        if ($distributionMode === 'equal') {
            $next = array_fill_keys(array_keys($next), 1);
        }
        $changed = false;
        app(CampaignWhatsAppAccountRepository::class)->updateWeights(
            $campaignId,
            $this->context->userId(),
            $next,
            $expected,
            function (array $before, array $after) use ($clientId, $campaignId, $distributionMode, &$changed): void {
                $changed = $before !== $after;
                if (!$changed) {
                    return;
                }
                app(AuditLogger::class)->recordStrict('mcp_campaign_whatsapp_weights_updated', $this->context->userId(), [
                    'client_id' => $clientId, 'resource_type' => 'campaign', 'resource_id' => $campaignId,
                    'mcp_tool' => 'grupizo_campaign_numbers_settings_update',
                    'mcp_grant_id' => $this->context->authorizationId(),
                    'mcp_app_hash' => hash('sha256', $this->context->oauthClientId()),
                    'previous_weights' => $before, 'weights' => $after,
                    'distribution_mode' => $distributionMode,
                ]);
            },
            $distributionMode
        );
        return ['client_id' => $clientId, 'campaign_id' => $campaignId, 'changed' => $changed,
            'weights' => self::numberWeightsList($next), 'distribution_mode' => $distributionMode];
    }

    /**
     * @param list<array<string,mixed>> $items
     * @return array<mixed>
     */
    private static function numberWeights(array $items): array
    {
        if ($items === [] || count($items) > 100 || !array_is_list($items)) {
            throw new InvalidArgumentException('Informe a distribuição de todos os números ativos.');
        }
        $result = [];
        foreach ($items as $item) {
            if (!is_array($item) || !is_int($item['whatsapp_account_id'] ?? null)
                || !is_int($item['execution_weight'] ?? null)
                || $item['whatsapp_account_id'] < 1 || $item['execution_weight'] < 0
                || $item['execution_weight'] > 100 || isset($result[$item['whatsapp_account_id']])) {
                throw new InvalidArgumentException('ID ou percentual de número inválido ou duplicado.');
            }
            $result[$item['whatsapp_account_id']] = $item['execution_weight'];
        }
        ksort($result);
        return $result;
    }

    /**
     * @param array<int,int> $weights
     * @return array<mixed>
     */
    private static function numberWeightsList(array $weights): array
    {
        $items = [];
        foreach ($weights as $id => $weight) {
            $items[] = ['whatsapp_account_id' => $id, 'execution_weight' => $weight];
        }
        return $items;
    }

    /** @return array{client_id:int,contact_id:int,tag_id:int,changed:bool} */
    private function contactTagChange(int $clientId, int $contactId, int $tagId, bool $remove): array
    {
        $this->context->requireClient($clientId, McpScopes::EDIT_CONTACT_TAGS);
        if ($contactId < 1 || $tagId < 1 || !is_array(app(ContactRepository::class)->detailsForClient($contactId, $clientId, $this->context->userId()))) {
            throw new DomainException('Contato não autorizado.');
        }
        $pdo = LegacyDb::connection();
        LegacyDb::begin();
        try {
            $changed = app(ContactRepository::class)->bulkTag($clientId, $this->context->userId(), [$contactId], $tagId, $remove) === 1;
            if ($changed) {
                app(AuditLogger::class)->recordStrict($remove ? 'mcp_contact_tag_removed' : 'mcp_contact_tag_added', $this->context->userId(), [
                    'client_id' => $clientId, 'resource_type' => 'contact', 'resource_id' => $contactId,
                    'tag_id' => $tagId, 'mcp_tool' => $remove ? 'grupizo_contact_tag_remove' : 'grupizo_contact_tag_add',
                    'mcp_grant_id' => $this->context->authorizationId(),
                    'mcp_app_hash' => hash('sha256', $this->context->oauthClientId()),
                ]);
            }
            LegacyDb::commit();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                LegacyDb::rollBack();
            }
            throw $exception;
        }
        return ['client_id' => $clientId, 'contact_id' => $contactId, 'tag_id' => $tagId, 'changed' => $changed];
    }

    /**
     * @param list<int> $communityInstanceIds
     * @return array<mixed>
     */
    public function draftCreate(int $clientId, int $campaignId, string $message, array $communityInstanceIds, string $idempotencyKey): array
    {
        $this->context->requireClient($clientId, McpScopes::EDIT_DRAFTS);
        $campaign = app(CampaignRepository::class)->forUser($campaignId, $this->context->userId());
        if (!is_array($campaign) || (int) $campaign['client_id'] !== $clientId) {
            throw new DomainException('Campanha não autorizada.');
        }
        $message = trim($message);
        if ($message === '' || mb_strlen($message) > 4000
            || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', $message) === 1) {
            throw new InvalidArgumentException('O rascunho deve conter uma mensagem de até 4.000 caracteres.');
        }
        if ($communityInstanceIds === [] || count($communityInstanceIds) > 100
            || count(array_unique($communityInstanceIds)) !== count($communityInstanceIds)
            || array_filter($communityInstanceIds, static fn ($id): bool => !is_int($id) || $id < 1) !== []) {
            throw new InvalidArgumentException('Selecione entre 1 e 100 comunidades distintas.');
        }
        /** @var array{client_id:int,campaign_id:int,draft_id:int,status:string,target_count:int} $result */
        $result = app(McpIdempotency::class)->execute(
            $this->context,
            $clientId,
            McpScopes::EDIT_DRAFTS,
            'grupizo_campaign_draft_create',
            $idempotencyKey,
            ['campaign_id' => $campaignId, 'message' => $message, 'community_instance_ids' => $communityInstanceIds],
            function () use ($clientId, $campaignId, $message, $communityInstanceIds): array {
                $instances = app(CampaignRepository::class)->activeCommunityInstancesForBroadcast(
                    $campaignId,
                    $this->context->userId(),
                    $communityInstanceIds
                );
                if (count($instances) !== count($communityInstanceIds)) {
                    throw new DomainException('Uma ou mais comunidades não estão disponíveis para a campanha.');
                }
                $draftId = app(CampaignRepository::class)->createBroadcast(
                    $campaignId,
                    $this->context->userId(),
                    $message,
                    null,
                    'draft',
                    'draft',
                    null,
                    $instances
                );
                return ['client_id' => $clientId, 'campaign_id' => $campaignId, 'draft_id' => $draftId,
                    'status' => 'draft', 'target_count' => count($instances)];
            },
            'mcp_campaign_draft_created',
            ['resource_type' => 'broadcast_draft', 'campaign_id' => $campaignId]
        );
        return $result;
    }

    /**
     * @param list<int> $communityInstanceIds
     * @return array<mixed>
     */
    public function draftCreateForMcp(int $clientId, int $campaignId, string $message, array $communityInstanceIds, string $idempotencyKey): array
    {
        try {
            return $this->draftCreate($clientId, $campaignId, $message, $communityInstanceIds, $idempotencyKey);
        } catch (DomainException|InvalidArgumentException $exception) {
            throw new \Mcp\Exception\ToolCallException($exception->getMessage(), previous: $exception);
        }
    }

    /** @return array{client_id:int,campaign_id:int,draft_id:int,changed:bool} */
    public function draftUpdate(int $clientId, int $campaignId, int $draftId, string $expectedMessage, string $message): array
    {
        $this->context->requireClient($clientId, McpScopes::EDIT_DRAFTS);
        $campaign = app(CampaignRepository::class)->forUser($campaignId, $this->context->userId());
        if (!is_array($campaign) || (int) $campaign['client_id'] !== $clientId || $draftId < 1) {
            throw new DomainException('Rascunho não autorizado.');
        }
        $message = trim($message);
        if ($message === '' || mb_strlen($message) > 4000
            || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', $message) === 1) {
            throw new InvalidArgumentException('O rascunho deve conter uma mensagem de até 4.000 caracteres.');
        }
        $pdo = LegacyDb::connection();
        LegacyDb::begin();
        try {
            if (!app(CampaignRepository::class)->updateTextDraftIfCurrent($draftId, $campaignId, $this->context->userId(), $expectedMessage, $message)) {
                throw new DomainException('O rascunho foi alterado ou não é um rascunho de texto. Consulte-o novamente.');
            }
            $changed = $message !== $expectedMessage;
            if ($changed) {
                app(AuditLogger::class)->recordStrict('mcp_campaign_draft_updated', $this->context->userId(), [
                    'client_id' => $clientId, 'campaign_id' => $campaignId, 'resource_type' => 'broadcast_draft',
                    'resource_id' => $draftId, 'mcp_tool' => 'grupizo_campaign_draft_update',
                    'mcp_grant_id' => $this->context->authorizationId(),
                    'mcp_app_hash' => hash('sha256', $this->context->oauthClientId()),
                ]);
            }
            LegacyDb::commit();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                LegacyDb::rollBack();
            }
            throw $exception;
        }
        return ['client_id' => $clientId, 'campaign_id' => $campaignId, 'draft_id' => $draftId, 'changed' => $changed];
    }

    /** @return array{client_id:int,campaign_id:int,draft_id:int,deleted:bool} */
    public function draftDelete(
        int $clientId,
        int $campaignId,
        int $draftId,
        string $expectedMessage,
        string $draftType = 'broadcast',
        ?string $expectedRevision = null
    ): array {
        $this->context->requireClient($clientId, McpScopes::DELETE_DRAFTS);
        if ($draftType === 'model') {
            return (new McpAdvancedDraftTools($this->context))->deleteModel(
                $clientId,
                $campaignId,
                $draftId,
                $expectedRevision ?? ''
            );
        }
        if ($draftType !== 'broadcast') {
            throw new InvalidArgumentException('Tipo de rascunho inválido.');
        }
        $campaign = app(CampaignRepository::class)->forUser($campaignId, $this->context->userId());
        if (!is_array($campaign) || (int) $campaign['client_id'] !== $clientId || $draftId < 1) {
            throw new DomainException('Rascunho não autorizado.');
        }
        $pdo = LegacyDb::connection();
        LegacyDb::begin();
        try {
            if (!app(CampaignRepository::class)->deleteDraftBroadcastForUser($draftId, $campaignId, $this->context->userId(), $expectedMessage)) {
                throw new DomainException('O rascunho foi alterado ou não está mais disponível. Consulte-o novamente.');
            }
            app(AuditLogger::class)->recordStrict('mcp_campaign_draft_deleted', $this->context->userId(), [
                'client_id' => $clientId, 'campaign_id' => $campaignId, 'resource_type' => 'broadcast_draft',
                'resource_id' => $draftId, 'mcp_tool' => 'grupizo_campaign_draft_delete',
                'mcp_grant_id' => $this->context->authorizationId(),
                'mcp_app_hash' => hash('sha256', $this->context->oauthClientId()),
            ]);
            LegacyDb::commit();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                LegacyDb::rollBack();
            }
            throw $exception;
        }
        return ['client_id' => $clientId, 'campaign_id' => $campaignId, 'draft_id' => $draftId, 'deleted' => true];
    }

    /** @return array{approval_id:string,approval_url:string,expires_at_epoch:int,status:string,expected_name:string,expected_version:int} */
    public function automationActivatePrepare(int $clientId, int $automationId, string $expectedStatus, string $idempotencyKey): array
    {
        $this->context->requireClient($clientId, McpScopes::ACTIVATE_AUTOMATIONS);
        $automation = app(AutomationRepository::class)->findOwned($automationId, $clientId, $this->context->userId());
        if (!is_array($automation) || (string) $automation['status'] !== $expectedStatus
            || !in_array($expectedStatus, ['inactive', 'error'], true)
            || empty($automation['published_workflow_json'])) {
            throw new DomainException('Automação não publicada ou alterada. Consulte-a novamente.');
        }
        $expectedName = (string) $automation['name'];
        $expectedVersion = (int) $automation['published_version'];
        $prepared = app(McpApprovals::class)->prepare(
            $this->context,
            $clientId,
            McpScopes::ACTIVATE_AUTOMATIONS,
            'grupizo_automation_activate',
            ['automation_id' => $automationId, 'expected_status' => $expectedStatus,
                'expected_name' => $expectedName, 'expected_version' => $expectedVersion],
            ['action_key' => 'automation_activate', 'resource' => $expectedName . ' (#' . $automationId . ')'],
            $idempotencyKey,
        );
        return [...$prepared, 'expected_name' => $expectedName, 'expected_version' => $expectedVersion];
    }

    /** @return array{client_id:int,automation_id:int,status:string} */
    public function automationActivate(int $clientId, int $automationId, string $expectedStatus, string $expectedName, int $expectedVersion, string $approvalId): array
    {
        $this->context->requireClient($clientId, McpScopes::ACTIVATE_AUTOMATIONS);
        $pdo = LegacyDb::connection();
        LegacyDb::begin();
        try {
            app(McpApprovals::class)->consume(
                $this->context,
                $approvalId,
                $clientId,
                McpScopes::ACTIVATE_AUTOMATIONS,
                'grupizo_automation_activate',
                ['automation_id' => $automationId, 'expected_status' => $expectedStatus,
                    'expected_name' => $expectedName, 'expected_version' => $expectedVersion]
            );
            if (!app(AutomationRepository::class)->setActive($automationId, $clientId, $this->context->userId(), true, $expectedStatus, $expectedName, $expectedVersion)) {
                throw new DomainException('Automação alterada ou indisponível. Consulte-a novamente.');
            }
            app(AuditLogger::class)->recordStrict('mcp_automation_activated', $this->context->userId(), [
                'client_id' => $clientId, 'resource_type' => 'automation', 'resource_id' => $automationId,
                'mcp_tool' => 'grupizo_automation_activate', 'mcp_grant_id' => $this->context->authorizationId(),
                'mcp_app_hash' => hash('sha256', $this->context->oauthClientId()),
                'mcp_approval_hash' => hash('sha256', $approvalId),
            ]);
            LegacyDb::commit();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                LegacyDb::rollBack();
            }
            throw $exception;
        }
        return ['client_id' => $clientId, 'automation_id' => $automationId, 'status' => 'active'];
    }

    /** @return array{client_id:int,automation_id:int,status:string} */
    public function automationDeactivate(int $clientId, int $automationId, string $expectedStatus, string $expectedName, int $expectedVersion): array
    {
        $this->context->requireClient($clientId, McpScopes::DEACTIVATE_AUTOMATIONS);
        if ($expectedStatus !== 'active') {
            throw new InvalidArgumentException('Informe o estado atual ativo da automação.');
        }
        $pdo = LegacyDb::connection();
        LegacyDb::begin();
        try {
            if (!app(AutomationRepository::class)->setActive($automationId, $clientId, $this->context->userId(), false, $expectedStatus, $expectedName, $expectedVersion)) {
                throw new DomainException('Automação alterada ou indisponível. Consulte-a novamente.');
            }
            app(AuditLogger::class)->recordStrict('mcp_automation_deactivated', $this->context->userId(), [
                'client_id' => $clientId, 'resource_type' => 'automation', 'resource_id' => $automationId,
                'mcp_tool' => 'grupizo_automation_deactivate', 'mcp_grant_id' => $this->context->authorizationId(),
                'mcp_app_hash' => hash('sha256', $this->context->oauthClientId()),
            ]);
            LegacyDb::commit();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                LegacyDb::rollBack();
            }
            throw $exception;
        }
        return ['client_id' => $clientId, 'automation_id' => $automationId, 'status' => 'inactive'];
    }

    /**
     * @param list<string> $sections
     * @return array<mixed>
     */
    public function reportGenerate(int $clientId, int $campaignId, string $title, string $periodPreset, ?string $periodStart, ?string $periodEnd, array $sections, string $idempotencyKey): array
    {
        $this->context->requireClient($clientId, McpScopes::GENERATE_REPORTS);
        $campaign = app(CampaignRepository::class)->forUser($campaignId, $this->context->userId());
        if (!is_array($campaign) || (int) $campaign['client_id'] !== $clientId) {
            throw new DomainException('Campanha não autorizada.');
        }
        $title = trim($title);
        if (mb_strlen($title) < 3 || mb_strlen($title) > 160
            || preg_match('/[\p{C}]/u', $title) === 1) {
            throw new InvalidArgumentException('O título do relatório deve ter entre 3 e 160 caracteres.');
        }
        if (!in_array($periodPreset, ['today', 'yesterday', 'last_7_days', 'last_30_days', 'this_month', 'previous_month', 'custom'], true)) {
            throw new InvalidArgumentException('Período do relatório inválido.');
        }
        if ($sections === [] || count($sections) > count(ReportRepository::SECTIONS)
            || array_filter($sections, static fn ($section): bool => !is_string($section) || !in_array($section, ReportRepository::SECTIONS, true)) !== []
            || count(array_unique($sections)) !== count($sections)) {
            throw new InvalidArgumentException('Selecione seções válidas e distintas para o relatório.');
        }
        $period = app(ReportService::class)->resolvePeriod($periodPreset, $periodStart, $periodEnd);
        /** @var array{client_id:int,campaign_id:int,report_id:int,status:string,period_start:string,period_end:string,requires_user_login:bool,requires_report_read_scope:bool} $result */
        $result = app(McpIdempotency::class)->execute(
            $this->context,
            $clientId,
            McpScopes::GENERATE_REPORTS,
            'grupizo_report_generate',
            $idempotencyKey,
            ['campaign_id' => $campaignId, 'title' => $title, 'period' => $period, 'sections' => $sections],
            function () use ($clientId, $campaignId, $title, $period, $sections): array {
                $reportId = app(ReportRepository::class)->create(
                    $this->context->userId(),
                    $clientId,
                    $campaignId,
                    $title,
                    $period['start'],
                    $period['end'],
                    $sections
                );
                $report = app(ReportRepository::class)->findOwned($reportId, $this->context->userId());
                if (!is_array($report) || (int) $report['client_id'] !== $clientId
                    || (int) $report['campaign_id'] !== $campaignId) {
                    throw new RuntimeException('O relatório criado não foi encontrado.');
                }
                app(ReportService::class)->generate($report);
                app(ReportRepository::class)->markCompleted($reportId, $this->context->userId());
                $completed = app(ReportRepository::class)->findOwned($reportId, $this->context->userId());
                if (!is_array($completed) || (string) $completed['status'] !== 'completed') {
                    throw new RuntimeException('O relatório não foi concluído.');
                }
                return ['client_id' => $clientId, 'campaign_id' => $campaignId, 'report_id' => $reportId,
                    'status' => 'completed', 'period_start' => $period['start'], 'period_end' => $period['end'],
                    'requires_user_login' => false, 'requires_report_read_scope' => true];
            },
            'mcp_report_generated',
            ['resource_type' => 'report', 'campaign_id' => $campaignId]
        );
        return $result;
    }

    /** @return array{client_id:int,campaign_id:int,name:string,changed:bool} */
    public function campaignUpdate(int $clientId, int $campaignId, string $expectedName, string $name): array
    {
        $this->context->requireClient($clientId, McpScopes::EDIT_CAMPAIGNS);
        $campaign = app(CampaignRepository::class)->forUser($campaignId, $this->context->userId());
        if (!is_array($campaign) || (int) $campaign['client_id'] !== $clientId) {
            throw new DomainException('Campanha não autorizada.');
        }
        $name = trim($name);
        if (mb_strlen($name) < 2 || mb_strlen($name) > 120
            || preg_match('/[\p{C}]/u', $name) === 1) {
            throw new InvalidArgumentException('O nome da campanha deve ter entre 2 e 120 caracteres.');
        }
        $pdo = LegacyDb::connection();
        LegacyDb::begin();
        try {
            if (!app(CampaignRepository::class)->updateDetails($campaignId, $this->context->userId(), $name, null, false, $expectedName)) {
                throw new DomainException('A campanha foi alterada. Consulte-a novamente antes de editar.');
            }
            $changed = $name !== $expectedName;
            if ($changed) {
                app(AuditLogger::class)->recordStrict('mcp_campaign_updated', $this->context->userId(), [
                    'client_id' => $clientId,
                    'campaign_id' => $campaignId,
                    'resource_type' => 'campaign',
                    'mcp_tool' => 'grupizo_campaign_update',
                    'mcp_grant_id' => $this->context->authorizationId(),
                    'mcp_app_hash' => hash('sha256', $this->context->oauthClientId()),
                ]);
            }
            LegacyDb::commit();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                LegacyDb::rollBack();
            }
            throw $exception;
        }
        return ['client_id' => $clientId, 'campaign_id' => $campaignId, 'name' => $name, 'changed' => $changed];
    }

    /** @return array{client_id:int,campaign_id:int,hostname:string,slug:string,url:string,changed:bool} */
    public function campaignLinkUpdate(int $clientId, int $campaignId, string $expectedHostname, string $expectedSlug, string $slug): array
    {
        $this->context->requireClient($clientId, McpScopes::EDIT_CAMPAIGN_LINKS);
        $campaign = app(CampaignRepository::class)->forUser($campaignId, $this->context->userId());
        if (!is_array($campaign) || (int) $campaign['client_id'] !== $clientId) {
            throw new DomainException('Campanha não autorizada.');
        }
        $pdo = LegacyDb::connection();
        LegacyDb::begin();
        try {
            $lock = $pdo->prepare('SELECT id FROM campaigns WHERE id = :id AND client_id = :client_id'
                . (LegacyDb::supportsForUpdate() ? ' FOR UPDATE' : ''));
            $lock->execute(['id' => $campaignId, 'client_id' => $clientId]);
            if ($lock->fetchColumn() === false) {
                throw new DomainException('Campanha não autorizada.');
            }
            $current = app(CampaignSmartLinkRepository::class)->primaryForCampaign($campaignId);
            $currentHostname = is_array($current) ? (string) $current['hostname'] : '';
            $currentSlug = is_array($current) ? (string) $current['slug'] : '';
            if ($currentHostname !== $expectedHostname || $currentSlug !== $expectedSlug) {
                throw new DomainException('O link foi alterado. Consulte-o novamente antes de editar.');
            }
            $saved = app(CampaignSmartLinkRepository::class)->save($this->context->userId(), $campaign, $slug, false);
            $changed = $currentHostname !== (string) $saved['hostname'] || $currentSlug !== (string) $saved['slug']
                || (is_array($current) && (string) $current['status'] !== 'active');
            if ($changed) {
                app(AuditLogger::class)->recordStrict('mcp_campaign_link_updated', $this->context->userId(), [
                    'client_id' => $clientId,
                    'campaign_id' => $campaignId,
                    'resource_type' => 'campaign_link',
                    'mcp_tool' => 'grupizo_campaign_link_update',
                    'mcp_grant_id' => $this->context->authorizationId(),
                    'mcp_app_hash' => hash('sha256', $this->context->oauthClientId()),
                ]);
            }
            LegacyDb::commit();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                LegacyDb::rollBack();
            }
            throw $exception;
        }
        return [
            'client_id' => $clientId, 'campaign_id' => $campaignId,
            'hostname' => (string) $saved['hostname'], 'slug' => (string) $saved['slug'],
            'url' => app(CampaignSmartLinkRepository::class)->url($saved), 'changed' => $changed,
        ];
    }

    /** @return array{client_id:int,contact_id:int,name:string,changed:bool} */
    public function contactUpdate(int $clientId, int $contactId, string $expectedName, string $name): array
    {
        $this->context->requireClient($clientId, McpScopes::EDIT_CONTACTS);
        if ($contactId < 1 || mb_strlen($expectedName, 'UTF-8') > 120) {
            throw new InvalidArgumentException('Identificador ou nome anterior inválido.');
        }
        $pdo = LegacyDb::connection();
        LegacyDb::begin();
        try {
            $changed = app(ContactRepository::class)->updateNameForClientIfCurrent(
                $contactId,
                $clientId,
                $this->context->userId(),
                $expectedName,
                $name
            );
            if ($changed) {
                app(AuditLogger::class)->recordStrict('mcp_contact_updated', $this->context->userId(), [
                    'client_id' => $clientId,
                    'resource_type' => 'contact',
                    'resource_id' => $contactId,
                    'mcp_tool' => 'grupizo_contact_update',
                    'mcp_grant_id' => $this->context->authorizationId(),
                    'mcp_app_hash' => hash('sha256', $this->context->oauthClientId()),
                ]);
            }
            LegacyDb::commit();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                LegacyDb::rollBack();
            }
            throw $exception;
        }
        return [
            'client_id' => $clientId,
            'contact_id' => $contactId,
            'name' => trim(preg_replace('/\s+/u', ' ', $name) ?? ''),
            'changed' => $changed,
        ];
    }
}
