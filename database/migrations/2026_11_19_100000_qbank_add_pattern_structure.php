<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Paper patterns as a tree (sections → questions → parts with choice rules). The old flat `sections` stay and are
     * derived from the tree, so existing papers and the current generator keep working.
     */
    public function up(): void
    {
        Schema::table('paper_blueprints', function (Blueprint $table) {
            $table->json('structure')->nullable()->after('sections');
            $table->string('exam_kind', 30)->nullable()->after('name');
        });
    }

    public function down(): void
    {
        Schema::table('paper_blueprints', function (Blueprint $table) {
            $table->dropColumn(['structure', 'exam_kind']);
        });
    }
};
