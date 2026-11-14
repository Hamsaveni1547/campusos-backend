<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Paper items remember the pattern place they fill ("3.b") and whether the composer locked them; papers remember
     * where their questions came from (the setters' pool or the whole bank).
     */
    public function up(): void
    {
        Schema::table('question_paper_items', function (Blueprint $table) {
            $table->string('slot_key', 12)->nullable()->after('position');
            $table->boolean('locked')->default(false)->after('slot_key');
        });

        Schema::table('question_papers', function (Blueprint $table) {
            $table->string('source', 10)->nullable()->after('origin');
        });
    }

    public function down(): void
    {
        Schema::table('question_paper_items', function (Blueprint $table) {
            $table->dropColumn(['slot_key', 'locked']);
        });

        Schema::table('question_papers', function (Blueprint $table) {
            $table->dropColumn('source');
        });
    }
};
