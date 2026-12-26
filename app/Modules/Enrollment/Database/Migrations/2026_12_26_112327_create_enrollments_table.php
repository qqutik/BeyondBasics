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
        Schema::create('enrollments', function (Blueprint $table): void {
            $table->id();

            // FKs to other modules at DB level only: no Eloquent relations across modules.
            // The version is the snapshot the student sees, whatever the author changes later.
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('course_id')->constrained('courses')->restrictOnDelete();
            $table->foreignId('course_version_id')->constrained('course_versions')->restrictOnDelete();

            // Values live in EnrollmentSourceEnum. No CHECK of the list on purpose: a new source is not a schema change.
            $table->string('source', 16);
            // Unique: the same payment may be reported more than once, but opens the course only once.
            $table->foreignId('order_item_id')->nullable()->unique()->constrained('order_items')->restrictOnDelete();

            // For a purchase this is the time of the payment, not of the insert: delayed lessons are counted from it.
            $table->timestamp('enrolled_at');
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();

            // Postgres does not index FKs. user_id is covered by the partial index below.
            $table->index('course_id');
        });

        DB::statement("ALTER TABLE enrollments ADD CONSTRAINT enrollments_purchase_has_order_item
            CHECK ((source = 'purchase') = (order_item_id IS NOT NULL))");
        DB::statement('ALTER TABLE enrollments ADD CONSTRAINT enrollments_revoked_after_enrolled
            CHECK (revoked_at >= enrolled_at)');

        // Revoked rows stay as history, so a refunded course can be bought again.
        DB::statement('CREATE UNIQUE INDEX enrollments_one_active_per_course ON enrollments (user_id, course_id)
            WHERE revoked_at IS NULL');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('enrollments');
    }
};
