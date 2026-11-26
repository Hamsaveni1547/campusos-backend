<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The exam timetable generator remembers the last dates, sessions, free days and departments used for a cycle.
     */
    public function up(): void
    {
        Schema::table('exam_cycles', function (Blueprint $table) {
            $table->json('timetable_settings')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('exam_cycles', function (Blueprint $table) {
            $table->dropColumn('timetable_settings');
        });
    }
};
