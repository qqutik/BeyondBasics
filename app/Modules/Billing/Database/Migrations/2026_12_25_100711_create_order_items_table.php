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
        Schema::create('order_items', function (Blueprint $table): void {
            $table->id();

            // restrict everywhere: items are financial records, nothing they point to may be hard-deleted.
            $table->foreignId('order_id')->constrained('orders')->restrictOnDelete();

            // FKs to Catalog and Identity at DB level only: no Eloquent relations across modules.
            // The version is the snapshot the student bought; the author is the one who earns from this sale,
            // even if the course changes hands later.
            $table->foreignId('course_id')->constrained('courses')->restrictOnDelete();
            $table->foreignId('course_version_id')->constrained('course_versions')->restrictOnDelete();
            $table->foreignId('author_id')->constrained('users')->restrictOnDelete();

            // Minor units, in the currency of the order. discount: this item's part of the order discount.
            $table->unsignedInteger('price');
            $table->unsignedInteger('discount')->default(0);
            $table->unsignedInteger('author_share');
            $table->unsignedInteger('platform_fee');

            // No timestamps: an item is written once, together with its order.

            // Also covers the order_id FK (Postgres does not index FKs).
            $table->unique(['order_id', 'course_id']);
            $table->index('course_id');
            $table->index('author_id');
        });

        // Postgres has no unsigned integers: "unsignedInteger" is a plain integer there, so enforce it.
        DB::statement('ALTER TABLE order_items ADD CONSTRAINT order_items_amounts_non_negative
            CHECK (price >= 0 AND discount >= 0 AND author_share >= 0 AND platform_fee >= 0)');
        // What the buyer paid is split between the author and the platform without a lost cent.
        DB::statement('ALTER TABLE order_items ADD CONSTRAINT order_items_shares_match
            CHECK (price - discount = author_share + platform_fee)');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('order_items');
    }
};
