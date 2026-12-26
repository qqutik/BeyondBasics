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
        Schema::create('lesson_progress', function (Blueprint $table): void {
            $table->foreignId('enrollment_id')->constrained('enrollments')->restrictOnDelete();
            // No FK on purpose: the author may delete the lesson, the student's version keeps it.
            $table->unsignedBigInteger('lesson_id');
            $table->unsignedInteger('watched_sec')->default(0);
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->primary(['enrollment_id', 'lesson_id']);
        });

        // Postgres has no unsigned integers.
        DB::statement('ALTER TABLE lesson_progress ADD CONSTRAINT lesson_progress_watched_sec_not_negative
            CHECK (watched_sec >= 0)');

        Schema::table('enrollments', function (Blueprint $table): void {
            $table->timestamp('completed_at')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('enrollments', function (Blueprint $table): void {
            $table->dropColumn('completed_at');
        });

        Schema::dropIfExists('lesson_progress');
    }
};
