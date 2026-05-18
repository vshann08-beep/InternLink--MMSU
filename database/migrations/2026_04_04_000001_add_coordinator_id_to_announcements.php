<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * @return void
     */
    public function up()
    {
        Schema::table('announcements', function (Blueprint $table) {
            // Add coordinator_id to target specific students
            // When null: visible to all students (global)
            // When set: visible only to students of this coordinator
            $table->unsignedBigInteger('coordinator_id')->nullable()->after('author_id');
            
            // Add index for faster queries
            $table->index('coordinator_id');
            
            // Add foreign key constraint (optional but recommended)
            // $table->foreign('coordinator_id')->references('id')->on('users')->onDelete('cascade');
        });
    }

    /**
     * Reverse the migrations.
     *
     * @return void
     */
    public function down()
    {
        Schema::table('announcements', function (Blueprint $table) {
            $table->dropIndex(['coordinator_id']);
            $table->dropColumn('coordinator_id');
        });
    }
};
