<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::table('password_resets', function (Blueprint $table): void {
            $table->foreignId('organization_member_id')->nullable()->constrained()->cascadeOnDelete();
            $table->index('organization_member_id');
        });
    }

    public function down(): void
    {
        // A rollback must not turn previously scoped links into unrestricted links.
        DB::table('password_resets')->whereNotNull('organization_member_id')->whereNull('used_at')
            ->update(['used_at' => now()]);

        Schema::table('password_resets', function (Blueprint $table): void {
            $table->dropIndex(['organization_member_id']);
            $table->dropConstrainedForeignId('organization_member_id');
        });
    }
};
