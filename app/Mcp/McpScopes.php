<?php

declare(strict_types=1);

final class McpScopes
{
    public const CONFIGURE_COMMUNITIES = 'campaigns:communities:configure';
    public const READ_ACCOUNT = 'account:read';
    public const READ_CAMPAIGNS = 'campaigns:read';
    public const READ_CONTACTS = 'contacts:read';
    public const READ_GROUPS = 'groups:read';
    public const READ_CONNECTIONS = 'connections:read';
    public const READ_AUTOMATIONS = 'automations:read';
    public const READ_REPORTS = 'reports:read';
    public const READ_BLOCKLIST = 'blocklist:read';
    public const READ_SCHEDULES = 'schedules:read';
    public const EDIT_CONTACTS = 'contacts:edit';
    public const EDIT_CAMPAIGNS = 'campaigns:edit';
    public const EDIT_CAMPAIGN_MODEL = 'campaigns:model:edit';
    public const EDIT_CAMPAIGN_COVER = 'campaigns:cover:edit';
    public const EDIT_CAMPAIGN_LINKS = 'campaigns:links:edit';
    public const CREATE_CAMPAIGNS = 'campaigns:create';
    public const DELETE_CAMPAIGNS = 'campaigns:delete';
    public const CREATE_CONTACTS = 'contacts:create';
    public const IMPORT_CONTACTS = 'contacts:import';
    public const SYNC_GROUPS = 'groups:sync';
    public const EDIT_GROUP_METADATA = 'groups:metadata:edit';
    public const EDIT_COMMUNITY_PERMISSIONS = 'communities:permissions:edit';
    public const EDIT_GROUP_PHOTO = 'groups:photo:edit';
    public const CREATE_CONTACT_TAGS = 'contacts:tags:create';
    public const BULK_CONTACT_TAGS = 'contacts:tags:bulk';
    public const EDIT_CONTACT_TAGS = 'contacts:tags:edit';
    public const DELETE_CONTACTS = 'contacts:delete';
    public const EDIT_DRAFTS = 'campaigns:drafts:edit';
    public const DELETE_DRAFTS = 'campaigns:drafts:delete';
    public const ACTIVATE_AUTOMATIONS = 'automations:activate';
    public const DEACTIVATE_AUTOMATIONS = 'automations:deactivate';
    public const GENERATE_REPORTS = 'reports:generate';
    public const SYNC_CAMPAIGN_CONTACTS = 'campaigns:contacts:sync';
    public const CONFIGURE_CONTACT_CAPTURE = 'campaigns:contacts:configure';
    public const CONFIGURE_CAMPAIGN_NUMBERS = 'campaigns:numbers:configure';
    public const REMOVE_CAMPAIGN_NUMBER = 'campaigns:numbers:remove';
    public const ADD_CAMPAIGN_NUMBER = 'campaigns:numbers:assign';
    public const CONFIGURE_WELCOME = 'campaigns:welcome:configure';
    public const ACTIVATE_WELCOME = 'campaigns:welcome:activate';
    public const RESCHEDULE_SCHEDULES = 'schedules:reschedule';
    public const EDIT_SCHEDULES = 'schedules:edit';
    public const EDIT_SCHEDULE_ROUTES = 'schedules:routes:edit';
    public const CREATE_SCHEDULES = 'schedules:create';
    public const CANCEL_SCHEDULES = 'schedules:cancel';
    public const UNLINK_COMMUNITIES = 'groups:unlink';
    public const REMOVE_BLOCKLIST = 'blocklist:remove';
    public const ADD_BLOCKLIST = 'blocklist:add';
    public const EDIT_BLOCKLIST = 'blocklist:edit';
    public const PREPARE_POLLS = 'polls:prepare';
    public const SEND_POLLS = 'polls:send';
    public const SEND_COMMUNITY_TEXT = 'campaigns:communities:messages:send';
    public const SEND_GROUP_MESSAGE = 'groups:messages:send';
    public const SEND_CONTACT_MESSAGE = 'contacts:messages:send';
    public const SEND_BROADCASTS = 'campaigns:broadcasts:send';
    public const CREATE_COMMUNITIES = 'campaigns:communities:create';
    public const IMPORT_COMMUNITIES = 'campaigns:communities:import';
    public const CREATE_GROUPS = 'campaigns:groups:create';
    public const IMPORT_GROUPS = 'campaigns:groups:import';

    /** @return list<string> */
    public static function allRead(): array
    {
        return [
            self::READ_ACCOUNT,
            self::READ_CAMPAIGNS,
            self::READ_CONTACTS,
            self::READ_GROUPS,
            self::READ_CONNECTIONS,
            self::READ_AUTOMATIONS,
            self::READ_REPORTS,
            self::READ_BLOCKLIST,
            self::READ_SCHEDULES,
        ];
    }

