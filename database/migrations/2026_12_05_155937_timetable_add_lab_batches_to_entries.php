<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A period can hold one class for the whole section, or one class per lab batch (all batches of a section in their
     * labs at the same time). `batch_key` is 0 for whole-section classes, so the unique key still allows only one of those.
     */
    public function up(): void
    {
        Schema::table('timetable_entries', function (Blueprint $table) {
            // Restrict (not "set null"): MySQL cannot compute batch_key from a column a foreign key may change. Lab batches
            // used by a timetable are cleared from it before the batches are replaced (SectionPlanService).
            $table->foreignId('lab_batch_id')->nullable()->after('component')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('batch_key')->storedAs('coalesce(`lab_batch_id`, 0)')->after('lab_batch_id');
            // Added before the old key is dropped: the timetable_id foreign key needs an index that starts with it.
            $table->unique(['timetable_id', 'day_of_week', 'time_slot_id', 'batch_key'], 'timetable_entries_slot_batch_unique');
        });

        Schema::table('timetable_entries', function (Blueprint $table) {
            $table->dropUnique('timetable_entries_slot_unique');
        });
    }

    public function down(): void
    {
        Schema::table('timetable_entries', function (Blueprint $table) {
            $table->unique(['timetable_id', 'day_of_week', 'time_slot_id'], 'timetable_entries_slot_unique');
        });

        Schema::table('timetable_entries', function (Blueprint $table) {
            $table->dropUnique('timetable_entries_slot_batch_unique');
            $table->dropColumn('batch_key');
            $table->dropConstrainedForeignId('lab_batch_id');
        });
    }
};
