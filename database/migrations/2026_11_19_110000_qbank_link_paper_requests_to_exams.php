<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A paper-setting request is for one exam: a scheduled semester-end exam, or an IA test with its own title, date
     * and time. Papers built from the request carry the same exam, so the release window works for both.
     * `margin` = how many questions each setter gives per place in the paper (1 = a full set).
     */
    public function up(): void
    {
        Schema::table('paper_requests', function (Blueprint $table) {
            $table->foreignId('exam_schedule_id')->nullable()->after('paper_blueprint_id')->constrained()->nullOnDelete();
            $table->string('exam_title', 150)->nullable()->after('exam_schedule_id');
            $table->date('exam_date')->nullable()->after('exam_title');
            $table->time('starts_at')->nullable()->after('exam_date');
            $table->time('ends_at')->nullable()->after('starts_at');
            $table->decimal('margin', 3, 1)->default(1)->after('min_submissions');
        });

        Schema::table('question_papers', function (Blueprint $table) {
            $table->string('exam_title', 150)->nullable()->after('origin');
            $table->date('exam_date')->nullable()->after('exam_title');
            $table->time('starts_at')->nullable()->after('exam_date');
            $table->time('ends_at')->nullable()->after('starts_at');
        });
    }

    public function down(): void
    {
        Schema::table('question_papers', function (Blueprint $table) {
            $table->dropColumn(['exam_title', 'exam_date', 'starts_at', 'ends_at']);
        });

        Schema::table('paper_requests', function (Blueprint $table) {
            $table->dropConstrainedForeignId('exam_schedule_id');
            $table->dropColumn(['exam_title', 'exam_date', 'starts_at', 'ends_at', 'margin']);
        });
    }
};