    /** @return list<string> */
    public static function all(): array
    {
        return [...self::allRead(), self::CONFIGURE_COMMUNITIES, self::EDIT_CAMPAIGN_MODEL, self::CONFIGURE_WELCOME, self::ACTIVATE_WELCOME, self::EDIT_CONTACTS, self::EDIT_CAMPAIGNS, self::EDIT_CAMPAIGN_COVER, self::EDIT_CAMPAIGN_LINKS, self::CREATE_CAMPAIGNS, self::DELETE_CAMPAIGNS, self::CREATE_CONTACTS, self::IMPORT_CONTACTS, self::SYNC_GROUPS, self::EDIT_GROUP_METADATA, self::EDIT_GROUP_PHOTO, self::EDIT_COMMUNITY_PERMISSIONS, self::EDIT_CONTACT_TAGS, self::CREATE_CONTACT_TAGS, self::BULK_CONTACT_TAGS, self::DELETE_CONTACTS, self::EDIT_DRAFTS, self::DELETE_DRAFTS, self::ACTIVATE_AUTOMATIONS, self::DEACTIVATE_AUTOMATIONS, self::GENERATE_REPORTS, self::CONFIGURE_CONTACT_CAPTURE, self::SYNC_CAMPAIGN_CONTACTS, self::CONFIGURE_CAMPAIGN_NUMBERS, self::REMOVE_CAMPAIGN_NUMBER, self::ADD_CAMPAIGN_NUMBER, self::RESCHEDULE_SCHEDULES, self::EDIT_SCHEDULES, self::EDIT_SCHEDULE_ROUTES, self::CREATE_SCHEDULES, self::CANCEL_SCHEDULES, self::UNLINK_COMMUNITIES, self::REMOVE_BLOCKLIST, self::ADD_BLOCKLIST, self::EDIT_BLOCKLIST, self::PREPARE_POLLS, self::SEND_POLLS, self::SEND_COMMUNITY_TEXT, self::SEND_GROUP_MESSAGE, self::SEND_CONTACT_MESSAGE, self::SEND_BROADCASTS, self::CREATE_COMMUNITIES, self::IMPORT_COMMUNITIES, self::CREATE_GROUPS, self::IMPORT_GROUPS];
    }

