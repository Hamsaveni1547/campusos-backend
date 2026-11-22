<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Programme outcomes (PO1–PO12 and programme-specific PSOs) and how strongly each course outcome supports them
     * (CO–PO mapping, 1 low · 2 medium · 3 high).
     */
    public function up(): void
    {
        Schema::create('programme_outcomes', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('institution_id')->constrained()->cascadeOnDelete();
            $table->foreignId('programme_id')->constrained()->cascadeOnDelete();
            $table->string('code', 10);
            $table->string('title', 120);
            $table->string('description', 600)->nullable();
            $table->boolean('is_specific')->default(false);
            $table->unsignedSmallInteger('position')->default(0);
            $table->foreignId('created_by')->nullable();
            $table->foreignId('updated_by')->nullable();
            $table->timestamps();
            $table->unique(['programme_id', 'code']);
        });

        Schema::create('co_po_mappings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('institution_id')->constrained()->cascadeOnDelete();
            $table->foreignId('course_outcome_id')->constrained()->cascadeOnDelete();
            $table->foreignId('programme_outcome_id')->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('level');
            $table->timestamps();
            $table->unique(['course_outcome_id', 'programme_outcome_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('co_po_mappings');
        Schema::dropIfExists('programme_outcomes');
    }
};
