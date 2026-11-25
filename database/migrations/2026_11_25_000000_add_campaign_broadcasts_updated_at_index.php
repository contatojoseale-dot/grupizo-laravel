<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A central de tarefas lista os disparos mais recentes por updated_at (App\Domain\Tasks\BackgroundTasks). */
return new class () extends Migration {
    public function up(): void
    {
        Schema::table('campaign_broadcasts', function (Blueprint $table): void {
            $table->index('updated_at', 'campaign_broadcasts_updated_at_index');
        });
    }

    public function down(): void
    {
        Schema::table('campaign_broadcasts', function (Blueprint $table): void {
            $table->dropIndex('campaign_broadcasts_updated_at_index');
        });
    }
};