    /** Escrita começa desabilitada; só é anunciada após liberação controlada. */
    public static function available(): array
    {
        $scopes = self::allRead();
        if (class_exists(Config::class) && Config::bool('MCP_WRITE_COMMUNITY_CONFIGURATION_ENABLED', false)
            && Config::bool('MCP_WRITE_APPROVALS_ENABLED', false)) {
            $scopes[] = self::CONFIGURE_COMMUNITIES;
        }
        if (class_exists(Config::class) && Config::bool('MCP_WRITE_CAMPAIGN_MODEL_ENABLED', false) && Config::bool('MCP_WRITE_APPROVALS_ENABLED', false)) {
            $scopes[] = self::EDIT_CAMPAIGN_MODEL;
        }
        if (class_exists(Config::class) && Config::bool('MCP_WRITE_WELCOME_ENABLED', false)
            && Config::bool('MCP_WRITE_APPROVALS_ENABLED', false)) {
            $scopes[] = self::CONFIGURE_WELCOME;
            if (Config::bool('MCP_WRITE_WELCOME_ACTIVATE_ENABLED', false)) {
                $scopes[] = self::ACTIVATE_WELCOME;
            }
        }
        if (class_exists(Config::class) && Config::bool('MCP_WRITE_CONTACTS_ENABLED', false)) {
            $scopes[] = self::EDIT_CONTACTS;
        }
        if (class_exists(Config::class) && Config::bool('MCP_WRITE_CAMPAIGNS_ENABLED', false)) {
            $scopes[] = self::EDIT_CAMPAIGNS;
        }
        if (class_exists(Config::class) && Config::bool('MCP_WRITE_CAMPAIGN_COVER_ENABLED', false)) {
            $scopes[] = self::EDIT_CAMPAIGN_COVER;
        }
        if (class_exists(Config::class) && Config::bool('MCP_WRITE_CAMPAIGN_LINKS_ENABLED', false)) {
            $scopes[] = self::EDIT_CAMPAIGN_LINKS;
        }
        if (class_exists(Config::class) && Config::bool('MCP_WRITE_CAMPAIGN_CREATE_ENABLED', false)) {
            $scopes[] = self::CREATE_CAMPAIGNS;
        }
        if (class_exists(Config::class) && Config::bool('MCP_WRITE_CAMPAIGN_DELETE_ENABLED', false)
            && Config::bool('MCP_WRITE_APPROVALS_ENABLED', false)) {
            $scopes[] = self::DELETE_CAMPAIGNS;
        }
        if (class_exists(Config::class) && Config::bool('MCP_WRITE_CONTACT_CREATE_ENABLED', false)
            && Config::bool('MCP_WRITE_CONTACTS_ENABLED', false)) {
            $scopes[] = self::CREATE_CONTACTS;
        }
        if (class_exists(Config::class) && Config::bool('MCP_WRITE_CONTACT_IMPORT_ENABLED', false)
            && Config::bool('MCP_WRITE_CONTACT_CREATE_ENABLED', false)
            && Config::bool('MCP_WRITE_CONTACTS_ENABLED', false)
            && Config::bool('MCP_WRITE_APPROVALS_ENABLED', false)) {
            $scopes[] = self::IMPORT_CONTACTS;
        }
        if (class_exists(Config::class) && Config::bool('MCP_WRITE_GROUP_SYNC_ENABLED', false)) {
            $scopes[] = self::SYNC_GROUPS;
        }
        if (class_exists(Config::class) && Config::bool('MCP_WRITE_GROUP_METADATA_ENABLED', false)) {
            $scopes[] = self::EDIT_GROUP_METADATA;
        }
        if (class_exists(Config::class) && Config::bool('MCP_WRITE_GROUP_PHOTO_ENABLED', false)
            && Config::bool('MCP_WRITE_APPROVALS_ENABLED', false)) {
            $scopes[] = self::EDIT_GROUP_PHOTO;
        }
        if (class_exists(Config::class) && Config::bool('MCP_WRITE_COMMUNITY_PERMISSIONS_ENABLED', false)
            && Config::bool('MCP_WRITE_APPROVALS_ENABLED', false)) {
            $scopes[] = self::EDIT_COMMUNITY_PERMISSIONS;
        }
        if (class_exists(Config::class) && Config::bool('MCP_WRITE_TAG_CREATE_ENABLED', false)) {
            $scopes[] = self::CREATE_CONTACT_TAGS;
        }
        if (class_exists(Config::class) && Config::bool('MCP_WRITE_TAG_BULK_ENABLED', false)
            && Config::bool('MCP_WRITE_APPROVALS_ENABLED', false)) {
            $scopes[] = self::BULK_CONTACT_TAGS;
        }
        if (class_exists(Config::class) && Config::bool('MCP_WRITE_CONTACT_SYNC_ENABLED', false)
            && Config::bool('MCP_WRITE_APPROVALS_ENABLED', false)) {
            $scopes[] = self::SYNC_CAMPAIGN_CONTACTS;
        }
        if (class_exists(Config::class) && Config::bool('MCP_WRITE_CONTACT_TAGS_ENABLED', false)) {
            $scopes[] = self::EDIT_CONTACT_TAGS;
        }
        if (class_exists(Config::class) && Config::bool('MCP_WRITE_CONTACT_DELETE_ENABLED', false)
            && Config::bool('MCP_WRITE_APPROVALS_ENABLED', false)) {
            $scopes[] = self::DELETE_CONTACTS;
        }
        if (class_exists(Config::class) && Config::bool('MCP_WRITE_DRAFTS_ENABLED', false)) {
            $scopes[] = self::EDIT_DRAFTS;
        }
        if (class_exists(Config::class) && Config::bool('MCP_WRITE_DRAFT_DELETE_ENABLED', false)) {
            $scopes[] = self::DELETE_DRAFTS;
        }
        if (class_exists(Config::class) && Config::bool('MCP_WRITE_AUTOMATIONS_ENABLED', false)) {
            if (Config::bool('MCP_WRITE_APPROVALS_ENABLED', false)) {
                $scopes[] = self::ACTIVATE_AUTOMATIONS;
            }
            $scopes[] = self::DEACTIVATE_AUTOMATIONS;
        }
        if (class_exists(Config::class) && Config::bool('MCP_WRITE_REPORTS_ENABLED', false)) {
            $scopes[] = self::GENERATE_REPORTS;
        }
        if (class_exists(Config::class) && Config::bool('MCP_WRITE_CONTACT_CAPTURE_ENABLED', false)) {
            $scopes[] = self::CONFIGURE_CONTACT_CAPTURE;
        }
        if (class_exists(Config::class) && Config::bool('MCP_WRITE_CAMPAIGN_NUMBERS_ENABLED', false)) {
            $scopes[] = self::CONFIGURE_CAMPAIGN_NUMBERS;
        }
        if (class_exists(Config::class) && Config::bool('MCP_WRITE_CAMPAIGN_NUMBER_REMOVE_ENABLED', false)
            && Config::bool('MCP_WRITE_APPROVALS_ENABLED', false)) {
            $scopes[] = self::REMOVE_CAMPAIGN_NUMBER;
        }
        if (class_exists(Config::class) && Config::bool('MCP_WRITE_CAMPAIGN_NUMBER_ASSIGN_ENABLED', false)
            && Config::bool('MCP_WRITE_APPROVALS_ENABLED', false)) {
            $scopes[] = self::ADD_CAMPAIGN_NUMBER;
        }
        if (class_exists(Config::class) && Config::bool('MCP_WRITE_SCHEDULES_ENABLED', false)
            && Config::bool('MCP_WRITE_APPROVALS_ENABLED', false)) {
            $scopes[] = self::RESCHEDULE_SCHEDULES;
        }
        if (class_exists(Config::class) && Config::bool('MCP_WRITE_SCHEDULE_EDIT_ENABLED', false)
            && Config::bool('MCP_WRITE_APPROVALS_ENABLED', false)) {
            $scopes[] = self::EDIT_SCHEDULES;
        }
        if (class_exists(Config::class) && Config::bool('MCP_WRITE_SCHEDULE_ROUTING_ENABLED', false)
            && Config::bool('MCP_WRITE_APPROVALS_ENABLED', false)) {
            $scopes[] = self::EDIT_SCHEDULE_ROUTES;
        }
        if (class_exists(Config::class) && Config::bool('MCP_WRITE_SCHEDULE_CREATE_ENABLED', false)
            && Config::bool('MCP_WRITE_APPROVALS_ENABLED', false)) {
            $scopes[] = self::CREATE_SCHEDULES;
        }
        if (class_exists(Config::class) && Config::bool('MCP_WRITE_SCHEDULE_CANCEL_ENABLED', false)
            && Config::bool('MCP_WRITE_APPROVALS_ENABLED', false)) {
            $scopes[] = self::CANCEL_SCHEDULES;
        }
        if (class_exists(Config::class) && Config::bool('MCP_WRITE_COMMUNITY_UNLINK_ENABLED', false)
            && Config::bool('MCP_WRITE_APPROVALS_ENABLED', false)) {
            $scopes[] = self::UNLINK_COMMUNITIES;
        }
        if (class_exists(Config::class) && Config::bool('MCP_WRITE_BLOCKLIST_REMOVE_ENABLED', false)
            && Config::bool('MCP_WRITE_APPROVALS_ENABLED', false)) {
            $scopes[] = self::REMOVE_BLOCKLIST;
        }
        if (class_exists(Config::class) && Config::bool('MCP_WRITE_BLOCKLIST_ADD_ENABLED', false)
            && Config::bool('MCP_WRITE_APPROVALS_ENABLED', false)) {
            $scopes[] = self::ADD_BLOCKLIST;
        }
        if (class_exists(Config::class) && Config::bool('MCP_WRITE_BLOCKLIST_EDIT_ENABLED', false)) {
            $scopes[] = self::EDIT_BLOCKLIST;
        }
        if (class_exists(Config::class) && Config::bool('MCP_WRITE_POLLS_PREPARE_ENABLED', false)) {
            $scopes[] = self::PREPARE_POLLS;
        }
        if (class_exists(Config::class) && Config::bool('MCP_WRITE_POLLS_SEND_ENABLED', false)
            && Config::bool('MCP_WRITE_APPROVALS_ENABLED', false)) {
            $scopes[] = self::SEND_POLLS;
        }
        if (class_exists(Config::class) && Config::bool('MCP_WRITE_COMMUNITY_TEXT_SEND_ENABLED', false)
            && Config::bool('MCP_WRITE_APPROVALS_ENABLED', false)) {
            $scopes[] = self::SEND_COMMUNITY_TEXT;
        }
        if (class_exists(Config::class) && Config::bool('MCP_WRITE_GROUP_MESSAGE_ENABLED', false)
            && Config::bool('MCP_WRITE_APPROVALS_ENABLED', false)) {
            $scopes[] = self::SEND_GROUP_MESSAGE;
        }
        if (class_exists(Config::class) && Config::bool('MCP_WRITE_CONTACT_MESSAGE_ENABLED', false)
            && Config::bool('MCP_WRITE_APPROVALS_ENABLED', false)) {
            $scopes[] = self::SEND_CONTACT_MESSAGE;
        }
        if (class_exists(Config::class) && Config::bool('MCP_WRITE_BROADCAST_SEND_ENABLED', false)
            && Config::bool('MCP_WRITE_APPROVALS_ENABLED', false)) {
            $scopes[] = self::SEND_BROADCASTS;
        }
        if (class_exists(Config::class) && Config::bool('MCP_WRITE_COMMUNITY_CREATE_ENABLED', false)
            && Config::bool('MCP_WRITE_APPROVALS_ENABLED', false)) {
            $scopes[] = self::CREATE_COMMUNITIES;
        }
        if (class_exists(Config::class) && Config::bool('MCP_WRITE_COMMUNITY_IMPORT_ENABLED', false)
            && Config::bool('MCP_WRITE_APPROVALS_ENABLED', false)) {
            $scopes[] = self::IMPORT_COMMUNITIES;
        }
        if (class_exists(Config::class) && Config::bool('MCP_WRITE_GROUP_CREATE_ENABLED', false)
            && Config::bool('MCP_WRITE_APPROVALS_ENABLED', false)) {
            $scopes[] = self::CREATE_GROUPS;
        }
        if (class_exists(Config::class) && Config::bool('MCP_WRITE_GROUP_IMPORT_ENABLED', false)
            && Config::bool('MCP_WRITE_APPROVALS_ENABLED', false)) {
            $scopes[] = self::IMPORT_GROUPS;
        }
        return $scopes;
    }

