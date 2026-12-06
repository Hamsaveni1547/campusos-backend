<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A lab teacher is allocated to one lab batch of the class (empty = the whole section, when it has no batches).
     * Existing lab allocations are matched to the section's batches in order (first teacher → B1, …); nothing is deleted.
     */
    public function up(): void
    {
        Schema::table('faculty_allocations', function (Blueprint $table) {
            $table->foreignId('lab_batch_id')->nullable()->after('employee_id')->constrained()->cascadeOnDelete();
        });

        $labs = DB::table('faculty_allocations')
            ->join('offering_sections', 'offering_sections.id', '=', 'faculty_allocations.offering_section_id')
            ->join('course_offerings', 'course_offerings.id', '=', 'offering_sections.course_offering_id')
            ->where('faculty_allocations.component', 'lab')
            ->orderBy('faculty_allocations.id')
            ->get(['faculty_allocations.id', 'faculty_allocations.offering_section_id', 'offering_sections.section_id', 'course_offerings.term_id'])
            ->groupBy('offering_section_id');

        foreach ($labs as $allocations) {
            $first = $allocations->first();
            $batches = DB::table('lab_batches')->where('section_id', $first->section_id)->where('term_id', $first->term_id)->orderBy('name')->pluck('id')->values();

            foreach ($allocations->values() as $i => $allocation) {
                if (isset($batches[$i])) {
                    DB::table('faculty_allocations')->where('id', $allocation->id)->update(['lab_batch_id' => $batches[$i]]);
                }
            }
        }
    }

    public function down(): void
    {
        Schema::table('faculty_allocations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('lab_batch_id');
        });
    }
};
