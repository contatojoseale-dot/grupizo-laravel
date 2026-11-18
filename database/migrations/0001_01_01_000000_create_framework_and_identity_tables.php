<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::create('cache', function (Blueprint $table): void {
            $table->string('key')->primary();
            $table->mediumText('value');
            $table->integer('expiration')->index();
        });

        Schema::create('cache_locks', function (Blueprint $table): void {
            $table->string('key')->primary();
            $table->string('owner');
            $table->integer('expiration')->index();
        });

        Schema::create('jobs', function (Blueprint $table): void {
            $table->id();
            $table->string('queue')->index();
            $table->longText('payload');
            $table->unsignedTinyInteger('attempts');
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at');
            $table->unsignedInteger('created_at');
        });

        Schema::create('job_batches', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('name');
            $table->integer('total_jobs');
            $table->integer('pending_jobs');
            $table->integer('failed_jobs');
            $table->longText('failed_job_ids');
            $table->mediumText('options')->nullable();
            $table->integer('cancelled_at')->nullable();
            $table->integer('created_at');
            $table->integer('finished_at')->nullable();
        });

        Schema::create('failed_jobs', function (Blueprint $table): void {
            $table->id();
            $table->string('uuid')->unique();
            $table->text('connection');
            $table->text('queue');
            $table->longText('payload');
            $table->longText('exception');
            $table->timestampTz('failed_at')->useCurrent();
        });

        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('email', 254)->unique('users_email_unique');
            $table->string('password_hash', 255);
            $table->string('profile_type', 2)->nullable();
            $table->string('first_name', 100)->nullable();
            $table->string('last_name', 100)->nullable();
            $table->string('company_name', 255)->nullable();
            $table->char('document_hash', 64)->nullable()->unique('users_document_hash_unique');
            $table->text('document_encrypted')->nullable();
            $table->string('acquisition_source', 32)->nullable();
            $table->string('acquisition_other', 255)->nullable();
            $table->timestampTz('email_verified_at')->nullable();
            $table->string('plan_code', 50)->default('free');
            $table->string('locale', 5)->default('pt-BR');
            $table->integer('session_version')->default(1);
            $table->text('totp_secret_ciphertext')->nullable();
            $table->timestampTz('totp_enabled_at')->nullable();
            $table->bigInteger('totp_last_step')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
        });

        Schema::create('user_settings', function (Blueprint $table): void {
            $table->foreignId('user_id')->primary()->constrained('users')->cascadeOnDelete();
            $table->string('phone', 32)->nullable();
            $table->string('timezone', 64)->default('America/Sao_Paulo');
            $table->string('language', 12)->default('pt-BR');
            $table->string('appearance_theme', 8)->default('dark');
            $table->text('profile_image_path')->nullable();
            $table->boolean('notify_whatsapp_failure')->default(true);
            $table->boolean('notify_report_ready')->default(true);
            $table->boolean('notify_automation_problem')->default(true);
            $table->boolean('notify_team_changes')->default(true);
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
        });

        Schema::create('user_sessions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->char('session_hash', 64)->unique('user_sessions_hash_unique');
            $table->string('user_agent', 500)->default('');
            $table->char('ip_hash', 64);
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('last_seen_at')->useCurrent();
            $table->timestampTz('revoked_at')->nullable();
            $table->index(['user_id', 'revoked_at', 'last_seen_at'], 'user_sessions_user_active_index');
        });

        Schema::create('user_recovery_codes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->char('code_hash', 64);
            $table->timestampTz('used_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->unique(['user_id', 'code_hash'], 'user_recovery_codes_user_code_unique');
        });

        Schema::create('email_verifications', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->char('selector', 18)->unique('email_verifications_selector_unique');
            $table->char('token_hash', 64);
            $table->timestampTz('expires_at');
            $table->timestampTz('used_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->index('user_id', 'email_verifications_user_id_index');
        });

        Schema::create('password_resets', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->char('selector', 18)->unique('password_resets_selector_unique');
            $table->char('token_hash', 64);
            $table->timestampTz('expires_at');
            $table->timestampTz('used_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->index('user_id', 'password_resets_user_id_index');
        });

        Schema::create('auth_throttles', function (Blueprint $table): void {
            $table->string('action_name', 32);
            $table->char('identifier_hash', 64);
            $table->smallInteger('attempts')->default(0);
            $table->smallInteger('lock_level')->default(0);
            $table->timestampTz('first_attempt_at');
            $table->timestampTz('locked_until')->nullable()->index('auth_throttles_locked_until_index');
            $table->timestampTz('updated_at')->useCurrent();
            $table->primary(['action_name', 'identifier_hash']);
        });

        Schema::create('organizations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('owner_user_id')->unique('organizations_owner_unique')->constrained('users')->cascadeOnDelete();
            $table->string('name', 255);
            $table->string('legal_name', 255)->nullable();
            $table->char('document_hash', 64)->nullable();
            $table->text('document_encrypted')->nullable();
            $table->string('admin_email', 254)->nullable();
            $table->string('phone', 32)->nullable();
            $table->text('logo_path')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
        });

        Schema::create('organization_members', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->cascadeOnDelete();
            $table->string('invited_name', 200);
            $table->string('email', 254);
            $table->string('role', 6)->default('member');
            $table->boolean('all_clients')->default(false);
            $table->string('status', 8)->default('pending');
            $table->char('invite_selector', 18)->nullable()->unique('organization_members_selector_unique');
            $table->char('invite_token_hash', 64)->nullable();
            $table->timestampTz('invite_expires_at')->nullable();
            $table->foreignId('invited_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('accepted_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
            $table->unique(['organization_id', 'email'], 'organization_members_email_unique');
            $table->unique(['organization_id', 'user_id'], 'organization_members_user_unique');
            $table->index(['user_id', 'status'], 'organization_members_user_status_index');
        });

        Schema::create('clients', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('name', 120);
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
            $table->unique(['user_id', 'name'], 'clients_user_name_unique');
            $table->index('user_id', 'clients_user_id_index');
        });

        Schema::create('member_client_access', function (Blueprint $table): void {
            $table->foreignId('organization_member_id')->constrained('organization_members')->cascadeOnDelete();
            $table->foreignId('client_id')->constrained('clients')->cascadeOnDelete();
            $table->timestampTz('created_at')->useCurrent();
            $table->primary(['organization_member_id', 'client_id']);
            $table->index('client_id', 'member_client_access_client_index');
        });

        Schema::create('installation_administrators', function (Blueprint $table): void {
            $table->foreignId('user_id')->primary()->constrained('users')->restrictOnDelete();
            $table->timestampTz('created_at')->useCurrent();
        });

        Schema::create('installation_configuration_writes', function (Blueprint $table): void {
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->string('operation_key', 64);
            $table->timestampTz('created_at')->useCurrent();
            $table->primary(['user_id', 'operation_key']);
        });

        Schema::create('security_audit_log', function (Blueprint $table): void {
            $table->id();
            $table->string('event_name', 64)->index('security_audit_log_event_name_index');
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('organization_id')->nullable()->constrained('organizations')->nullOnDelete();
            $table->string('event_category', 24)->default('security');
            $table->string('request_id', 64)->nullable()->index('security_audit_request_index');
            $table->string('execution_id', 120)->nullable();
            $table->char('ip_hash', 64);
            $table->char('user_agent_hash', 64);
            $table->jsonb('context_json')->nullable();
            $table->timestampTz('expires_at')->nullable();
            $table->boolean('legal_hold')->default(false);
            $table->timestampTz('created_at')->useCurrent();
            $table->index('user_id', 'security_audit_log_user_id_index');
            $table->index(['organization_id', 'event_category', 'created_at'], 'security_audit_organization_category_created_index');
        });

        DB::statement(<<<'SQL'
            CREATE VIEW effective_client_access AS
            SELECT DISTINCT
                organization_members.user_id,
                clients.id AS client_id,
                organizations.id AS organization_id,
                organization_members.role
            FROM organization_members
            INNER JOIN organizations ON organizations.id = organization_members.organization_id
            INNER JOIN clients ON clients.user_id = organizations.owner_user_id
            LEFT JOIN member_client_access
                ON member_client_access.organization_member_id = organization_members.id
                AND member_client_access.client_id = clients.id
            WHERE organization_members.user_id IS NOT NULL
              AND organization_members.status = 'active'
              AND (
                  organization_members.role = 'owner'
                  OR organization_members.all_clients = TRUE
                  OR member_client_access.client_id IS NOT NULL
              )
            SQL);
    }

    public function down(): void
    {
        DB::statement('DROP VIEW IF EXISTS effective_client_access');
        Schema::dropIfExists('security_audit_log');
        Schema::dropIfExists('installation_configuration_writes');
        Schema::dropIfExists('installation_administrators');
        Schema::dropIfExists('member_client_access');
        Schema::dropIfExists('clients');
        Schema::dropIfExists('organization_members');
        Schema::dropIfExists('organizations');
        Schema::dropIfExists('auth_throttles');
        Schema::dropIfExists('password_resets');
        Schema::dropIfExists('email_verifications');
        Schema::dropIfExists('user_recovery_codes');
        Schema::dropIfExists('user_sessions');
        Schema::dropIfExists('user_settings');
        Schema::dropIfExists('users');
        Schema::dropIfExists('failed_jobs');
        Schema::dropIfExists('job_batches');
        Schema::dropIfExists('jobs');
        Schema::dropIfExists('cache_locks');
        Schema::dropIfExists('cache');
    }
};
