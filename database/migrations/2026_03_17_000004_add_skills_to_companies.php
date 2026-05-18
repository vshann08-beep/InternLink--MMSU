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
        // Add skills column to companies table
        Schema::table('companies', function (Blueprint $table) {
            if (!Schema::hasColumn('companies', 'skills')) {
                $table->text('skills')->nullable()->after('industry');
            }
        });

        // Add skills column to company_users table
        Schema::table('company_users', function (Blueprint $table) {
            if (!Schema::hasColumn('company_users', 'skills')) {
                $table->text('skills')->nullable()->after('position');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->dropColumn('skills');
        });

        Schema::table('company_users', function (Blueprint $table) {
            $table->dropColumn('skills');
        });
    }
};
