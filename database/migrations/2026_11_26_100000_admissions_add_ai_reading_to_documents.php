<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * AI reading of an admission document runs in the background; its state and result live on the document.
     */
    public function up(): void
    {
        Schema::table('application_documents', function (Blueprint $table) {
            $table->string('ai_status', 10)->nullable()->after('status'); // reading | done | failed
            $table->json('ai_result')->nullable()->after('ai_status');
            $table->string('ai_error', 300)->nullable()->after('ai_result');
            $table->timestamp('ai_checked_at')->nullable()->after('ai_error');
        });
    }

    public function down(): void
    {
        Schema::table('application_documents', function (Blueprint $table) {
            $table->dropColumn(['ai_status', 'ai_result', 'ai_error', 'ai_checked_at']);
        });
    }
};
