<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Which previous qualifications (SSLC, PUC, degree) an admission cycle asks for, whether each is required and which
     * of its fields are mandatory: [{level, required, fields[]}]. Null = none asked (the single academic block).
     */
    public function up(): void
    {
        Schema::table('admission_cycles', function (Blueprint $table) {
            $table->json('qualifications')->nullable()->after('required_documents');
        });
    }

    public function down(): void
    {
        Schema::table('admission_cycles', function (Blueprint $table) {
            $table->dropColumn('qualifications');
        });
    }
};
