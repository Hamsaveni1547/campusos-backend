<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Period templates (working days, periods, breaks) can belong to one department: its HOD manages them and the
     * department's default is used when its timetables are generated. Empty = the college-wide template (admin).
     */
    public function up(): void
    {
        Schema::table('slot_templates', function (Blueprint $table) {
            $table->foreignId('department_id')->nullable()->after('institution_id')->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('slot_templates', function (Blueprint $table) {
            $table->dropConstrainedForeignId('department_id');
        });
    }
};
