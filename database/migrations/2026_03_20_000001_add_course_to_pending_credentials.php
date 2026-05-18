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
        if (!Schema::hasColumn('pending_credentials', 'course')) {
            Schema::table('pending_credentials', function (Blueprint $table) {
                $table->string('course')->nullable()->after('year_section');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasColumn('pending_credentials', 'course')) {
            Schema::table('pending_credentials', function (Blueprint $table) {
                $table->dropColumn('course');
            });
        }
    }
};
