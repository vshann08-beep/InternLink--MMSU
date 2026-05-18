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
        Schema::create('company_interns', function (Blueprint $table) {
            $table->id();
            
            // Company relationship
            $table->foreignId('company_id')->constrained()->onDelete('cascade');
            
            // Student/Intern relationship
            $table->string('student_id')->index();
            $table->foreignId('user_id')->nullable()->constrained()->onDelete('set null');
            
            // Application relationship (the approved application that created this intern record)
            $table->foreignId('application_id')->constrained('applications')->onDelete('cascade');
            
            // Coordinator who approved this
            $table->foreignId('approved_by')->constrained('users')->onDelete('cascade');
            
            // Internship details
            $table->string('position');
            $table->string('department')->nullable();
            $table->text('notes')->nullable();
            
            // Internship dates
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
            
            // Status tracking
            $table->enum('status', ['active', 'completed', 'terminated', 'on_leave'])->default('active');
            $table->timestamp('approved_at');
            
            // Performance tracking
            $table->decimal('performance_rating', 2, 1)->nullable(); // 0.0 - 5.0
            $table->text('evaluation_notes')->nullable();
            
            // Contact information (snapshot at time of approval)
            $table->string('student_email');
            $table->string('student_phone', 20)->nullable();
            $table->string('student_name');
            
            // RFID/Attendance
            $table->string('rfid_tag')->nullable()->index();
            $table->timestamp('rfid_registered_at')->nullable();
            
            // Metadata
            $table->json('credentials_snapshot')->nullable(); // Store student credentials at approval time
            $table->json('metadata')->nullable();
            
            $table->timestamps();
            
            // Unique constraint - one active intern record per student per company
            $table->unique(['company_id', 'student_id', 'status'], 'unique_active_intern');
            
            // Indexes for performance
            $table->index(['company_id', 'status']);
            $table->index(['student_id', 'status']);
            $table->index(['approved_by', 'created_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('company_interns');
    }
};
