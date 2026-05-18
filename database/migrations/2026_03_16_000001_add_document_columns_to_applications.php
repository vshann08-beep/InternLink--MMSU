<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('applications', function (Blueprint $table) {
            $table->boolean('documents_verified')->default(false)->after('status');
            $table->timestamp('documents_completed_at')->nullable()->after('documents_verified');
            $table->json('document_status_snapshot')->nullable()->after('documents_completed_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('applications', function (Blueprint $table) {
            $table->dropColumn(['documents_verified', 'documents_completed_at', 'document_status_snapshot']);
        });
    }
};
