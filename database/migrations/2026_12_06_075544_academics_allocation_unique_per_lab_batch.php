<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One teacher may take several lab batches of the same lab class, so the lab batch is part of the unique key.
     * (One teacher per section and subject for theory is checked when allocating.)
     */
    public function up(): void
    {
        Schema::table('faculty_allocations', function (Blueprint $table) {
            $table->unique(['offering_section_id', 'employee_id', 'component', 'lab_batch_id'], 'faculty_allocations_unique_batch');
            $table->dropUnique('faculty_allocations_unique');
        });
    }

    public function down(): void
    {
        Schema::table('faculty_allocations', function (Blueprint $table) {
            $table->unique(['offering_section_id', 'employee_id', 'component'], 'faculty_allocations_unique');
            $table->dropUnique('faculty_allocations_unique_batch');
        });
    }
};
