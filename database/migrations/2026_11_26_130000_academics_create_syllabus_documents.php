<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * An official syllabus PDF of one semester of a programme's scheme: parsed in the background into subjects, reviewed
     * by the HOD, then saved into courses, units, outcomes, CO–PO mapping and the curriculum.
     */
    public function up(): void
    {
        Schema::create('syllabus_documents', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('institution_id')->constrained()->cascadeOnDelete();
            $table->foreignId('department_id')->constrained()->cascadeOnDelete();
            $table->foreignId('programme_id')->constrained()->cascadeOnDelete();
            $table->string('regulation', 50);
            $table->unsignedTinyInteger('semester');
            $table->foreignId('file_id')->constrained('files')->restrictOnDelete();
            $table->string('status', 12)->default('parsing'); // parsing | review | saved | failed
            $table->json('parsed')->nullable();
            $table->string('error', 300)->nullable();
            $table->foreignId('curriculum_id')->nullable()->constrained('curricula')->nullOnDelete();
            $table->timestamp('saved_at')->nullable();
            $table->foreignId('created_by')->nullable();
            $table->foreignId('updated_by')->nullable();
            $table->timestamps();
            $table->index(['programme_id', 'regulation', 'semester']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('syllabus_documents');
    }
};
