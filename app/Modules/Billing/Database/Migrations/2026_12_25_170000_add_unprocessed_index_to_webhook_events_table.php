<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // Scheduler: "events that are still not processed". Small: a processed event leaves the index.
        DB::statement('CREATE INDEX webhook_events_unprocessed ON webhook_events (updated_at) WHERE processed_at IS NULL');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::statement('DROP INDEX webhook_events_unprocessed');
    }
};