    public static function writeEnabled(): bool
    {
        return array_diff(self::available(), self::allRead()) !== [];
    }

    public static function isWrite(string $scope): bool
    {
        if ($scope === self::CONFIGURE_COMMUNITIES) {
            return true;
        }
        if (in_array($scope, [self::CONFIGURE_WELCOME,self::ACTIVATE_WELCOME], true)) {
            return true;
        }
        if ($scope === self::EDIT_CAMPAIGN_COVER) {
            return true;
        }
        return in_array($scope, [self::EDIT_CONTACTS, self::EDIT_CAMPAIGNS, self::EDIT_CAMPAIGN_LINKS, self::CREATE_CAMPAIGNS, self::DELETE_CAMPAIGNS, self::CREATE_CONTACTS, self::IMPORT_CONTACTS, self::SYNC_GROUPS, self::EDIT_GROUP_METADATA, self::EDIT_GROUP_PHOTO, self::EDIT_COMMUNITY_PERMISSIONS, self::EDIT_CONTACT_TAGS, self::CREATE_CONTACT_TAGS, self::BULK_CONTACT_TAGS, self::DELETE_CONTACTS, self::DELETE_DRAFTS, self::EDIT_DRAFTS, self::ACTIVATE_AUTOMATIONS, self::DEACTIVATE_AUTOMATIONS, self::GENERATE_REPORTS, self::CONFIGURE_CONTACT_CAPTURE, self::SYNC_CAMPAIGN_CONTACTS, self::CONFIGURE_CAMPAIGN_NUMBERS, self::REMOVE_CAMPAIGN_NUMBER, self::ADD_CAMPAIGN_NUMBER, self::RESCHEDULE_SCHEDULES, self::EDIT_SCHEDULES, self::EDIT_SCHEDULE_ROUTES, self::CREATE_SCHEDULES, self::CANCEL_SCHEDULES, self::UNLINK_COMMUNITIES, self::REMOVE_BLOCKLIST, self::ADD_BLOCKLIST, self::EDIT_BLOCKLIST, self::PREPARE_POLLS, self::SEND_POLLS, self::SEND_COMMUNITY_TEXT, self::SEND_GROUP_MESSAGE, self::SEND_CONTACT_MESSAGE, self::SEND_BROADCASTS, self::CREATE_COMMUNITIES, self::IMPORT_COMMUNITIES, self::CREATE_GROUPS, self::IMPORT_GROUPS], true);
    }

