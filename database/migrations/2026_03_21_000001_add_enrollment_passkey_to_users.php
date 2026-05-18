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
            // Add enrollment passkey for coordinators
            $table->string('enrollment_passkey', 6)->nullable()->after('coordinator_name');
            
            // Add coordinator fields if they don't exist
            if (!Schema::hasColumn('users', 'coordinator_id')) {
                $table->foreignId('coordinator_id')->nullable()->after('field_of_focus');
            }
            if (!Schema::hasColumn('users', 'coordinator_name')) {
                $table->string('coordinator_name')->nullable()->after('coordinator_id');
            }
            if (!Schema::hasColumn('users', 'field_of_focus')) {
                $table->string('field_of_focus')->nullable()->after('department');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['enrollment_passkey']);
        });
    }
};
