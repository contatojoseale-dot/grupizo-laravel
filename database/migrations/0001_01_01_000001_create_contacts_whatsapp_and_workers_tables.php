<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::create('contacts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('client_id')->constrained('clients')->cascadeOnDelete();
            $table->string('name', 120)->nullable();
            $table->string('email', 190)->nullable();
            $table->string('phone', 24);
            $table->string('phone_normalized', 15);
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
            $table->unique(['client_id', 'phone_normalized'], 'contacts_client_phone_unique');
            $table->index(['client_id', 'created_at'], 'contacts_client_created_index');
            $table->index(['client_id', 'name'], 'contacts_client_name_index');
            $table->index(['client_id', 'email'], 'contacts_client_email_index');
        });

        Schema::create('contact_tags', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('client_id')->constrained('clients')->cascadeOnDelete();
            $table->string('name', 60);
            $table->timestampTz('created_at')->useCurrent();
            $table->unique(['client_id', 'name'], 'contact_tags_client_name_unique');
            $table->index('client_id', 'contact_tags_client_index');
        });

        Schema::create('contact_tag_assignments', function (Blueprint $table): void {
            $table->foreignId('contact_id')->constrained('contacts')->cascadeOnDelete();
            $table->foreignId('tag_id')->constrained('contact_tags')->cascadeOnDelete();
            $table->timestampTz('created_at')->useCurrent();
            $table->primary(['contact_id', 'tag_id']);
            $table->index('tag_id', 'contact_tag_assignments_tag_index');
        });

        Schema::create('user_blacklist', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('name', 120)->nullable();
            $table->string('phone', 24);
            $table->string('phone_normalized', 15);
            $table->string('reason', 240)->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
            $table->unique(['user_id', 'phone_normalized'], 'user_blacklist_user_phone_unique');
            $table->index(['user_id', 'created_at'], 'user_blacklist_user_created_index');
        });

        Schema::create('whatsapp_accounts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('client_id')->constrained('clients')->cascadeOnDelete();
            $table->char('connection_id', 32)->unique('whatsapp_accounts_connection_id_unique');
            $table->string('display_name', 100)->nullable();
            $table->string('phone_number', 32)->nullable();
            $table->string('connection_status', 12)->default('registered');
            $table->timestampTz('connected_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
            $table->unique(['client_id', 'phone_number'], 'whatsapp_accounts_client_phone_unique');
            $table->index('client_id', 'whatsapp_accounts_client_id_index');
        });

        Schema::create('whatsapp_connection_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('whatsapp_account_id')->constrained('whatsapp_accounts')->cascadeOnDelete();
            $table->string('previous_status', 12)->nullable();
            $table->string('status', 12);
            $table->string('source', 9)->default('connector');
            $table->string('error_summary', 500)->nullable();
            $table->timestampTz('recorded_at')->useCurrent();
            $table->index(['whatsapp_account_id', 'recorded_at'], 'whatsapp_connection_events_account_time_index');
            $table->index(['status', 'recorded_at'], 'whatsapp_connection_events_status_time_index');
        });

        Schema::create('whatsapp_group_catalog', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('whatsapp_account_id')->constrained('whatsapp_accounts')->cascadeOnDelete();
            $table->string('group_jid', 100)->index('whatsapp_group_catalog_group_jid_index');
            $table->string('entity_type', 9)->default('group');
            $table->string('group_name', 120);
            $table->text('group_description')->nullable();
            $table->string('picture_url', 2048)->nullable();
            $table->string('invite_url', 2048)->nullable();
            $table->smallInteger('member_count')->default(0);
            $table->string('availability_status', 12)->default('active');
            $table->timestampTz('unavailable_since')->nullable();
            $table->string('last_access_error_code', 64)->nullable();
            $table->timestampTz('last_synced_at')->useCurrent();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
            $table->unique(['whatsapp_account_id', 'group_jid'], 'whatsapp_group_catalog_account_group_unique');
            $table->index(['whatsapp_account_id', 'group_name'], 'whatsapp_group_catalog_account_name_index');
            $table->index(['whatsapp_account_id', 'availability_status', 'group_name'], 'whatsapp_group_catalog_account_availability_index');
        });

        Schema::create('worker_nodes', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 80);
            $table->char('token_hash', 64)->nullable()->unique('worker_nodes_token_hash_unique');
            $table->char('pairing_hash', 64)->nullable()->unique('worker_nodes_pairing_hash_unique');
            $table->timestampTz('pairing_expires_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('paired_at')->nullable();
            $table->timestampTz('last_seen_at')->nullable();
            $table->timestampTz('tunnel_seen_at')->nullable();
            $table->string('version', 40)->nullable();
            $table->text('metrics_json')->nullable();
            $table->timestampTz('metrics_at')->nullable();
            $table->timestampTz('revoked_at')->nullable();
        });

        Schema::create('egress_jobs', function (Blueprint $table): void {
            $table->id();
            $table->string('kind', 16);
            $table->text('payload_ciphertext');
            $table->string('status', 16)->default('queued');
            $table->foreignId('worker_id')->nullable()->constrained('worker_nodes')->nullOnDelete();
            $table->char('lease_token', 32)->nullable();
            $table->timestampTz('lease_until')->nullable();
            $table->text('result_ciphertext')->nullable();
            $table->string('error', 400)->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('expires_at');
            $table->timestampTz('completed_at')->nullable();
            $table->index(['status', 'created_at'], 'egress_jobs_queue');
        });

        Schema::create('egress_settings', function (Blueprint $table): void {
            $table->smallInteger('id')->primary();
            $table->boolean('allow_direct_fallback')->default(false);
            $table->timestampTz('updated_at')->useCurrent();
        });

        DB::table('egress_settings')->insert([
            'id' => 1,
            'allow_direct_fallback' => false,
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('egress_settings');
        Schema::dropIfExists('egress_jobs');
        Schema::dropIfExists('worker_nodes');
        Schema::dropIfExists('whatsapp_group_catalog');
        Schema::dropIfExists('whatsapp_connection_events');
        Schema::dropIfExists('whatsapp_accounts');
        Schema::dropIfExists('user_blacklist');
        Schema::dropIfExists('contact_tag_assignments');
        Schema::dropIfExists('contact_tags');
        Schema::dropIfExists('contacts');
    }
};
