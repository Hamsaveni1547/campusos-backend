<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * University seat number (e.g. VTU USN), given by the university after admission. The college register number stays.
     */
    public function up(): void
    {
        Schema::table('students', function (Blueprint $table) {
            $table->string('university_no', 30)->nullable()->after('register_no');
            $table->unique(['institution_id', 'university_no']);
        });
    }

    public function down(): void
    {
        Schema::table('students', function (Blueprint $table) {
            $table->dropUnique(['institution_id', 'university_no']);
            $table->dropColumn('university_no');
        });
    }
};
