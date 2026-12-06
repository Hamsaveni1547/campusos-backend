<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Teaching-hour limits per teacher (empty = the institution's limit), recorded overrides of those limits, and lab
     * batches: a section split into 1–4 groups for practicals, each student in one batch per term.
     */
    public function up(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->unsignedTinyInteger('max_weekly_hours')->nullable()->after('specialization');
            $table->unsignedTinyInteger('max_daily_hours')->nullable()->after('max_weekly_hours');
        });

        Schema::table('faculty_allocations', function (Blueprint $table) {
            $table->string('override_reason', 500)->nullable()->after('weekly_hours');
            $table->foreignId('overridden_by')->nullable()->after('override_reason')->constrained('users')->nullOnDelete();
        });

        Schema::create('lab_batches', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('institution_id')->constrained()->cascadeOnDelete();
            $table->foreignId('term_id')->constrained()->restrictOnDelete();
            $table->foreignId('section_id')->constrained()->cascadeOnDelete();
            $table->string('name', 20);
            $table->unsignedSmallInteger('capacity')->nullable();
            $table->foreignId('created_by')->nullable();
            $table->foreignId('updated_by')->nullable();
            $table->timestamps();
            $table->unique(['term_id', 'section_id', 'name']);
        });

        Schema::create('lab_batch_students', function (Blueprint $table) {
            $table->id();
            $table->foreignId('institution_id')->constrained()->cascadeOnDelete();
            $table->foreignId('lab_batch_id')->constrained()->cascadeOnDelete();
            $table->foreignId('term_id')->constrained()->restrictOnDelete();
            $table->foreignId('student_id')->constrained()->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['term_id', 'student_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lab_batch_students');
        Schema::dropIfExists('lab_batches');

        Schema::table('faculty_allocations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('overridden_by');
            $table->dropColumn('override_reason');
        });

        Schema::table('employees', function (Blueprint $table) {
            $table->dropColumn(['max_weekly_hours', 'max_daily_hours']);
        });
    }
};
