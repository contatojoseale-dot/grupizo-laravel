<?php

declare(strict_types=1);

namespace App\Domain\Mcp;

use App\Support\LegacyConfig;
use App\Support\LegacyDb;

/**
 * O que a página de aprovação mostra sobre um pedido de um aplicativo de IA (antes montado no topo de
 * public/mcp-approval.php): a ação em linguagem da pessoa, o recurso, os estados antes e depois, a mensagem nova, a
 * enquete, os destinos, as mudanças de permissão e para onde voltar depois.
 */
final class McpApprovalPresenter
{
    private const ACTIONS = [
        'automation_activate' => 'settings.mcp.approval_action_automation_activate',
        'contact_delete' => 'settings.mcp.approval_action_contact_delete',
        'contacts_import' => 'settings.mcp.approval_action_contacts_import',
        'schedule_reschedule' => 'settings.mcp.approval_action_schedule_reschedule',
        'schedule_edit' => 'settings.mcp.approval_action_schedule_edit',
        'schedule_create' => 'settings.mcp.approval_action_schedule_create',
        'campaign_model_update' => 'settings.mcp.scope_campaign_model',
        'poll_send' => 'settings.mcp.approval_action_poll_send',
        'campaign_broadcast_revoke' => 'settings.mcp.approval_action_campaign_broadcast_revoke',
        'campaign_broadcast_retry' => 'settings.mcp.approval_action_campaign_broadcast_retry',
        'community_text_send' => 'settings.mcp.approval_action_community_text_send',
        'direct_message_send' => 'settings.mcp.approval_action_direct_message_send',
        'campaign_delete' => 'settings.mcp.approval_action_campaign_delete',
        'campaign_broadcast_send' => 'settings.mcp.approval_action_campaign_broadcast_send',
        'schedule_cancel' => 'settings.mcp.approval_action_schedule_cancel',
        'community_unlink' => 'settings.mcp.approval_action_community_unlink',
        'community_create' => 'settings.mcp.approval_action_community_create',
        'community_import' => 'settings.mcp.approval_action_community_import',
        'group_create' => 'settings.mcp.approval_action_group_create',
        'group_import' => 'settings.mcp.approval_action_group_import',
        'group_photo_update' => 'settings.mcp.approval_action_group_photo_update',
        'community_permissions_update' => 'settings.mcp.approval_action_community_permissions_update',
        'campaign_community_configuration_update' => 'settings.mcp.scope_community_configuration',
        'campaign_number_remove' => 'settings.mcp.approval_action_campaign_number_remove',
        'campaign_number_add' => 'settings.mcp.approval_action_campaign_number_assign',
        'campaign_welcome_update' => 'settings.mcp.approval_action_campaign_welcome_update',
        'campaign_contacts_sync' => 'settings.mcp.approval_action_campaign_contacts_sync',
        'blocklist_remove' => 'settings.mcp.approval_action_blocklist_remove',
        'blocklist_add' => 'settings.mcp.approval_action_blocklist_add',
    ];
    private const MESSAGE_ACTIONS = ['schedule_edit', 'community_text_send', 'direct_message_send', 'campaign_broadcast_send', 'campaign_welcome_update', 'campaign_community_configuration_update'];
    private const DESTINATION_ACTIONS = ['campaign_broadcast_send', 'campaign_community_configuration_update'];
    private const PERMISSION_FIELDS = ['announce', 'locked', 'memberAddMode', 'joinApproval', 'groupCreationMode'];

    public function __construct(private readonly McpKnownApps $knownApps)
    {
    }

    /**
     * @param array<string, mixed> $approval linha de McpApprovals::forUser
     * @return array<string, mixed>
     */
    public function present(array $approval, string $approvalId): array
    {
        $summary = json_decode((string) $approval['summary_json'], true);
        $summary = is_array($summary) ? $summary : [];
        $actionKey = is_string($summary['action_key'] ?? null) ? $summary['action_key'] : null;
        $execution = LegacyConfig::bool('MCP_AUTO_EXECUTE_APPROVALS_ENABLED', false) ? McpApprovedExecution::row($approvalId) : false;
        $autoExecute = is_array($execution);
        $string = static fn (string $key): ?string => is_string($summary[$key] ?? null) ? $summary[$key] : null;
        $strings = static fn (string $key): array => is_array($summary[$key] ?? null) ? array_values(array_filter($summary[$key], 'is_string')) : [];

        return [
            'execution' => $execution,
            'autoExecute' => $autoExecute,
            'autoSchedule' => $autoExecute && in_array($approval['tool_name'], ['grupizo_campaign_schedule_create', 'grupizo_campaign_schedule_content_create'], true),
            'action' => $actionKey !== null && isset(self::ACTIONS[$actionKey]) ? __(self::ACTIONS[$actionKey]) : ($string('action') ?? (string) $approval['tool_name']),
            'resource' => $string('resource') ?? '—',
            'currentState' => $string('current_state'),
            'newState' => $string('new_state'),
            'newMessage' => in_array($actionKey, self::MESSAGE_ACTIONS, true) ? $string('message') : null,
            'pollQuestion' => $actionKey === 'poll_send' ? $string('question') : null,
            'pollOptions' => $actionKey === 'poll_send' ? $strings('options') : [],
            'destinations' => in_array($actionKey, self::DESTINATION_ACTIONS, true) ? $strings('destinations') : [],
            'pending' => (string) $approval['status'] === 'pending' && (int) $approval['expires_at_epoch'] > time(),
            'requesterName' => trim((string) $approval['application_name']) !== '' ? (string) $approval['application_name'] : 'aplicativo',
            'returnUrl' => $this->knownApps->returnUrl(
                (string) $approval['oauth_client_id'],
                (new McpAuthorizationRepository(LegacyDb::connection()))->clientUri((int) $approval['authorization_id']),
            ),
            'permissionChanges' => $this->permissionChanges($actionKey, $summary),
        ];
    }

    /**
     * Regras de Comunidade antes e depois, para configuração global ou de uma Comunidade.
     *
     * @param array<mixed> $summary
     * @return list<array{label: string, before: string, after: string}>
     */
    private function permissionChanges(?string $actionKey, array $summary): array
    {
        $changes = [];
        if ($actionKey === 'campaign_community_configuration_update') {
            foreach (is_array($summary['permission_targets'] ?? null) ? $summary['permission_targets'] : [] as $target) {
                if (!is_array($target) || !is_string($target['resource'] ?? null)) {
                    continue;
                }
                foreach (self::PERMISSION_FIELDS as $field) {
                    if (isset($target['before'][$field], $target['after'][$field])) {
                        $changes[] = [
                            'label' => $target['resource'] . ' · ' . __('settings.mcp.permission_' . $field),
                            'before' => $this->permission($target['before'][$field]),
                            'after' => $this->permission($target['after'][$field]),
                        ];
                    }
                }
            }
        }
        if ($actionKey === 'community_permissions_update') {
            foreach (self::PERMISSION_FIELDS as $field) {
                if (isset($summary['permission_before'][$field], $summary['permission_after'][$field])) {
                    $changes[] = [
                        'label' => __('settings.mcp.permission_' . $field),
                        'before' => $this->permission($summary['permission_before'][$field]),
                        'after' => $this->permission($summary['permission_after'][$field]),
                    ];
                }
            }
        }

        return $changes;
    }

    private function permission(mixed $value): string
    {
        return __('settings.mcp.permission_' . match ($value) {
            true, 'on' => 'on',
            false, 'off' => 'off',
            'admin_add', 'admins' => 'admins',
            'all_member_add', 'anyone' => 'anyone',
            default => 'off',
        });
    }
}
