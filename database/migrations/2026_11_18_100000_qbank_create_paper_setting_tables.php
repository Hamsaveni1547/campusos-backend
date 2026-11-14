<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Paper-setting workflow: a request to selected setters, each setter's submission, and links from
     * questions (submitted by a setter, with weightage) and papers (built for a request) back to it.
     */
    public function up(): void
    {
        Schema::create('paper_requests', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('institution_id')->constrained()->cascadeOnDelete();
            $table->foreignId('course_id')->constrained()->cascadeOnDelete();
            $table->foreignId('paper_blueprint_id')->constrained()->cascadeOnDelete();
            $table->string('title', 150);
            $table->date('deadline');
            $table->string('instructions', 2000)->nullable();
            $table->unsignedTinyInteger('min_submissions')->default(3);
            $table->string('status', 20)->default('open');
            $table->foreignId('final_paper_id')->nullable()->constrained('question_papers')->nullOnDelete();
            $table->foreignId('created_by')->nullable();
            $table->foreignId('updated_by')->nullable();
            $table->timestamps();
        });

        Schema::create('paper_request_setters', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('institution_id')->constrained()->cascadeOnDelete();
            $table->foreignId('paper_request_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('status', 20)->default('invited');
            $table->timestamp('submitted_at')->nullable();
            $table->foreignId('created_by')->nullable();
            $table->foreignId('updated_by')->nullable();
            $table->timestamps();

            $table->unique(['paper_request_id', 'user_id']);
        });

        Schema::table('questions', function (Blueprint $table) {
            $table->foreignId('paper_request_setter_id')->nullable()->after('status')->constrained('paper_request_setters')->nullOnDelete();
            $table->unsignedTinyInteger('weightage')->nullable()->after('paper_request_setter_id');
        });

        Schema::table('question_papers', function (Blueprint $table) {
            $table->foreignId('paper_request_id')->nullable()->after('exam_schedule_id')->constrained('paper_requests')->nullOnDelete();
            $table->string('origin', 20)->nullable()->after('paper_request_id');
        });
    }

    public function down(): void
    {
        Schema::table('question_papers', function (Blueprint $table) {
            $table->dropConstrainedForeignId('paper_request_id');
            $table->dropColumn('origin');
        });
        Schema::table('questions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('paper_request_setter_id');
            $table->dropColumn('weightage');
        });
        Schema::dropIfExists('paper_request_setters');
        Schema::dropIfExists('paper_requests');
    }
};