    /** @param list<string> $scopes @return list<string> */
    public static function validate(array $scopes): array
    {
        foreach ($scopes as $scope) {
            if (!is_string($scope)) {
                throw new InvalidArgumentException('Permissões MCP inválidas.');
            }
        }
        $scopes = array_values(array_unique($scopes));
        if ($scopes === [] || array_diff($scopes, self::available()) !== []) {
            throw new InvalidArgumentException('Permissões MCP inválidas.');
        }
        return $scopes;
    }

    public static function labelKey(string $scope): string
    {
        return match ($scope) {
            self::CONFIGURE_WELCOME => 'settings.mcp.scope_welcome_configure',
            self::ACTIVATE_WELCOME => 'settings.mcp.scope_welcome_activate',
            self::READ_ACCOUNT => 'settings.mcp.scope_account',
            self::READ_CAMPAIGNS => 'settings.mcp.scope_campaigns',
            self::READ_CONTACTS => 'settings.mcp.scope_contacts',
            self::READ_GROUPS => 'settings.mcp.scope_groups',
            self::READ_CONNECTIONS => 'settings.mcp.scope_connections',
            self::READ_AUTOMATIONS => 'settings.mcp.scope_automations',
            self::READ_REPORTS => 'settings.mcp.scope_reports',
            self::READ_BLOCKLIST => 'settings.mcp.scope_blocklist',
            self::READ_SCHEDULES => 'settings.mcp.scope_schedules',
            self::EDIT_CONTACTS => 'settings.mcp.scope_contacts_edit',
            self::EDIT_CAMPAIGNS => 'settings.mcp.scope_campaigns_edit',
            self::EDIT_CAMPAIGN_MODEL => 'settings.mcp.scope_campaign_model',
            self::EDIT_CAMPAIGN_COVER => 'settings.mcp.scope_campaign_cover_edit',
            self::EDIT_CAMPAIGN_LINKS => 'settings.mcp.scope_campaign_links_edit',
            self::CREATE_CAMPAIGNS => 'settings.mcp.scope_campaigns_create',
            self::DELETE_CAMPAIGNS => 'settings.mcp.scope_campaigns_delete',
            self::CREATE_CONTACTS => 'settings.mcp.scope_contacts_create',
            self::IMPORT_CONTACTS => 'settings.mcp.scope_contacts_import',
            self::SYNC_GROUPS => 'settings.mcp.scope_groups_sync',
            self::EDIT_GROUP_METADATA => 'settings.mcp.scope_group_metadata_edit',
            self::CONFIGURE_COMMUNITIES => 'settings.mcp.scope_community_configuration',
            self::EDIT_COMMUNITY_PERMISSIONS => 'settings.mcp.scope_community_permissions_edit',
            self::EDIT_GROUP_PHOTO => 'settings.mcp.scope_group_photo_edit',
            self::EDIT_CONTACT_TAGS => 'settings.mcp.scope_contact_tags_edit',
            self::CREATE_CONTACT_TAGS => 'settings.mcp.scope_tag_create',
            self::BULK_CONTACT_TAGS => 'settings.mcp.scope_tag_bulk',
            self::DELETE_CONTACTS => 'settings.mcp.scope_contacts_delete',
            self::EDIT_DRAFTS => 'settings.mcp.scope_drafts_edit',
            self::DELETE_DRAFTS => 'settings.mcp.scope_drafts_delete',
            self::ACTIVATE_AUTOMATIONS => 'settings.mcp.scope_automations_activate',
            self::DEACTIVATE_AUTOMATIONS => 'settings.mcp.scope_automations_deactivate',
            self::GENERATE_REPORTS => 'settings.mcp.scope_reports_generate',
            self::CONFIGURE_CONTACT_CAPTURE => 'settings.mcp.scope_contact_capture_configure',
            self::SYNC_CAMPAIGN_CONTACTS => 'settings.mcp.scope_contact_sync',
            self::CONFIGURE_CAMPAIGN_NUMBERS => 'settings.mcp.scope_campaign_numbers_configure',
            self::REMOVE_CAMPAIGN_NUMBER => 'settings.mcp.scope_campaign_number_remove',
            self::ADD_CAMPAIGN_NUMBER => 'settings.mcp.scope_campaign_number_assign',
            self::RESCHEDULE_SCHEDULES => 'settings.mcp.scope_schedules_reschedule',
            self::EDIT_SCHEDULES => 'settings.mcp.scope_schedules_edit',
            self::EDIT_SCHEDULE_ROUTES => 'settings.mcp.scope_schedules_routes_edit',
            self::CREATE_SCHEDULES => 'settings.mcp.scope_schedules_create',
            self::CANCEL_SCHEDULES => 'settings.mcp.scope_schedules_cancel',
            self::UNLINK_COMMUNITIES => 'settings.mcp.scope_communities_unlink',
            self::REMOVE_BLOCKLIST => 'settings.mcp.scope_blocklist_remove',
            self::ADD_BLOCKLIST => 'settings.mcp.scope_blocklist_add',
            self::EDIT_BLOCKLIST => 'settings.mcp.scope_blocklist_edit',
            self::PREPARE_POLLS => 'settings.mcp.scope_polls_prepare',
            self::SEND_POLLS => 'settings.mcp.scope_polls_send',
            self::SEND_COMMUNITY_TEXT => 'settings.mcp.scope_community_text_send',
            self::SEND_GROUP_MESSAGE => 'settings.mcp.scope_group_message_send',
            self::SEND_CONTACT_MESSAGE => 'settings.mcp.scope_contact_message_send',
            self::SEND_BROADCASTS => 'settings.mcp.scope_broadcast_send',
            self::CREATE_COMMUNITIES => 'settings.mcp.scope_communities_create',
            self::IMPORT_COMMUNITIES => 'settings.mcp.scope_communities_import',
            self::CREATE_GROUPS => 'settings.mcp.scope_groups_create',
            self::IMPORT_GROUPS => 'settings.mcp.scope_groups_import',
            default => throw new InvalidArgumentException('Permissão MCP desconhecida.'),
        };
    }

