<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A college can change a built-in role (HOD, Faculty…) for itself: the first change makes a college copy with the
     * same name that points back to the built-in role, and the college's holders move to the copy.
     */
    public function up(): void
    {
        Schema::table('roles', function (Blueprint $table) {
            $table->foreignId('customised_from_id')->nullable()->after('institution_id')->constrained('roles')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('roles', function (Blueprint $table) {
            $table->dropConstrainedForeignId('customised_from_id');
        });
    }
};
