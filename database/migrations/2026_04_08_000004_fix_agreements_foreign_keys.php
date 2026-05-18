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
            // Drop the foreign key constraint on hti_id
            $table->dropForeign(['hti_id']);
            // Make hti_id nullable without foreign key constraint
            $table->unsignedBigInteger('hti_id')->nullable()->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('agreements', function (Blueprint $table) {
            $table->unsignedBigInteger('hti_id')->nullable(false)->change();
            $table->foreign('hti_id')->references('id')->on('companies')->onDelete('cascade');
        });
    }
};
