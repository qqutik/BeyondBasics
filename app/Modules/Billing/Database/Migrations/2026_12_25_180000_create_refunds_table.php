<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('refunds', function (Blueprint $table): void {
            $table->id();
            // Also the idempotency key of the provider's call.
            $table->uuid('uuid')->unique();

            // restrict: refunds are financial records.
            $table->foreignId('order_id')->constrained('orders')->restrictOnDelete();
            // Null: everything that was left of the order.
            $table->foreignId('order_item_id')->nullable()->constrained('order_items')->restrictOnDelete();

            // Minor units, in the currency of the order.
            $table->unsignedInteger('amount');
            // Values live in RefundReasonEnum. No CHECK on purpose: a new reason is not a schema change.
            $table->string('reason', 32);
            // Id in the provider's system. Null until the provider has accepted the refund.
            $table->string('provider_refund_id')->nullable()->unique();
            $table->string('status', 16)->default('pending');
            $table->timestamps();

            // Postgres does not index FKs. order_item_id is covered by the partial index below.
            $table->index('order_id');
        });

        DB::statement("ALTER TABLE refunds ADD CONSTRAINT refunds_status_valid
            CHECK (status IN ('pending', 'succeeded', 'failed'))");
        DB::statement('ALTER TABLE refunds ADD CONSTRAINT refunds_amount_positive CHECK (amount > 0)');

        // While one refund is unfinished it is not known how much is left, so the next one has to wait.
        // The scheduler also reads unfinished refunds through this index.
        DB::statement("CREATE UNIQUE INDEX refunds_one_pending_per_order ON refunds (order_id) WHERE status = 'pending'");
        // An item is refunded once. A failed attempt may be repeated.
        DB::statement("CREATE UNIQUE INDEX refunds_item_once ON refunds (order_item_id)
            WHERE order_item_id IS NOT NULL AND status <> 'failed'");
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('refunds');
    }
};
