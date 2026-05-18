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
        Schema::table('users', function (Blueprint $table) {
            // Add status field for student verification workflow
            $table->enum('status', ['pending_verification', 'approved', 'rejected'])
                  ->default('pending_verification')
                  ->after('verification_status')
                  ->comment('Student account verification status');
            
            // Add verified_by_user_id for tracking who verified the student
            $table->foreignId('verified_by_user_id')
                  ->nullable()
                  ->after('status')
                  ->constrained('users')
                  ->nullOnDelete();
                  
            // Add verification_notes for storing rejection reasons or approval notes
            $table->text('verification_notes')
                  ->nullable()
                  ->after('verified_by_user_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropForeign(['verified_by_user_id']);
            $table->dropColumn(['status', 'verified_by_user_id', 'verification_notes']);
        });
    }
};
