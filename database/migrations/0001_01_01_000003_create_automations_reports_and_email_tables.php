<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::create('automation_folders', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('client_id')->constrained('clients')->cascadeOnDelete();
            $table->string('name', 80);
            $table->foreignId('created_by')->constrained('users')->cascadeOnDelete();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
            $table->unique(['client_id', 'name'], 'automation_folders_client_name_unique');
            $table->index('client_id', 'automation_folders_client_index');
        });

        Schema::create('automations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('client_id')->constrained('clients')->cascadeOnDelete();
            $table->foreignId('folder_id')->nullable()->constrained('automation_folders')->nullOnDelete();
            $table->string('name', 120);
            $table->string('description', 240)->nullable();
            $table->string('status', 8)->default('draft');
            $table->string('trigger_type', 80)->default('manual');
            $table->smallInteger('schema_version')->default(1);
            $table->jsonb('draft_workflow_json');
            $table->jsonb('published_workflow_json')->nullable();
            $table->integer('published_version')->default(0);
            $table->foreignId('created_by')->constrained('users')->cascadeOnDelete();
            $table->bigInteger('execution_count')->default(0);
            $table->bigInteger('error_count')->default(0);
            $table->timestampTz('last_executed_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
            $table->index(['client_id', 'status'], 'automations_client_status_index');
            $table->index(['client_id', 'trigger_type', 'status'], 'automations_client_trigger_index');
            $table->index(['client_id', 'folder_id'], 'automations_folder_index');
        });

        Schema::create('automation_versions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('automation_id')->constrained('automations')->cascadeOnDelete();
            $table->integer('version_number');
            $table->smallInteger('schema_version');
            $table->jsonb('workflow_json');
            $table->foreignId('published_by')->constrained('users')->cascadeOnDelete();
            $table->timestampTz('created_at')->useCurrent();
            $table->unique(['automation_id', 'version_number'], 'automation_versions_number_unique');
        });

        Schema::create('automation_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('client_id')->constrained('clients')->cascadeOnDelete();
            $table->string('event_id', 96);
            $table->string('event_type', 80);
            $table->jsonb('payload_json');
            $table->string('correlation_id', 96)->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->unique(['client_id', 'event_id'], 'automation_events_client_event_unique');
            $table->index(['client_id', 'event_type', 'created_at'], 'automation_events_client_type_index');
        });

        Schema::create('automation_executions', function (Blueprint $table): void {
            $table->id();
            $table->string('public_id', 40)->nullable()->unique('automation_executions_public_id_unique');
            $table->foreignId('automation_id')->constrained('automations')->cascadeOnDelete();
            $table->foreignId('client_id')->constrained('clients')->cascadeOnDelete();
            $table->foreignId('event_id')->nullable()->constrained('automation_events')->nullOnDelete();
            $table->integer('workflow_version');
            $table->jsonb('workflow_json');
            $table->string('trigger_node_id', 64)->nullable();
            $table->string('status', 13)->default('queued');
            $table->string('execution_mode', 32)->default('production');
            $table->bigInteger('retry_of_execution_id')->nullable()->index('automation_executions_retry_index');
            $table->string('trigger_type', 80);
            $table->jsonb('trigger_payload_json');
            $table->jsonb('context_json');
            $table->jsonb('response_json')->nullable();
            $table->string('current_node_id', 64)->nullable();
            $table->integer('node_execution_count')->default(0);
            $table->timestampTz('available_at')->useCurrent();
            $table->char('lock_token', 32)->nullable();
            $table->timestampTz('locked_at')->nullable();
            $table->string('error_summary', 500)->nullable();
            $table->integer('duration_ms')->nullable();
            $table->timestampTz('started_at')->nullable();
            $table->timestampTz('finished_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
            $table->unique(['automation_id', 'event_id'], 'automation_executions_automation_event_unique');
            $table->index(['client_id', 'status', 'created_at'], 'automation_executions_client_status_index');
            $table->index(['status', 'available_at'], 'automation_executions_queue_index');
        });

        Schema::create('automation_execution_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('execution_id')->constrained('automation_executions')->cascadeOnDelete();
            $table->string('event_type', 64);
            $table->string('node_id', 64)->nullable();
            $table->integer('run_index')->nullable();
            $table->jsonb('payload_json');
            $table->timestampTz('created_at')->useCurrent();
            $table->index(['execution_id', 'id'], 'automation_execution_events_stream_index');
        });

        Schema::create('automation_node_executions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('execution_id')->constrained('automation_executions')->cascadeOnDelete();
            $table->string('node_id', 64);
            $table->string('node_type', 80);
            $table->integer('run_index')->default(0);
            $table->string('status', 9)->default('running');
            $table->jsonb('input_json')->nullable();
            $table->jsonb('input_items_json')->nullable();
            $table->jsonb('output_json')->nullable();
            $table->jsonb('output_items_json')->nullable();
            $table->jsonb('parameters_json')->nullable();
            $table->jsonb('resolved_parameters_json')->nullable();
            $table->smallInteger('attempt')->default(1);
            $table->string('branch', 64)->nullable();
            $table->integer('input_items_count')->default(0);
            $table->integer('output_items_count')->default(0);
            $table->integer('filtered_items_count')->default(0);
            $table->integer('duration_ms')->nullable();
            $table->string('error_summary', 500)->nullable();
            $table->jsonb('error_details_json')->nullable();
            $table->timestampTz('started_at')->useCurrent();
            $table->timestampTz('finished_at')->nullable();
            $table->unique(['execution_id', 'node_id', 'run_index'], 'automation_node_executions_node_run_unique');
            $table->index(['execution_id', 'id'], 'automation_node_executions_run_index');
        });

        Schema::create('automation_waits', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('execution_id')->constrained('automation_executions')->cascadeOnDelete();
            $table->string('node_id', 64);
            $table->string('next_node_id', 64)->nullable();
            $table->timestampTz('resume_at');
            $table->jsonb('payload_json');
            $table->string('status', 9)->default('pending');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('resumed_at')->nullable();
            $table->unique(['execution_id', 'node_id'], 'automation_waits_execution_node_unique');
            $table->index(['status', 'resume_at'], 'automation_waits_resume_index');
        });

        Schema::create('automation_deduplication', function (Blueprint $table): void {
            $table->foreignId('automation_id')->constrained('automations')->cascadeOnDelete();
            $table->foreignId('client_id')->constrained('clients')->cascadeOnDelete();
            $table->char('dedupe_key', 64);
            $table->timestampTz('expires_at')->nullable()->index('automation_deduplication_expiry_index');
            $table->timestampTz('created_at')->useCurrent();
            $table->primary(['automation_id', 'dedupe_key']);
        });

        Schema::create('automation_usage', function (Blueprint $table): void {
            $table->foreignId('client_id')->constrained('clients')->cascadeOnDelete();
            $table->char('billing_period', 7);
            $table->integer('included_operations');
            $table->bigInteger('used_operations')->default(0);
            $table->timestampTz('updated_at')->useCurrent();
            $table->primary(['client_id', 'billing_period']);
        });

        Schema::create('automation_webhook_files', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('automation_id')->constrained('automations')->cascadeOnDelete();
            $table->foreignId('client_id')->constrained('clients')->cascadeOnDelete();
            $table->foreignId('execution_id')->nullable()->constrained('automation_executions')->cascadeOnDelete();
            $table->string('field_name', 80);
            $table->string('original_name', 180);
            $table->string('storage_key', 255)->unique('automation_webhook_files_storage_unique');
            $table->string('mime_type', 80);
            $table->bigInteger('size_bytes');
            $table->char('sha256', 64);
            $table->timestampTz('created_at')->useCurrent()->index('automation_webhook_files_created_index');
        });

        Schema::create('automation_webhook_tests', function (Blueprint $table): void {
            $table->foreignId('automation_id')->primary()->constrained('automations')->cascadeOnDelete();
            $table->foreignId('client_id')->constrained('clients')->cascadeOnDelete();
            $table->foreignId('created_by')->constrained('users')->cascadeOnDelete();
            $table->timestampTz('listening_until')->index('automation_webhook_tests_expiry_index');
            $table->foreignId('execution_id')->nullable()->constrained('automation_executions')->nullOnDelete();
            $table->timestampTz('received_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
        });

        Schema::create('automation_google_connections', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('client_id')->unique('automation_google_connections_client_unique')->constrained('clients')->cascadeOnDelete();
            $table->string('account_email', 190);
            $table->text('access_token_encrypted');
            $table->text('refresh_token_encrypted');
            $table->timestampTz('expires_at');
            $table->text('scopes');
            $table->foreignId('created_by')->constrained('users')->cascadeOnDelete();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
        });

        Schema::create('performance_reports', function (Blueprint $table): void {
            $table->id();
            $table->char('public_id', 32)->unique('performance_reports_public_id_unique');
            $table->foreignId('client_id')->constrained('clients')->cascadeOnDelete();
            $table->foreignId('campaign_id')->nullable()->constrained('campaigns')->nullOnDelete();
            $table->string('campaign_name_snapshot', 120)->nullable();
            $table->string('title', 160);
            $table->date('period_start');
            $table->date('period_end');
            $table->jsonb('sections_json');
            $table->string('status', 10)->default('pending');
            $table->string('error_summary', 240)->nullable();
            $table->foreignId('created_by')->constrained('users')->cascadeOnDelete();
            $table->timestampTz('completed_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
            $table->index(['client_id', 'created_at'], 'performance_reports_client_created_index');
            $table->index(['campaign_id', 'period_start', 'period_end'], 'performance_reports_campaign_period_index');
            $table->index('created_by', 'performance_reports_created_by_index');
        });

        Schema::create('email_templates', function (Blueprint $table): void {
            $table->string('template_key', 120)->primary();
            $table->string('category_key', 50);
            $table->string('category_label', 100);
            $table->string('name', 140);
            $table->string('description', 320);
            $table->string('subject', 200);
            $table->string('content_mode', 12)->default('text');
            $table->text('body_text');
            $table->text('html_content')->nullable();
            $table->string('default_subject', 200);
            $table->text('default_body_text');
            $table->text('default_html_content')->nullable();
            $table->jsonb('variables_json');
            $table->boolean('is_enabled')->default(true);
            $table->boolean('is_required')->default(false);
            $table->integer('display_order')->default(0);
            $table->foreignId('updated_by_admin_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
            $table->index(['category_key', 'display_order', 'name'], 'email_templates_category_order_index');
            $table->index(['is_enabled', 'category_key'], 'email_templates_enabled_index');
        });

        Schema::create('email_template_revisions', function (Blueprint $table): void {
            $table->id();
            $table->string('template_key', 120);
            $table->string('subject', 200);
            $table->string('content_mode', 12)->default('text');
            $table->text('body_text');
            $table->text('html_content')->nullable();
            $table->boolean('is_enabled');
            $table->foreignId('changed_by_admin_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('created_at')->useCurrent();
            $table->foreign('template_key')->references('template_key')->on('email_templates')->cascadeOnDelete();
            $table->index(['template_key', 'created_at', 'id'], 'email_template_revisions_template_index');
        });

        Schema::create('email_settings', function (Blueprint $table): void {
            $table->smallInteger('id')->primary();
            $table->string('provider', 30)->default('smtp');
            $table->string('smtp_host', 255)->nullable();
            $table->integer('smtp_port')->default(587);
            $table->string('smtp_encryption', 12)->default('tls');
            $table->string('smtp_username', 320)->nullable();
            $table->text('smtp_password_encrypted')->nullable();
            $table->string('from_name', 160)->default('Grupizo');
            $table->string('from_email', 254)->nullable();
            $table->string('reply_to', 254)->nullable();
            $table->integer('timeout_seconds')->default(15);
            $table->integer('max_retries')->default(3);
            $table->boolean('enabled')->default(false);
            $table->timestampTz('last_test_at')->nullable();
            $table->string('last_test_status', 20)->nullable();
            $table->integer('last_test_latency_ms')->nullable();
            $table->string('last_error', 500)->nullable();
            $table->foreignId('updated_by_admin_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
        });

        DB::table('email_settings')->insert([
            'id' => 1,
            'provider' => 'smtp',
            'smtp_port' => 587,
            'smtp_encryption' => 'tls',
            'from_name' => 'Grupizo',
            'timeout_seconds' => 15,
            'max_retries' => 3,
            'enabled' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Schema::create('email_setting_versions', function (Blueprint $table): void {
            $table->id();
            $table->string('provider', 30);
            $table->text('settings_encrypted');
            $table->foreignId('changed_by_admin_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('created_at')->useCurrent();
            $table->index(['created_at', 'id'], 'email_setting_versions_created_index');
        });

        Schema::create('email_logs', function (Blueprint $table): void {
            $table->id();
            $table->string('template_key', 120)->nullable();
            $table->string('recipient', 254);
            $table->string('subject', 200);
            $table->string('provider', 30)->default('smtp');
            $table->string('status', 20)->default('queued');
            $table->integer('attempts')->default(0);
            $table->integer('max_attempts')->default(3);
            $table->boolean('sensitive')->default(false);
            $table->text('payload_encrypted')->nullable();
            $table->string('error_code', 80)->nullable();
            $table->string('error_message', 500)->nullable();
            $table->timestampTz('available_at')->useCurrent();
            $table->timestampTz('queued_at')->useCurrent();
            $table->timestampTz('processing_at')->nullable();
            $table->timestampTz('sent_at')->nullable();
            $table->timestampTz('delivered_at')->nullable();
            $table->timestampTz('locked_at')->nullable();
            $table->string('lock_token', 64)->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
            $table->index(['status', 'available_at', 'id'], 'email_logs_queue_index');
            $table->index(['created_at', 'id'], 'email_logs_created_index');
            $table->index(['template_key', 'created_at'], 'email_logs_template_index');
            $table->index(['recipient', 'created_at'], 'email_logs_recipient_index');
        });

        Schema::create('email_assets', function (Blueprint $table): void {
            $table->id();
            $table->string('original_name', 255);
            $table->string('display_name', 255);
            $table->string('stored_name', 120)->unique('email_assets_stored_name_unique');
            $table->string('mime_type', 80);
            $table->bigInteger('file_size');
            $table->string('storage_disk', 30)->default('local');
            $table->string('storage_path', 500);
            $table->string('public_url', 700);
            $table->foreignId('created_by_admin_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
            $table->index(['created_at', 'id'], 'email_assets_created_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('email_assets');
        Schema::dropIfExists('email_logs');
        Schema::dropIfExists('email_setting_versions');
        Schema::dropIfExists('email_settings');
        Schema::dropIfExists('email_template_revisions');
        Schema::dropIfExists('email_templates');
        Schema::dropIfExists('performance_reports');
        Schema::dropIfExists('automation_google_connections');
        Schema::dropIfExists('automation_webhook_tests');
        Schema::dropIfExists('automation_webhook_files');
        Schema::dropIfExists('automation_usage');
        Schema::dropIfExists('automation_deduplication');
        Schema::dropIfExists('automation_waits');
        Schema::dropIfExists('automation_node_executions');
        Schema::dropIfExists('automation_execution_events');
        Schema::dropIfExists('automation_executions');
        Schema::dropIfExists('automation_events');
        Schema::dropIfExists('automation_versions');
        Schema::dropIfExists('automations');
        Schema::dropIfExists('automation_folders');
    }
};
