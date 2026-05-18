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
            // Convert field_of_focus from string to JSON to support multiple fields
            if (Schema::hasColumn('users', 'field_of_focus')) {
                $table->json('field_of_focus')->nullable()->change();
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (Schema::hasColumn('users', 'field_of_focus')) {
                $table->string('field_of_focus')->nullable()->change();
            }
        });
    }
};
