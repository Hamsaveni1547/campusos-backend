<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Scheme of evaluation of a course: CIE (internal) and SEE (semester-end exam) marks, the SEE paper and its
     * duration, and optional theory / lab / project components. Null = the default scheme (CIE 50, SEE 50).
     */
    public function up(): void
    {
        Schema::table('courses', function (Blueprint $table) {
            $table->json('evaluation')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('courses', function (Blueprint $table) {
            $table->dropColumn('evaluation');
        });
    }
};
