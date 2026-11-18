<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::create('campaigns', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('client_id')->constrained('clients')->cascadeOnDelete();
            $table->foreignId('whatsapp_account_id')->constrained('whatsapp_accounts')->cascadeOnDelete();
            $table->string('name', 120);
            $table->text('message_text');
            $table->boolean('welcome_private_enabled')->default(false);
            $table->boolean('welcome_full_enabled')->default(false);
            $table->boolean('welcome_full_disable_replies')->default(false);
            $table->text('welcome_private_message')->nullable();
            $table->string('welcome_private_image_path', 255)->nullable();
            $table->string('welcome_full_image_path', 255)->nullable();
            $table->text('welcome_full_message')->nullable();
            $table->string('status', 9)->default('draft')->index('campaigns_status_index');
            $table->string('audience_type', 8)->default('contacts');
            $table->string('structure_type', 9)->default('group');
            $table->string('community_jid', 100)->nullable()->unique('campaigns_community_jid_unique');
            $table->string('community_name', 120)->nullable();
            $table->text('community_description')->nullable();
            $table->string('community_image_path', 255)->nullable();
            $table->integer('community_template_revision')->default(0);
            $table->text('community_settings')->nullable();
            $table->string('group_name', 120)->nullable();
            $table->text('group_description')->nullable();
            $table->string('group_access_mode', 7)->default('private');
            $table->boolean('group_admin_only')->default(false);
            $table->smallInteger('group_capacity')->default(200);
            $table->char('smart_link_token', 32)->nullable()->unique('campaigns_smart_link_token_unique');
            $table->char('creation_key', 32)->nullable()->unique('campaigns_creation_key_unique');
            $table->string('creation_connection_id', 64)->nullable();
            $table->string('campaign_image_path', 255)->nullable();
            $table->string('group_image_path', 255)->nullable();
            $table->timestampTz('activated_at')->nullable();
            $table->timestampTz('scheduled_at')->nullable();
            $table->timestampTz('deleted_at')->nullable();
            $table->foreignId('deleted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('deletion_operation_id', 48)->nullable()->unique('campaigns_deletion_operation_unique');
            $table->char('deletion_revision_sha256', 64)->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
            $table->index('client_id', 'campaigns_client_id_index');
            $table->index('whatsapp_account_id', 'campaigns_whatsapp_account_id_index');
            $table->index(['client_id', 'deleted_at'], 'campaigns_operational_idx');
        });

        Schema::create('campaign_whatsapp_accounts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('campaign_id')->constrained('campaigns')->cascadeOnDelete();
            $table->foreignId('whatsapp_account_id')->constrained('whatsapp_accounts')->cascadeOnDelete();
            $table->smallInteger('execution_weight')->default(0);
            $table->boolean('is_primary')->default(false);
            $table->string('provisioning_status', 16)->default('pending');
            $table->string('last_error', 255)->nullable();
            $table->timestampTz('last_provisioned_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
            $table->unique(['campaign_id', 'whatsapp_account_id'], 'campaign_whatsapp_accounts_campaign_account_unique');
            $table->index(['campaign_id', 'provisioning_status'], 'campaign_whatsapp_accounts_campaign_status_index');
        });

        Schema::create('campaign_whatsapp_routing_state', function (Blueprint $table): void {
            $table->foreignId('campaign_id')->primary()->constrained('campaigns')->cascadeOnDelete();
            $table->bigInteger('next_slot')->default(0);
            $table->timestampTz('updated_at')->useCurrent();
        });

        Schema::create('campaign_group_instances', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('campaign_id')->constrained('campaigns')->cascadeOnDelete();
            $table->string('group_jid', 100)->nullable()->unique('campaign_group_instances_group_jid_unique');
            $table->string('invite_url', 255)->nullable();
            $table->smallInteger('group_sequence');
            $table->char('creation_key', 32)->nullable()->unique('campaign_group_instances_creation_key_unique');
            $table->smallInteger('member_count')->default(0);
            $table->string('status', 8)->default('creating');
            $table->timestampTz('last_members_checked_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
            $table->unique(['campaign_id', 'group_sequence'], 'campaign_group_instances_campaign_sequence_unique');
            $table->index(['campaign_id', 'status'], 'campaign_group_instances_campaign_status_index');
        });

        Schema::create('campaign_group_provision_operations', function (Blueprint $table): void {
            $table->string('operation_key', 32)->primary();
            $table->foreignId('campaign_id')->nullable()->constrained('campaigns')->nullOnDelete();
            $table->foreignId('user_id')->constrained('users');
            $table->foreignId('instance_id')->nullable()->constrained('campaign_group_instances')->nullOnDelete();
            $table->string('kind', 16);
            $table->string('connection_id', 64);
            $table->text('payload_json');
            $table->string('status', 32)->default('queued');
            $table->string('external_group_jid', 128)->nullable();
            $table->text('invite_url')->nullable();
            $table->integer('member_count')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
            $table->index(['status', 'updated_at'], 'campaign_group_provision_pending');
        });

        Schema::create('campaign_community_instances', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('campaign_id')->constrained('campaigns')->cascadeOnDelete();
            $table->string('reservation_connection_id', 64)->nullable();
            $table->string('import_progress', 32)->nullable();
            $table->timestampTz('import_progress_updated_at')->nullable();
            $table->string('community_jid', 100)->nullable()->unique('campaign_community_instances_community_jid_unique');
            $table->string('detached_community_jid', 100)->nullable();
            $table->boolean('entries_paused')->default(false);
            $table->timestampTz('detached_at')->nullable();
            $table->smallInteger('community_sequence');
            $table->string('community_name', 120);
            $table->text('community_description')->nullable();
            $table->string('community_image_path', 255)->nullable();
            $table->string('invite_url', 255)->nullable();
            $table->char('creation_key', 32)->nullable()->unique('campaign_community_instances_creation_key_unique');
            $table->smallInteger('member_count')->default(0);
            $table->timestampTz('last_members_checked_at')->nullable();
            $table->string('status', 8)->default('creating');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
            $table->unique(['campaign_id', 'community_sequence'], 'campaign_community_instances_campaign_sequence_unique');
            $table->index(['campaign_id', 'status'], 'campaign_community_instances_campaign_status_index');
        });

        Schema::create('campaign_community_creation_operations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('campaign_id')->constrained('campaigns')->cascadeOnDelete();
            $table->foreignId('instance_id')->nullable()->constrained('campaign_community_instances')->cascadeOnDelete();
            $table->string('operation_kind', 16);
            $table->char('creation_key', 32)->unique('campaign_community_creation_operations_key_unique');
            $table->string('connection_id', 64);
            $table->text('payload_json');
            $table->string('external_community_jid', 100)->nullable();
            $table->string('invite_url', 255)->nullable();
            $table->string('progress', 32)->default('reserved');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
            $table->index(['progress', 'created_at'], 'campaign_community_creation_progress_index');
        });

        Schema::create('campaign_community_member_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('campaign_id')->constrained('campaigns')->cascadeOnDelete();
            $table->foreignId('community_instance_id')->nullable()->constrained('campaign_community_instances')->nullOnDelete();
            $table->string('community_jid', 100);
            $table->string('group_jid', 100);
            $table->string('group_name', 120)->nullable();
            $table->char('participant_hash', 64);
            $table->string('event_type', 6)->default('remove');
            $table->char('event_key', 64)->unique('campaign_community_member_events_event_key_unique');
            $table->timestampTz('occurred_at');
            $table->timestampTz('created_at')->useCurrent();
            $table->index(['campaign_id', 'occurred_at'], 'campaign_community_member_events_campaign_occurred_index');
            $table->index(['community_instance_id', 'occurred_at'], 'campaign_community_member_events_community_occurred_index');
            $table->index(['group_jid', 'occurred_at'], 'campaign_community_member_events_group_occurred_index');
        });

        Schema::create('campaign_community_model_updates', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('campaign_id')->constrained('campaigns')->cascadeOnDelete();
            $table->string('model_name', 120);
            $table->text('model_description');
            $table->string('model_image_path', 500)->nullable();
            $table->boolean('general_chat_enabled')->default(false);
            $table->integer('base_template_revision')->default(0);
            $table->smallInteger('target_count')->default(0);
            $table->timestampTz('scheduled_for')->nullable()->index('campaign_community_model_updates_scheduled_for_index');
            $table->char('connector_job_id', 36)->nullable()->unique('campaign_community_model_updates_connector_job_unique');
            $table->string('status', 19)->default('scheduled');
            $table->smallInteger('attempt_count')->default(0);
            $table->timestampTz('next_attempt_at')->nullable();
            $table->string('last_error', 255)->nullable();
            $table->timestampTz('completed_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
            $table->index(['campaign_id', 'status'], 'campaign_community_model_updates_campaign_status_index');
        });

        Schema::create('campaign_model_transitions', function (Blueprint $table): void {
            $table->string('operation_id', 48)->primary();
            $table->bigInteger('campaign_id');
            $table->bigInteger('active_campaign_id')->nullable()->unique('campaign_model_transitions_active_campaign_unique');
            $table->bigInteger('user_id');
            $table->string('parameters_hash', 64);
            $table->text('snapshot_json');
            $table->text('previous_jobs_json');
            $table->integer('previous_job_index')->default(0);
            $table->string('stage', 32)->default('queued');
            $table->string('new_job_id', 36)->nullable();
            $table->string('last_effect', 64)->nullable();
            $table->text('receipt_json')->nullable();
            $table->string('last_error', 255)->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
        });

        Schema::create('campaign_broadcasts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('campaign_id')->constrained('campaigns')->cascadeOnDelete();
            $table->foreignId('whatsapp_account_id')->nullable()->constrained('whatsapp_accounts')->nullOnDelete();
            $table->text('message_text');
            $table->string('image_path', 255)->nullable();
            $table->string('audio_path', 500)->nullable();
            $table->boolean('disable_replies')->default(false);
            $table->text('poll_options_json')->nullable();
            $table->smallInteger('poll_selectable_count')->nullable();
            $table->string('delivery_mode', 9);
            $table->string('status', 32)->default('draft');
            $table->smallInteger('target_count')->default(0);
            $table->timestampTz('scheduled_for')->nullable()->index('campaign_broadcasts_scheduled_for_index');
            $table->char('connector_job_id', 36)->nullable()->unique('campaign_broadcasts_connector_job_id_unique');
            $table->string('retry_operation_id', 128)->nullable();
            $table->timestampTz('revoked_at')->nullable();
            $table->smallInteger('attempt_count')->default(0);
            $table->timestampTz('next_attempt_at')->nullable();
            $table->string('last_error', 255)->nullable();
            $table->timestampTz('completed_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
            $table->index(['campaign_id', 'status'], 'campaign_broadcasts_campaign_status_index');
            $table->index('whatsapp_account_id', 'campaign_broadcasts_whatsapp_account_index');
        });

        Schema::create('campaign_broadcast_targets', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('broadcast_id')->constrained('campaign_broadcasts')->cascadeOnDelete();
            $table->foreignId('whatsapp_account_id')->nullable()->constrained('whatsapp_accounts')->nullOnDelete();
            $table->foreignId('community_instance_id')->constrained('campaign_community_instances')->cascadeOnDelete();
            $table->string('community_jid', 100);
            $table->string('destination_jid', 100)->nullable();
            $table->string('status', 11)->default('pending');
            $table->string('provider_message_id', 160)->nullable()->index('campaign_broadcast_targets_provider_message_index');
            $table->string('error_detail', 255)->nullable();
            $table->timestampTz('sent_at')->nullable();
            $table->timestampTz('revoked_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
            $table->unique(['broadcast_id', 'community_instance_id'], 'campaign_broadcast_targets_broadcast_community_unique');
            $table->index(['broadcast_id', 'status'], 'campaign_broadcast_targets_status_index');
            $table->index('whatsapp_account_id', 'campaign_broadcast_targets_whatsapp_account_index');
        });

        Schema::create('campaign_broadcast_archives', function (Blueprint $table): void {
            $table->foreignId('broadcast_id')->primary()->constrained('campaign_broadcasts');
            $table->foreignId('campaign_id')->constrained('campaigns');
            $table->foreignId('user_id')->constrained('users');
            $table->string('original_status', 32);
            $table->string('connector_job_id', 64)->nullable();
            $table->text('reason');
            $table->timestampTz('archived_at')->useCurrent();
        });

        Schema::create('campaign_poll_responses', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('broadcast_target_id')->constrained('campaign_broadcast_targets')->cascadeOnDelete();
            $table->string('participant_jid', 180);
            $table->string('participant_phone', 20)->nullable();
            $table->string('participant_name', 120)->nullable();
            $table->text('selected_options_json');
            $table->timestampTz('voted_at');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
            $table->unique(['broadcast_target_id', 'participant_jid'], 'campaign_poll_responses_target_participant_unique');
            $table->index(['broadcast_target_id', 'voted_at'], 'campaign_poll_responses_target_voted_index');
        });

        Schema::create('campaign_engagement_opportunities', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('broadcast_target_id')->constrained('campaign_broadcast_targets')->cascadeOnDelete();
            $table->foreignId('campaign_id')->constrained('campaigns')->cascadeOnDelete();
            $table->foreignId('community_instance_id')->constrained('campaign_community_instances')->cascadeOnDelete();
            $table->char('participant_identity', 64);
            $table->string('participant_jid', 180)->nullable();
            $table->string('participant_phone', 20)->nullable();
            $table->string('participant_name', 120)->nullable();
            $table->string('subgroup_jid', 100)->nullable();
            $table->string('subgroup_name', 120)->nullable();
            $table->boolean('is_poll')->default(false);
            $table->timestampTz('read_at')->nullable();
            $table->timestampTz('reaction_at')->nullable();
            $table->timestampTz('poll_answered_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
            $table->unique(['broadcast_target_id', 'participant_identity'], 'campaign_engagement_opportunities_target_identity_unique');
            $table->index(['campaign_id', 'community_instance_id', 'participant_identity'], 'campaign_engagement_opportunities_member_index');
            $table->index(['broadcast_target_id', 'participant_identity'], 'campaign_engagement_opportunities_message_index');
        });

        Schema::create('campaign_engagement_member_aggregates', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('campaign_id')->constrained('campaigns')->cascadeOnDelete();
            $table->foreignId('community_instance_id')->constrained('campaign_community_instances')->cascadeOnDelete();
            $table->char('participant_identity', 64);
            $table->string('participant_jid', 180)->nullable();
            $table->string('participant_phone', 20)->nullable();
            $table->string('participant_name', 120)->nullable();
            $table->string('subgroup_jid', 100)->nullable();
            $table->string('subgroup_name', 120)->nullable();
            $table->integer('read_opportunities')->default(0);
            $table->integer('read_count')->default(0);
            $table->integer('reaction_opportunities')->default(0);
            $table->integer('reaction_count')->default(0);
            $table->integer('poll_opportunities')->default(0);
            $table->integer('poll_response_count')->default(0);
            $table->decimal('engagement_score', 5, 2)->default(0);
            $table->string('engagement_classification', 6)->default('low');
            $table->timestampTz('last_activity_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
            $table->unique(['campaign_id', 'community_instance_id', 'participant_identity'], 'campaign_engagement_members_identity_unique');
            $table->index(['campaign_id', 'engagement_classification', 'engagement_score'], 'campaign_engagement_members_campaign_score_index');
        });

        Schema::create('campaign_engagement_community_aggregates', function (Blueprint $table): void {
            $table->foreignId('campaign_id')->constrained('campaigns')->cascadeOnDelete();
            $table->foreignId('community_instance_id')->constrained('campaign_community_instances')->cascadeOnDelete();
            $table->integer('participant_count')->default(0);
            $table->decimal('average_score', 5, 2)->default(0);
            $table->integer('high_count')->default(0);
            $table->integer('medium_count')->default(0);
            $table->integer('low_count')->default(0);
            $table->decimal('average_read_rate', 5, 2)->default(0);
            $table->integer('reaction_count')->default(0);
            $table->integer('poll_response_count')->default(0);
            $table->timestampTz('updated_at')->useCurrent();
            $table->primary(['campaign_id', 'community_instance_id']);
        });

        Schema::create('campaign_contact_settings', function (Blueprint $table): void {
            $table->foreignId('campaign_id')->primary()->constrained('campaigns')->cascadeOnDelete();
            $table->boolean('automatic_capture')->default(false);
            $table->string('monitor_mode', 8)->default('all');
            $table->foreignId('automatic_tag_id')->nullable()->constrained('contact_tags')->nullOnDelete();
            $table->timestampTz('last_sync_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
            $table->index('automatic_tag_id', 'campaign_contact_settings_tag_index');
        });

        Schema::create('campaign_contact_monitors', function (Blueprint $table): void {
            $table->foreignId('campaign_id')->constrained('campaigns')->cascadeOnDelete();
            $table->foreignId('community_instance_id')->constrained('campaign_community_instances')->cascadeOnDelete();
            $table->timestampTz('created_at')->useCurrent();
            $table->primary(['campaign_id', 'community_instance_id']);
            $table->index('community_instance_id', 'campaign_contact_monitors_community_index');
        });

        Schema::create('contact_campaigns', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('contact_id')->constrained('contacts')->cascadeOnDelete();
            $table->foreignId('campaign_id')->nullable()->constrained('campaigns')->nullOnDelete();
            $table->bigInteger('source_campaign_id');
            $table->string('campaign_name_snapshot', 120);
            $table->timestampTz('first_seen_at')->useCurrent();
            $table->timestampTz('created_at')->useCurrent();
            $table->unique(['contact_id', 'source_campaign_id'], 'contact_campaigns_contact_source_unique');
            $table->index('campaign_id', 'contact_campaigns_campaign_index');
        });

        Schema::create('contact_communities', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('contact_id')->constrained('contacts')->cascadeOnDelete();
            $table->foreignId('community_instance_id')->nullable()->constrained('campaign_community_instances')->nullOnDelete();
            $table->bigInteger('source_community_id');
            $table->string('community_name_snapshot', 120);
            $table->timestampTz('first_seen_at')->useCurrent();
            $table->timestampTz('created_at')->useCurrent();
            $table->unique(['contact_id', 'source_community_id'], 'contact_communities_contact_source_unique');
            $table->index('community_instance_id', 'contact_communities_community_index');
        });

        Schema::create('welcome_connection_revisions', function (Blueprint $table): void {
            $table->string('connection_id', 64)->primary();
            $table->bigInteger('revision')->default(0);
            $table->char('configuration_hash', 64);
            $table->string('mcp_approval_id', 48)->nullable();
            $table->string('community_configuration_id', 48)->nullable();
        });

        Schema::create('client_custom_domains', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('client_id')->constrained('clients')->cascadeOnDelete();
            $table->string('hostname', 253);
            $table->string('provider', 32)->default('cloudflare');
            $table->string('provider_hostname_id', 80)->nullable();
            $table->string('status', 16)->default('provisioning');
            $table->string('ssl_status', 32)->nullable();
            $table->boolean('is_primary')->default(true);
            $table->foreignId('replaces_domain_id')->nullable()->constrained('client_custom_domains')->nullOnDelete();
            $table->jsonb('verification_data')->nullable();
            $table->string('provider_error_code', 80)->nullable();
            $table->string('provider_error_message', 500)->nullable();
            $table->integer('check_attempts')->default(0);
            $table->timestampTz('last_checked_at')->nullable();
            $table->timestampTz('next_check_at')->useCurrent();
            $table->timestampTz('verified_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('deleted_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
            $table->index(['status', 'next_check_at'], 'client_custom_domains_worker_index');
        });

        Schema::create('campaign_smart_links', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('client_id')->constrained('clients')->cascadeOnDelete();
            $table->foreignId('campaign_id')->nullable()->constrained('campaigns')->nullOnDelete();
            $table->string('hostname', 253);
            $table->string('slug', 64);
            $table->string('status', 8)->default('active');
            $table->boolean('is_primary')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('retired_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
            $table->index(['hostname', 'slug', 'status'], 'campaign_smart_links_public_lookup_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('campaign_smart_links');
        Schema::dropIfExists('client_custom_domains');
        Schema::dropIfExists('welcome_connection_revisions');
        Schema::dropIfExists('contact_communities');
        Schema::dropIfExists('contact_campaigns');
        Schema::dropIfExists('campaign_contact_monitors');
        Schema::dropIfExists('campaign_contact_settings');
        Schema::dropIfExists('campaign_engagement_community_aggregates');
        Schema::dropIfExists('campaign_engagement_member_aggregates');
        Schema::dropIfExists('campaign_engagement_opportunities');
        Schema::dropIfExists('campaign_poll_responses');
        Schema::dropIfExists('campaign_broadcast_archives');
        Schema::dropIfExists('campaign_broadcast_targets');
        Schema::dropIfExists('campaign_broadcasts');
        Schema::dropIfExists('campaign_model_transitions');
        Schema::dropIfExists('campaign_community_model_updates');
        Schema::dropIfExists('campaign_community_member_events');
        Schema::dropIfExists('campaign_community_creation_operations');
        Schema::dropIfExists('campaign_community_instances');
        Schema::dropIfExists('campaign_group_provision_operations');
        Schema::dropIfExists('campaign_group_instances');
        Schema::dropIfExists('campaign_whatsapp_routing_state');
        Schema::dropIfExists('campaign_whatsapp_accounts');
        Schema::dropIfExists('campaigns');
    }
};
