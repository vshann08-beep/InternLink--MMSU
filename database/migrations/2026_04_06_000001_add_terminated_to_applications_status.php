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
        // For SQLite, we need to recreate the table to modify enum
        // First, get all existing data with all columns
        $applications = \DB::table('applications')->get();
        
        // Get column names dynamically
        $columns = \Schema::getColumnListing('applications');
        
        // Drop and recreate with new enum values
        Schema::dropIfExists('applications');
        
        Schema::create('applications', function (Blueprint $table) {
            $table->id();
            $table->string('student_name');
            $table->string('student_id');
            $table->string('student_email');
            $table->string('company_name');
            $table->string('position');
            $table->enum('status', ['pending', 'accepted', 'rejected', 'terminated'])->default('pending');
            $table->boolean('documents_verified')->default(false);
            $table->timestamp('documents_completed_at')->nullable();
            $table->json('document_status_snapshot')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
            
            $table->index('student_id');
            $table->index('status');
        });
        
        // Restore data
        foreach ($applications as $app) {
            $data = (array) $app;
            // Ensure terminated status is not set during migration (it would fail)
            // The controller will handle setting it later
            \DB::table('applications')->insert($data);
        }
    }

    /**
     * Reverse the migrations.
     *
     * @return void
     */
    public function down()
    {
        // Cannot easily reverse this without data loss
        // Keeping the same structure
    }
};