    public static function descriptionKey(string $scope): string
    {
        return match ($scope) {
            self::CONFIGURE_WELCOME => 'settings.mcp.scope_welcome_configure_description',
            self::ACTIVATE_WELCOME => 'settings.mcp.scope_welcome_activate_description',
            self::READ_ACCOUNT => 'settings.mcp.scope_account_description',
            self::READ_CAMPAIGNS => 'settings.mcp.scope_campaigns_description',
            self::READ_CONTACTS => 'settings.mcp.scope_contacts_description',
            self::READ_GROUPS => 'settings.mcp.scope_groups_description',
            self::READ_CONNECTIONS => 'settings.mcp.scope_connections_description',
            self::READ_AUTOMATIONS => 'settings.mcp.scope_automations_description',
            self::READ_REPORTS => 'settings.mcp.scope_reports_description',
            self::READ_BLOCKLIST => 'settings.mcp.scope_blocklist_description',
            self::READ_SCHEDULES => 'settings.mcp.scope_schedules_description',
            self::EDIT_CONTACTS => 'settings.mcp.scope_contacts_edit_description',
            self::EDIT_CAMPAIGNS => 'settings.mcp.scope_campaigns_edit_description',
            self::EDIT_CAMPAIGN_MODEL => 'settings.mcp.scope_campaign_model_description',
            self::EDIT_CAMPAIGN_COVER => 'settings.mcp.scope_campaign_cover_edit_description',
            self::EDIT_CAMPAIGN_LINKS => 'settings.mcp.scope_campaign_links_edit_description',
            self::CREATE_CAMPAIGNS => 'settings.mcp.scope_campaigns_create_description',
            self::DELETE_CAMPAIGNS => 'settings.mcp.scope_campaigns_delete_description',
            self::CREATE_CONTACTS => 'settings.mcp.scope_contacts_create_description',
            self::IMPORT_CONTACTS => 'settings.mcp.scope_contacts_import_description',
            self::SYNC_GROUPS => 'settings.mcp.scope_groups_sync_description',
            self::EDIT_GROUP_METADATA => 'settings.mcp.scope_group_metadata_edit_description',
            self::CONFIGURE_COMMUNITIES => 'settings.mcp.scope_community_configuration_description',
            self::EDIT_COMMUNITY_PERMISSIONS => 'settings.mcp.scope_community_permissions_edit_description',
            self::EDIT_GROUP_PHOTO => 'settings.mcp.scope_group_photo_edit_description',
            self::EDIT_CONTACT_TAGS => 'settings.mcp.scope_contact_tags_edit_description',
            self::CREATE_CONTACT_TAGS => 'settings.mcp.scope_tag_create_description',
            self::BULK_CONTACT_TAGS => 'settings.mcp.scope_tag_bulk_description',
            self::DELETE_CONTACTS => 'settings.mcp.scope_contacts_delete_description',
            self::EDIT_DRAFTS => 'settings.mcp.scope_drafts_edit_description',
            self::DELETE_DRAFTS => 'settings.mcp.scope_drafts_delete_description',
            self::ACTIVATE_AUTOMATIONS => 'settings.mcp.scope_automations_activate_description',
            self::DEACTIVATE_AUTOMATIONS => 'settings.mcp.scope_automations_deactivate_description',
            self::GENERATE_REPORTS => 'settings.mcp.scope_reports_generate_description',
            self::CONFIGURE_CONTACT_CAPTURE => 'settings.mcp.scope_contact_capture_configure_description',
            self::SYNC_CAMPAIGN_CONTACTS => 'settings.mcp.scope_contact_sync_description',
            self::CONFIGURE_CAMPAIGN_NUMBERS => 'settings.mcp.scope_campaign_numbers_configure_description',
            self::REMOVE_CAMPAIGN_NUMBER => 'settings.mcp.scope_campaign_number_remove_description',
            self::ADD_CAMPAIGN_NUMBER => 'settings.mcp.scope_campaign_number_assign_description',
            self::RESCHEDULE_SCHEDULES => 'settings.mcp.scope_schedules_reschedule_description',
            self::EDIT_SCHEDULES => 'settings.mcp.scope_schedules_edit_description',
            self::EDIT_SCHEDULE_ROUTES => 'settings.mcp.scope_schedules_routes_edit_description',
            self::CREATE_SCHEDULES => 'settings.mcp.scope_schedules_create_description',
            self::CANCEL_SCHEDULES => 'settings.mcp.scope_schedules_cancel_description',
            self::UNLINK_COMMUNITIES => 'settings.mcp.scope_communities_unlink_description',
            self::REMOVE_BLOCKLIST => 'settings.mcp.scope_blocklist_remove_description',
            self::ADD_BLOCKLIST => 'settings.mcp.scope_blocklist_add_description',
            self::EDIT_BLOCKLIST => 'settings.mcp.scope_blocklist_edit_description',
            self::PREPARE_POLLS => 'settings.mcp.scope_polls_prepare_description',
            self::SEND_POLLS => 'settings.mcp.scope_polls_send_description',
            self::SEND_COMMUNITY_TEXT => 'settings.mcp.scope_community_text_send_description',
            self::SEND_GROUP_MESSAGE => 'settings.mcp.scope_group_message_send_description',
            self::SEND_CONTACT_MESSAGE => 'settings.mcp.scope_contact_message_send_description',
            self::SEND_BROADCASTS => 'settings.mcp.scope_broadcast_send_description',
            self::CREATE_COMMUNITIES => 'settings.mcp.scope_communities_create_description',
            self::IMPORT_COMMUNITIES => 'settings.mcp.scope_communities_import_description',
            self::CREATE_GROUPS => 'settings.mcp.scope_groups_create_description',
            self::IMPORT_GROUPS => 'settings.mcp.scope_groups_import_description',
            default => throw new InvalidArgumentException('Permissão MCP desconhecida.'),
        };
    }

