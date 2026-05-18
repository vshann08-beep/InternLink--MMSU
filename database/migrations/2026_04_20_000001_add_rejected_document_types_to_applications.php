<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('applications', function (Blueprint $table) {
            $table->json('rejected_document_types')->nullable()->after('notes')
                  ->comment('Document types that need to be reuploaded after rejection');
            $table->string('rejection_reason_category')->nullable()->after('rejected_document_types')
                  ->comment('Category of rejection: incomplete_requirements, not_qualified, etc.');
        });
    }

    public function down(): void
    {
        Schema::table('applications', function (Blueprint $table) {
            $table->dropColumn(['rejected_document_types', 'rejection_reason_category']);
        });
    }
};
