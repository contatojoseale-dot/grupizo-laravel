<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::create('mcp_authorizations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->integer('user_session_version');
            $table->text('oauth_client_id');
            $table->string('client_name', 200);
            $table->text('client_uri')->nullable();
            $table->text('scopes_json');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('revoked_at')->nullable();
            $table->index(['user_id', 'created_at'], 'mcp_authorizations_user_created_idx');
        });

        Schema::create('mcp_authorization_clients', function (Blueprint $table): void {
            $table->foreignId('authorization_id')->constrained('mcp_authorizations')->cascadeOnDelete();
            $table->foreignId('client_id')->constrained('clients')->cascadeOnDelete();
            $table->primary(['authorization_id', 'client_id']);
        });

        Schema::create('mcp_oauth_auth_codes', function (Blueprint $table): void {
            $table->string('id', 128)->primary();
            $table->foreignId('authorization_id')->constrained('mcp_authorizations')->cascadeOnDelete();
            $table->timestampTz('expires_at')->index('mcp_oauth_auth_codes_expiry_idx');
            $table->timestampTz('revoked_at')->nullable();
        });

        Schema::create('mcp_oauth_access_tokens', function (Blueprint $table): void {
            $table->string('id', 128)->primary();
            $table->foreignId('authorization_id')->constrained('mcp_authorizations')->cascadeOnDelete();
            $table->timestampTz('expires_at')->index('mcp_oauth_access_tokens_expiry_idx');
            $table->timestampTz('revoked_at')->nullable();
            $table->index(['authorization_id', 'expires_at'], 'mcp_oauth_access_tokens_authorization_idx');
        });

        Schema::create('mcp_write_idempotency', function (Blueprint $table): void {
            $table->foreignId('authorization_id')->constrained('mcp_authorizations')->cascadeOnDelete();
            $table->foreignId('client_id')->constrained('clients')->cascadeOnDelete();
            $table->string('tool_name', 80);
            $table->string('idempotency_key', 128);
            $table->char('params_sha256', 64);
            $table->text('result_json')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->primary(['authorization_id', 'client_id', 'tool_name', 'idempotency_key'], 'mcp_write_idempotency_primary');
        });

        Schema::create('mcp_operation_approvals', function (Blueprint $table): void {
            $table->string('id', 48)->primary();
            $table->foreignId('authorization_id')->constrained('mcp_authorizations')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('client_id')->constrained('clients')->cascadeOnDelete();
            $table->string('scope', 80);
            $table->string('tool_name', 80);
            $table->char('params_sha256', 64);
            $table->text('summary_json');
            $table->string('status', 16)->default('pending');
            $table->bigInteger('expires_at_epoch');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('decided_at')->nullable();
            $table->timestampTz('consumed_at')->nullable();
            $table->index(['user_id', 'status', 'expires_at_epoch'], 'mcp_operation_approvals_user_pending_idx');
        });

        Schema::create('mcp_approved_executions', function (Blueprint $table): void {
            $table->string('approval_id', 48)->primary();
            $table->foreignId('campaign_id')->nullable()->constrained('campaigns');
            $table->string('entity_jid', 128)->nullable();
            $table->text('arguments_json');
            $table->char('arguments_sha256', 64);
            $table->string('status', 24)->default('awaiting_approval');
            $table->text('result_json')->nullable();
            $table->string('error_code', 80)->nullable();
            $table->text('error_message')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
            $table->foreign('approval_id')->references('id')->on('mcp_operation_approvals');
            $table->index(['status', 'updated_at'], 'mcp_approved_executions_pending_idx');
        });

        Schema::create('mcp_content_assets', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('authorization_id')->constrained('mcp_authorizations');
            $table->foreignId('user_id')->constrained('users');
            $table->foreignId('client_id')->constrained('clients');
            $table->string('kind', 16);
            $table->string('purpose', 16);
            $table->string('mime_type', 96);
            $table->char('content_sha256', 64);
            $table->text('storage_path');
            $table->bigInteger('byte_size');
            $table->timestampTz('created_at')->useCurrent();
            $table->index(['authorization_id', 'client_id', 'id'], 'mcp_content_assets_owner_idx');
        });

        Schema::create('mcp_schedule_cancellations', function (Blueprint $table): void {
            $table->string('approval_id', 80)->primary();
            $table->foreignId('authorization_id')->constrained('mcp_authorizations');
            $table->foreignId('user_id')->constrained('users');
            $table->foreignId('client_id')->constrained('clients');
            $table->foreignId('campaign_id')->constrained('campaigns');
            $table->string('schedule_type', 20);
            $table->bigInteger('schedule_id');
            $table->string('connection_id', 64);
            $table->string('connector_job_id', 36);
            $table->string('expected_scheduled_for', 32);
            $table->string('status', 24)->default('pending');
            $table->string('connector_status', 32)->nullable();
            $table->integer('attempts')->default(0);
            $table->string('last_error', 300)->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
            $table->unique(['schedule_type', 'schedule_id'], 'mcp_schedule_cancellations_schedule_unique');
            $table->unique(['connection_id', 'connector_job_id'], 'mcp_schedule_cancellations_job_unique');
            $table->index(['status', 'updated_at'], 'mcp_schedule_cancellations_pending_idx');
        });

        Schema::create('mcp_blocklist_adds', function (Blueprint $table): void {
            $table->string('approval_id', 80)->primary();
            $table->foreignId('authorization_id')->constrained('mcp_authorizations');
            $table->foreignId('user_id')->constrained('users');
            $table->bigInteger('entry_id');
            $table->string('phone_normalized', 32);
            $table->char('params_sha256', 64);
            $table->jsonb('connection_ids_json');
            $table->string('enforcement_status', 32)->default('pending');
            $table->string('connector_job_id', 80)->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
            $table->foreign('approval_id')->references('id')->on('mcp_operation_approvals');
        });

        Schema::create('mcp_schedule_creations', function (Blueprint $table): void {
            $table->string('approval_id', 80)->primary();
            $table->foreignId('authorization_id')->constrained('mcp_authorizations');
            $table->foreignId('user_id')->constrained('users');
            $table->foreignId('client_id')->constrained('clients');
            $table->foreignId('campaign_id')->constrained('campaigns');
            $table->bigInteger('broadcast_id')->unique('mcp_schedule_creations_broadcast_unique');
            $table->char('params_sha256', 64);
            $table->string('operation_id', 128)->unique('mcp_schedule_creations_operation_unique');
            $table->string('connection_id', 64)->nullable();
            $table->jsonb('routes_json')->nullable();
            $table->text('content_json')->nullable();
            $table->string('status', 32)->default('pending_routing');
            $table->string('connector_job_id', 80)->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
            $table->foreign('approval_id')->references('id')->on('mcp_operation_approvals');
            $table->index(['status', 'updated_at'], 'mcp_schedule_creations_pending_idx');
        });

        Schema::create('mcp_schedule_edits', function (Blueprint $table): void {
            $table->string('approval_id', 80)->primary();
            $table->foreignId('authorization_id')->constrained('mcp_authorizations');
            $table->foreignId('user_id')->constrained('users');
            $table->foreignId('client_id')->constrained('clients');
            $table->foreignId('campaign_id')->constrained('campaigns');
            $table->bigInteger('schedule_id');
            $table->string('connection_id', 64);
            $table->string('connector_job_id', 80);
            $table->string('operation_id', 80)->unique('mcp_schedule_edits_operation_unique');
            $table->char('params_sha256', 64);
            $table->string('expected_scheduled_for', 32);
            $table->char('expected_message_sha256', 64);
            $table->boolean('expected_disable_replies');
            $table->integer('expected_revision');
            $table->text('expected_content_json')->nullable();
            $table->string('new_scheduled_for', 32);
            $table->text('new_message');
            $table->text('new_content_json')->nullable();
            $table->boolean('disable_replies');
            $table->string('status', 32)->default('pending');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
            $table->foreign('approval_id')->references('id')->on('mcp_operation_approvals');
            $table->index(['connection_id', 'connector_job_id', 'status'], 'mcp_schedule_edits_guard_idx');
            $table->index(['status', 'updated_at'], 'mcp_schedule_edits_pending_idx');
        });

        Schema::create('mcp_schedule_route_edits', function (Blueprint $table): void {
            $table->string('approval_id', 80)->primary();
            $table->foreignId('authorization_id')->constrained('mcp_authorizations');
            $table->foreignId('user_id')->constrained('users');
            $table->foreignId('client_id')->constrained('clients');
            $table->foreignId('campaign_id')->constrained('campaigns');
            $table->bigInteger('schedule_id');
            $table->string('connection_id', 64);
            $table->string('connector_job_id', 80);
            $table->string('operation_id', 80)->unique('mcp_schedule_route_edits_operation_unique');
            $table->char('params_sha256', 64);
            $table->integer('expected_revision');
            $table->string('expected_scheduled_for', 32);
            $table->char('expected_message_sha256', 64);
            $table->boolean('expected_disable_replies');
            $table->char('expected_targets_sha256', 64);
            $table->text('expected_content_json')->nullable();
            $table->text('new_targets_json');
            $table->string('status', 32)->default('pending');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
            $table->foreign('approval_id')->references('id')->on('mcp_operation_approvals');
            $table->index(['connection_id', 'connector_job_id', 'status'], 'mcp_schedule_route_edits_guard_idx');
            $table->index(['status', 'updated_at'], 'mcp_schedule_route_edits_pending_idx');
        });

        Schema::create('mcp_schedule_reschedulings', function (Blueprint $table): void {
            $table->string('approval_id', 80)->primary();
            $table->foreignId('authorization_id')->constrained('mcp_authorizations');
            $table->foreignId('user_id')->constrained('users');
            $table->foreignId('client_id')->constrained('clients');
            $table->foreignId('campaign_id')->constrained('campaigns');
            $table->bigInteger('schedule_id');
            $table->string('schedule_type', 20);
            $table->string('connection_id', 64);
            $table->string('connector_job_id', 80);
            $table->string('operation_id', 80)->unique('mcp_schedule_reschedulings_operation_unique');
            $table->char('params_sha256', 64);
            $table->string('expected_scheduled_for', 32);
            $table->string('new_scheduled_for', 32);
            $table->string('status', 32)->default('pending');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
            $table->foreign('approval_id')->references('id')->on('mcp_operation_approvals');
            $table->index(['connection_id', 'connector_job_id', 'status'], 'mcp_rescheduling_guard_idx');
            $table->index(['status', 'updated_at'], 'mcp_rescheduling_pending_idx');
        });

        Schema::create('mcp_group_metadata_edits', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('authorization_id')->constrained('mcp_authorizations');
            $table->foreignId('user_id')->constrained('users');
            $table->foreignId('client_id')->constrained('clients');
            $table->bigInteger('catalog_id');
            $table->string('connection_id', 64);
            $table->string('entity_jid', 100);
            $table->string('entity_type', 16);
            $table->string('idempotency_key', 128);
            $table->char('params_sha256', 64);
            $table->string('expected_name', 120);
            $table->text('expected_description');
            $table->string('new_name', 120);
            $table->text('new_description');
            $table->string('status', 24)->default('pending');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
            $table->unique(['authorization_id', 'client_id', 'idempotency_key'], 'mcp_group_metadata_edits_idempotency_unique');
            $table->index(['catalog_id', 'status'], 'mcp_group_metadata_edits_catalog_idx');
        });

        Schema::create('mcp_group_photo_edits', function (Blueprint $table): void {
            $table->string('approval_id', 48)->primary();
            $table->foreignId('authorization_id')->constrained('mcp_authorizations');
            $table->foreignId('user_id')->constrained('users');
            $table->foreignId('client_id')->constrained('clients');
            $table->foreignId('catalog_id')->constrained('whatsapp_group_catalog');
            $table->foreignId('active_catalog_id')->nullable()->unique('mcp_group_photo_edits_active_catalog_unique')->constrained('whatsapp_group_catalog');
            $table->string('connection_id', 64);
            $table->string('entity_jid', 128);
            $table->string('entity_type', 16);
            $table->text('expected_name');
            $table->text('expected_description');
            $table->text('expected_picture_url')->nullable();
            $table->string('active_entity_jid', 128)->nullable()->unique('mcp_group_photo_edits_active_entity_unique');
            $table->char('image_sha256', 64);
            $table->text('image_path');
            $table->boolean('external_acknowledged')->default(false);
            $table->string('status', 32)->default('queued');
            $table->text('observed_picture_url')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
            $table->foreign('approval_id')->references('id')->on('mcp_operation_approvals');
            $table->index(['status', 'updated_at'], 'mcp_group_photo_pending_idx');
        });

        Schema::create('mcp_group_provision_requests', function (Blueprint $table): void {
            $table->string('approval_id', 48)->primary();
            $table->foreignId('authorization_id')->constrained('mcp_authorizations');
            $table->foreignId('user_id')->constrained('users');
            $table->foreignId('client_id')->constrained('clients');
            $table->bigInteger('campaign_id');
            $table->foreignId('active_campaign_id')->nullable()->unique('mcp_group_provision_active_campaign_unique')->constrained('campaigns');
            $table->string('kind', 16);
            $table->string('group_jid', 128)->nullable();
            $table->string('operation_key', 32)->unique('mcp_group_provision_operation_key_unique');
            $table->text('snapshot_json');
            $table->text('params_json');
            $table->char('params_sha256', 64);
            $table->string('status', 32)->default('queued');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
            $table->foreign('approval_id')->references('id')->on('mcp_operation_approvals');
            $table->index(['status', 'updated_at'], 'mcp_group_provision_pending_idx');
        });

        Schema::create('mcp_poll_sends', function (Blueprint $table): void {
            $table->string('approval_id', 48)->primary();
            $table->foreignId('authorization_id')->constrained('mcp_authorizations');
            $table->foreignId('user_id')->constrained('users');
            $table->foreignId('client_id')->constrained('clients');
            $table->foreignId('campaign_id')->constrained('campaigns');
            $table->bigInteger('broadcast_id')->unique('mcp_poll_sends_broadcast_unique');
            $table->char('params_sha256', 64);
            $table->string('operation_id', 128)->unique('mcp_poll_sends_operation_unique');
            $table->string('connection_id', 64)->nullable();
            $table->text('routes_json')->nullable();
            $table->string('status', 24)->default('pending_routing');
            $table->string('connector_job_id', 36)->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
            $table->foreign('approval_id')->references('id')->on('mcp_operation_approvals');
            $table->index(['status', 'updated_at'], 'mcp_poll_sends_pending_idx');
        });

        Schema::create('mcp_community_text_sends', function (Blueprint $table): void {
            $table->string('approval_id', 48)->primary();
            $table->foreignId('authorization_id')->constrained('mcp_authorizations');
            $table->foreignId('user_id')->constrained('users');
            $table->foreignId('client_id')->constrained('clients');
            $table->foreignId('campaign_id')->constrained('campaigns');
            $table->foreignId('community_instance_id')->constrained('campaign_community_instances');
            $table->foreignId('whatsapp_account_id')->constrained('whatsapp_accounts');
            $table->string('connection_id', 64);
            $table->string('community_jid', 255);
            $table->text('message_text');
            $table->char('params_sha256', 64);
            $table->string('operation_id', 128)->unique('mcp_community_text_sends_operation_unique');
            $table->string('status', 24)->default('queued');
            $table->string('provider_message_id', 255)->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
            $table->foreign('approval_id')->references('id')->on('mcp_operation_approvals');
            $table->index(['status', 'updated_at'], 'mcp_community_text_sends_pending_idx');
        });

        Schema::create('mcp_broadcast_sends', function (Blueprint $table): void {
            $table->string('approval_id', 48)->primary();
            $table->foreignId('authorization_id')->constrained('mcp_authorizations');
            $table->foreignId('user_id')->constrained('users');
            $table->foreignId('client_id')->constrained('clients');
            $table->foreignId('campaign_id')->constrained('campaigns');
            $table->foreignId('broadcast_id')->unique('mcp_broadcast_sends_broadcast_unique')->constrained('campaign_broadcasts');
            $table->char('params_sha256', 64);
            $table->char('request_sha256', 64);
            $table->text('approved_senders_json');
            $table->text('approved_content_json')->nullable();
            $table->string('operation_id', 128)->unique('mcp_broadcast_sends_operation_unique');
            $table->string('connection_id', 64)->nullable();
            $table->text('routes_json')->nullable();
            $table->string('status', 24)->default('pending_routing');
            $table->string('connector_job_id', 36)->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
            $table->foreign('approval_id')->references('id')->on('mcp_operation_approvals');
            $table->index(['status', 'updated_at'], 'mcp_broadcast_sends_pending_idx');
        });

        Schema::create('mcp_direct_messages', function (Blueprint $table): void {
            $table->string('approval_id', 48)->primary();
            $table->foreignId('authorization_id')->constrained('mcp_authorizations');
            $table->foreignId('user_id')->constrained('users');
            $table->foreignId('client_id')->constrained('clients');
            $table->string('target_type', 16);
            $table->bigInteger('target_id');
            $table->foreignId('campaign_id')->nullable()->constrained('campaigns');
            $table->foreignId('whatsapp_account_id')->constrained('whatsapp_accounts');
            $table->string('connection_id', 64);
            $table->string('destination', 255);
            $table->text('message_text');
            $table->char('params_sha256', 64);
            $table->string('operation_id', 128)->unique('mcp_direct_messages_operation_unique');
            $table->string('status', 24)->default('queued');
            $table->string('provider_message_id', 255)->nullable();
            $table->string('error_code', 64)->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
            $table->foreign('approval_id')->references('id')->on('mcp_operation_approvals');
            $table->index(['status', 'updated_at'], 'mcp_direct_messages_pending_idx');
        });

        Schema::create('mcp_community_provision_requests', function (Blueprint $table): void {
            $table->string('approval_id', 48)->primary();
            $table->foreignId('authorization_id')->constrained('mcp_authorizations');
            $table->foreignId('user_id')->constrained('users');
            $table->foreignId('client_id')->constrained('clients');
            $table->foreignId('campaign_id')->constrained('campaigns');
            $table->foreignId('active_campaign_id')->nullable()->unique('mcp_community_provision_active_campaign_unique')->constrained('campaigns');
            $table->string('kind', 16);
            $table->string('community_jid', 128)->nullable();
            $table->text('snapshot_json');
            $table->char('params_sha256', 64);
            $table->text('reservation_json')->nullable();
            $table->bigInteger('workflow_operation_id')->nullable();
            $table->string('status', 32)->default('queued');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
            $table->foreign('approval_id')->references('id')->on('mcp_operation_approvals');
            $table->index(['status', 'updated_at'], 'mcp_community_provision_pending_idx');
        });

        Schema::create('mcp_community_permission_edits', function (Blueprint $table): void {
            $table->string('approval_id', 48)->primary();
            $table->bigInteger('authorization_id');
            $table->bigInteger('user_id');
            $table->bigInteger('client_id');
            $table->bigInteger('catalog_id');
            $table->string('active_entity_jid', 128)->nullable()->unique('mcp_community_permissions_active_entity_unique');
            $table->string('connection_id', 64);
            $table->string('entity_jid', 128);
            $table->text('expected_json');
            $table->text('desired_json');
            $table->char('params_sha256', 64);
            $table->string('status', 32)->default('queued');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
            $table->index(['status', 'updated_at'], 'mcp_community_permissions_pending_idx');
        });

        Schema::create('mcp_welcome_updates', function (Blueprint $table): void {
            $table->string('approval_id', 48)->primary();
            $table->foreignId('authorization_id')->constrained('mcp_authorizations');
            $table->foreignId('user_id')->constrained('users');
            $table->foreignId('client_id')->constrained('clients');
            $table->foreignId('campaign_id')->constrained('campaigns');
            $table->string('connection_id', 64);
            $table->string('active_connection_id', 64)->nullable()->unique('mcp_welcome_updates_active_connection_unique');
            $table->string('scope', 128);
            $table->char('params_sha256', 64);
            $table->char('expected_revision', 64);
            $table->text('desired_json');
            $table->text('connector_rules_json');
            $table->bigInteger('connector_revision')->nullable();
            $table->text('previous_json')->nullable();
            $table->string('status', 32)->default('queued');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
            $table->foreign('approval_id')->references('id')->on('mcp_operation_approvals');
            $table->index(['status', 'updated_at'], 'mcp_welcome_updates_pending_idx');
        });

        Schema::create('mcp_contact_sync_operations', function (Blueprint $table): void {
            $table->string('approval_id', 48)->primary();
            $table->bigInteger('authorization_id');
            $table->bigInteger('user_id');
            $table->bigInteger('client_id');
            $table->bigInteger('campaign_id');
            $table->bigInteger('active_campaign_id')->nullable()->unique('mcp_contact_sync_active_campaign_unique');
            $table->string('connection_id', 64);
            $table->text('community_snapshot_json');
            $table->bigInteger('tag_id')->nullable();
            $table->string('status', 24)->default('queued');
            $table->text('result_json')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
            $table->index(['status', 'updated_at'], 'mcp_contact_sync_pending_idx');
        });

        Schema::create('mcp_contact_sync_batches', function (Blueprint $table): void {
            $table->string('approval_id', 48);
            $table->bigInteger('community_id');
            $table->text('result_json');
            $table->primary(['approval_id', 'community_id']);
            $table->foreign('approval_id')->references('approval_id')->on('mcp_contact_sync_operations')->cascadeOnDelete();
        });

        Schema::create('mcp_contact_sync_seen', function (Blueprint $table): void {
            $table->string('approval_id', 48);
            $table->char('identity_hash', 64);
            $table->primary(['approval_id', 'identity_hash']);
            $table->foreign('approval_id')->references('approval_id')->on('mcp_contact_sync_operations')->cascadeOnDelete();
        });

        Schema::create('mcp_campaign_number_additions', function (Blueprint $table): void {
            $table->string('approval_id', 48)->primary();
            $table->foreignId('authorization_id')->nullable()->constrained('mcp_authorizations');
            $table->foreignId('user_id')->constrained('users');
            $table->foreignId('client_id')->constrained('clients');
            $table->foreignId('campaign_id')->constrained('campaigns');
            $table->foreignId('whatsapp_account_id')->constrained('whatsapp_accounts');
            $table->foreignId('active_campaign_id')->nullable()->constrained('campaigns');
            $table->foreignId('active_account_id')->nullable()->constrained('whatsapp_accounts');
            $table->string('origin', 8)->default('mcp');
            $table->text('snapshot_json');
            $table->char('params_sha256', 64);
            $table->text('targets_json');
            $table->text('progress_json')->default('[]');
            $table->string('status', 32)->default('queued');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
            $table->unique(['active_campaign_id', 'active_account_id'], 'mcp_campaign_number_additions_active_unique');
            $table->index(['status', 'updated_at'], 'mcp_campaign_number_additions_pending_idx');
        });

        Schema::create('campaign_community_configurations', function (Blueprint $table): void {
            $table->string('operation_id', 48)->primary();
            $table->foreignId('campaign_id')->constrained('campaigns');
            $table->foreignId('client_id')->constrained('clients');
            $table->foreignId('user_id')->constrained('users');
            $table->foreignId('authorization_id')->nullable()->constrained('mcp_authorizations');
            $table->string('connection_id', 64);
            $table->bigInteger('active_campaign_id')->nullable()->unique('campaign_community_configurations_active_campaign_unique');
            $table->string('active_connection_id', 64)->nullable()->unique('campaign_community_configurations_active_conn_unique');
            $table->char('params_sha256', 64);
            $table->text('snapshot_json');
            $table->text('desired_json');
            $table->text('welcome_rules_json')->nullable();
            $table->bigInteger('connector_revision')->nullable();
            $table->string('status', 32)->default('queued');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
            $table->index(['status', 'updated_at'], 'campaign_community_configurations_pending_idx');
        });

        Schema::create('campaign_community_configuration_targets', function (Blueprint $table): void {
            $table->string('target_id', 48)->primary();
            $table->string('operation_id', 48);
            $table->string('entity_jid', 128);
            $table->string('connection_id', 64);
            $table->text('expected_json');
            $table->text('desired_json');
            $table->char('params_sha256', 64);
            $table->string('status', 32)->default('queued');
            $table->timestampTz('updated_at')->useCurrent();
            $table->foreign('operation_id')->references('operation_id')->on('campaign_community_configurations')->cascadeOnDelete();
            $table->unique(['operation_id', 'entity_jid'], 'campaign_community_configuration_targets_unique');
        });

        if (DB::getDriverName() === 'pgsql') {
            $this->installPostgreSqlConstraintsAndTriggers();
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP FUNCTION IF EXISTS campaign_operational_intent_guard() CASCADE');
            DB::statement('DROP FUNCTION IF EXISTS grupizo_touch_updated_at() CASCADE');
        }

        Schema::dropIfExists('campaign_community_configuration_targets');
        Schema::dropIfExists('campaign_community_configurations');
        Schema::dropIfExists('mcp_campaign_number_additions');
        Schema::dropIfExists('mcp_contact_sync_seen');
        Schema::dropIfExists('mcp_contact_sync_batches');
        Schema::dropIfExists('mcp_contact_sync_operations');
        Schema::dropIfExists('mcp_welcome_updates');
        Schema::dropIfExists('mcp_community_permission_edits');
        Schema::dropIfExists('mcp_community_provision_requests');
        Schema::dropIfExists('mcp_direct_messages');
        Schema::dropIfExists('mcp_broadcast_sends');
        Schema::dropIfExists('mcp_community_text_sends');
        Schema::dropIfExists('mcp_poll_sends');
        Schema::dropIfExists('mcp_group_provision_requests');
        Schema::dropIfExists('mcp_group_photo_edits');
        Schema::dropIfExists('mcp_group_metadata_edits');
        Schema::dropIfExists('mcp_schedule_reschedulings');
        Schema::dropIfExists('mcp_schedule_route_edits');
        Schema::dropIfExists('mcp_schedule_edits');
        Schema::dropIfExists('mcp_schedule_creations');
        Schema::dropIfExists('mcp_blocklist_adds');
        Schema::dropIfExists('mcp_schedule_cancellations');
        Schema::dropIfExists('mcp_content_assets');
        Schema::dropIfExists('mcp_approved_executions');
        Schema::dropIfExists('mcp_operation_approvals');
        Schema::dropIfExists('mcp_write_idempotency');
        Schema::dropIfExists('mcp_oauth_access_tokens');
        Schema::dropIfExists('mcp_oauth_auth_codes');
        Schema::dropIfExists('mcp_authorization_clients');
        Schema::dropIfExists('mcp_authorizations');
    }

    private function installPostgreSqlConstraintsAndTriggers(): void
    {
        DB::statement("CREATE UNIQUE INDEX client_custom_domains_hostname_unique ON client_custom_domains (hostname) WHERE deleted_at IS NULL");
        DB::statement("CREATE UNIQUE INDEX client_custom_domains_primary_client_unique ON client_custom_domains (client_id) WHERE deleted_at IS NULL AND is_primary = TRUE");
        DB::statement("CREATE UNIQUE INDEX client_custom_domains_replacement_unique ON client_custom_domains (replaces_domain_id) WHERE deleted_at IS NULL AND replaces_domain_id IS NOT NULL");
        DB::statement("CREATE UNIQUE INDEX campaign_smart_links_hostname_slug_unique ON campaign_smart_links (hostname, slug) WHERE status <> 'retired'");
        DB::statement("CREATE UNIQUE INDEX campaign_smart_links_primary_campaign_unique ON campaign_smart_links (campaign_id) WHERE campaign_id IS NOT NULL AND is_primary = TRUE AND status <> 'retired'");

        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION grupizo_touch_updated_at() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                NEW.updated_at = CURRENT_TIMESTAMP;
                RETURN NEW;
            END;
            $$
            SQL);

        $touchTables = [
            'users',
            'user_settings',
            'auth_throttles',
            'organizations',
            'organization_members',
            'clients',
            'contacts',
            'user_blacklist',
            'whatsapp_accounts',
            'whatsapp_group_catalog',
            'campaigns',
            'campaign_whatsapp_accounts',
            'campaign_whatsapp_routing_state',
            'campaign_group_instances',
            'campaign_community_instances',
            'campaign_community_model_updates',
            'campaign_broadcasts',
            'campaign_broadcast_targets',
            'campaign_poll_responses',
            'campaign_engagement_opportunities',
            'campaign_engagement_member_aggregates',
            'campaign_contact_settings',
            'client_custom_domains',
            'campaign_smart_links',
            'automation_folders',
            'automations',
            'automation_executions',
            'automation_usage',
            'automation_webhook_tests',
            'automation_google_connections',
            'performance_reports',
            'email_templates',
            'email_settings',
            'email_assets',
        ];

        foreach ($touchTables as $table) {
            DB::statement("CREATE TRIGGER {$table}_touch_updated_at BEFORE UPDATE ON {$table} FOR EACH ROW EXECUTE FUNCTION grupizo_touch_updated_at()");
        }

        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION campaign_operational_intent_guard() RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE tombstone TIMESTAMPTZ;
            BEGIN
                IF NEW.campaign_id IS NULL THEN
                    RETURN NEW;
                END IF;
                SELECT deleted_at INTO tombstone FROM campaigns WHERE id = NEW.campaign_id FOR UPDATE;
                IF tombstone IS NOT NULL AND (TG_OP = 'INSERT' OR COALESCE(to_jsonb(NEW)->>TG_ARGV[0], '') NOT IN ('completed', 'cancelled', 'canceled', 'rejected', 'sent')) THEN
                    RAISE EXCEPTION 'Campaign is unavailable for operational intents';
                END IF;
                RETURN NEW;
            END;
            $$
            SQL);

        $fenceTargets = [
            ['mcp_schedule_cancellations', 'status'],
            ['mcp_schedule_creations', 'status'],
            ['mcp_schedule_edits', 'status'],
            ['mcp_schedule_route_edits', 'status'],
            ['mcp_schedule_reschedulings', 'status'],
            ['mcp_poll_sends', 'status'],
            ['mcp_community_text_sends', 'status'],
            ['mcp_broadcast_sends', 'status'],
            ['mcp_direct_messages', 'status'],
            ['mcp_community_provision_requests', 'status'],
            ['mcp_contact_sync_operations', 'status'],
            ['mcp_campaign_number_additions', 'status'],
            ['mcp_welcome_updates', 'status'],
            ['mcp_group_provision_requests', 'status'],
            ['campaign_group_provision_operations', 'status'],
            ['campaign_community_creation_operations', 'progress'],
            ['campaign_model_transitions', 'stage'],
            ['campaign_broadcasts', 'status'],
            ['campaign_community_model_updates', 'status'],
            ['campaign_community_configurations', 'status'],
        ];

        foreach ($fenceTargets as [$table, $column]) {
            DB::statement("CREATE TRIGGER {$table}_campaign_fence BEFORE INSERT OR UPDATE ON {$table} FOR EACH ROW EXECUTE FUNCTION campaign_operational_intent_guard('{$column}')");
        }
    }
};
