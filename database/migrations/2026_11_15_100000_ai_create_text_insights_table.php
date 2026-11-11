<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * AI tags on free text (feedback comments, complaints): sentiment, language and topics.
     * The text itself is not copied here; rows point back to their source.
     */
    public function up(): void
    {
        Schema::create('text_insights', function (Blueprint $table) {
            $table->id();
            $table->foreignId('institution_id')->constrained()->cascadeOnDelete();
            $table->string('source', 20);
            $table->unsignedBigInteger('source_id');
            $table->string('label', 200)->nullable();
            $table->foreignId('department_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('employee_id')->nullable()->constrained()->nullOnDelete();
            $table->string('sentiment', 10);
            $table->string('language', 10);
            $table->json('topics');
            $table->date('written_on');
            $table->timestamps();

            $table->unique(['source', 'source_id']);
            $table->index(['institution_id', 'written_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('text_insights');
    }
};