    public static function iconPath(string $scope): string
    {
        self::labelKey($scope); // Reject unknown permissions.
        $calendar = 'M8 3v4m8-4v4M4 10h16M6 5h12a2 2 0 0 1 2 2v12a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V7a2 2 0 0 1 2-2';
        $people = 'M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2M9 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8m13 10v-2a4 4 0 0 0-3-3.87M16 3.13a4 4 0 0 1 0 7.75';
        $settings = 'M4 7h16M4 17h16M8 4v6m8 4v6';
        $image = 'M6 3h12a3 3 0 0 1 3 3v12a3 3 0 0 1-3 3H6a3 3 0 0 1-3-3V6a3 3 0 0 1 3-3m-3 13 5-5 4 4 3-3 6 6M8 7h.01';
        $message = 'M21 11.5a8.4 8.4 0 0 1-.9 3.8 8.5 8.5 0 0 1-7.6 4.7 8.4 8.4 0 0 1-3.8-.9L3 21l1.9-5.7a8.4 8.4 0 0 1-.9-3.8 8.5 8.5 0 0 1 4.7-7.6 8.4 8.4 0 0 1 3.8-.9h.5a8.5 8.5 0 0 1 8 8v.5M8 10h8m-8 4h5';
        return match (true) {
            $scope === self::CREATE_SCHEDULES => $calendar . 'M9 15h6m-3-3v6',
            $scope === self::CANCEL_SCHEDULES => $calendar . 'm9 13 6 6m0-6-6 6',
            str_starts_with($scope, 'schedules:') => $calendar . 'M12 13v3l2 1',
            $scope === self::READ_SCHEDULES => $calendar . 'M8 14h.01M12 14h.01M16 14h.01',
            str_contains($scope, 'photo') || str_contains($scope, 'cover') || str_contains($scope, 'model') => $image,
            str_contains($scope, 'delete') => 'M3 6h18M9 6V4h6v2M5 6l1 14h12l1-14M10 10v6m4-6v6',
            str_starts_with($scope, 'blocklist:') => 'M12 3 4 6v5c0 5 3.4 8.5 8 10 4.6-1.5 8-5 8-10V6l-8-3m-3 8 6 6m0-6-6 6',
            str_contains($scope, 'tags') => 'M20 13 11 4H4v7l9 9a2 2 0 0 0 3 0l4-4a2 2 0 0 0 0-3M7.5 7.5h.01',
            str_contains($scope, 'sync') => 'M20 7v5h-5M4 17v-5h5M6.1 6.1A8 8 0 0 1 20 12M4 12a8 8 0 0 0 13.9 5.9',
            str_contains($scope, 'welcome') || str_contains($scope, 'messages') => $message,
            str_contains($scope, 'numbers') || str_contains($scope, 'connections') => 'M8 2h8a2 2 0 0 1 2 2v16a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2m2 3h4m-2 13h.01',
            str_contains($scope, 'configure') || str_contains($scope, 'permissions') => $settings,
            str_contains($scope, 'links') => 'M10 13a5 5 0 0 0 7.1 0l3-3a5 5 0 0 0-7.1-7.1l-1.7 1.7M14 11a5 5 0 0 0-7.1 0l-3 3a5 5 0 0 0 7.1 7.1l1.7-1.7',
            str_contains($scope, 'automations') => 'M12 3v7m-7 4v-4h14v4M3 14h4v7H3zm14 0h4v7h-4zM10 3h4v4h-4z',
            str_contains($scope, 'reports') => 'M6 3h9l4 4v14H5V4a1 1 0 0 1 1-1m9 0v5h4M8 17v-3m4 3v-6m4 6v-4',
            str_contains($scope, 'polls') => 'M5 4h14a1 1 0 0 1 1 1v14a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1V5a1 1 0 0 1 1-1m3 12v-4m4 4V8m4 8v-6',
            str_contains($scope, 'drafts') => 'M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8l-6-6m0-6v6h6M8 13h8m-8 4h5',
            str_contains($scope, 'groups') || str_contains($scope, 'communities') || str_contains($scope, 'contacts') => $people,
            str_contains($scope, 'campaigns') => 'M3 10v4h4l11 5V5L7 10H3m4 4 2 7h3l-2-6m11-7a6 6 0 0 1 0 8',
            default => 'M4 21V5a2 2 0 0 1 2-2h12a2 2 0 0 1 2 2v16M8 7h2m4 0h2M8 11h2m4 0h2m-6 10v-6h4v6',
        };
    }
}
