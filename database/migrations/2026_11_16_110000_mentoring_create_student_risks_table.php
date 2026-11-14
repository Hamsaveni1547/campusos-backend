<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Latest at-risk score per student (recomputed nightly and on demand), with the factors behind it.
     */
    public function up(): void
    {
        Schema::create('student_risks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('institution_id')->constrained()->cascadeOnDelete();
            $table->foreignId('student_id')->unique()->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('score');
            $table->string('level', 10);
            $table->json('factors');
            $table->json('reasons');
            $table->unsignedTinyInteger('previous_score')->nullable();
            $table->timestamp('computed_at');

            $table->index(['institution_id', 'level']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('student_risks');
    }
};
