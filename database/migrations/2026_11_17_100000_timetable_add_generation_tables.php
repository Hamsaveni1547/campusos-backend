<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Timetable generator: teacher unavailability, generation runs with their report, and locked / generated entries.
     */
    public function up(): void
    {
        Schema::create('teacher_unavailability', function (Blueprint $table) {
            $table->id();
            $table->foreignId('institution_id')->constrained()->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('day_of_week');
            $table->foreignId('time_slot_id')->constrained()->cascadeOnDelete();

            $table->unique(['employee_id', 'day_of_week', 'time_slot_id'], 'teacher_unavailability_unique');
        });

        Schema::create('timetable_generations', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('institution_id')->constrained()->cascadeOnDelete();
            $table->foreignId('term_id')->constrained()->cascadeOnDelete();
            $table->foreignId('department_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('slot_template_id')->constrained()->cascadeOnDelete();
            $table->json('options');
            $table->unsignedInteger('seed');
            $table->json('report');
            $table->foreignId('created_by')->nullable();
            $table->timestamps();
        });

        Schema::table('timetable_entries', function (Blueprint $table) {
            $table->boolean('is_locked')->default(false)->after('component');
            $table->foreignId('generation_id')->nullable()->after('is_locked')->constrained('timetable_generations')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('timetable_entries', function (Blueprint $table) {
            $table->dropConstrainedForeignId('generation_id');
            $table->dropColumn('is_locked');
        });
        Schema::dropIfExists('timetable_generations');
        Schema::dropIfExists('teacher_unavailability');
    }
};
