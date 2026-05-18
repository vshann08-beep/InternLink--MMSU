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
        Schema::table('agreements', function (Blueprint $table) {
            $table->enum('direction', ['hti_to_coordinator', 'coordinator_to_hti'])
                  ->default('hti_to_coordinator')
                  ->after('coordinator_id')
                  ->comment('Indicates the direction of the agreement flow');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('agreements', function (Blueprint $table) {
            $table->dropColumn('direction');
        });
    }
};
