<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('webhook_events', function (Blueprint $table): void {
            $table->id();
            // Values live in PaymentProviderEnum. No CHECK on purpose: a new provider is a new enum case.
            $table->string('provider', 16);
            // Id of the event in the provider's system.
            $table->string('event_id');
            // The provider's own name. Not an enum: the provider may send types we do not know.
            $table->string('type');
            $table->jsonb('payload');
            // Null until the job has applied the event.
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();

            // Providers deliver the same event more than once. Ids of different providers may collide.
            $table->unique(['provider', 'event_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('webhook_events');
    }
};
