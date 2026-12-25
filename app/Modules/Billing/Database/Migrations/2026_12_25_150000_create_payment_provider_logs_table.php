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
        Schema::create('payment_provider_logs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_id')->constrained('orders')->restrictOnDelete();
            // Values live in PaymentProviderEnum and PaymentProviderLogTypeEnum. No CHECK on purpose:
            // a new provider or call is a new enum case, not a schema change.
            $table->string('provider', 16);
            $table->string('type', 32);
            // Id in the provider's system. Null when the call failed before the object existed.
            $table->string('external_id')->nullable();
            $table->jsonb('request')->nullable();
            $table->jsonb('response');
            // Null when there was no response: timeout, no connection.
            $table->unsignedSmallInteger('http_status')->nullable();
            // Append-only, so there is no updated_at.
            $table->timestamp('created_at')->useCurrent();

            // "What happened with this order", in order. Also covers the order_id FK.
            $table->index(['order_id', 'created_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('payment_provider_logs');
    }
};
