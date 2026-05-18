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
        Schema::create('performance_evaluations', function (Blueprint $table) {
            $table->id();
            
            // Foreign Keys
            $table->foreignId('student_id')->constrained('users')->onDelete('cascade');
            $table->foreignId('company_intern_id')->constrained('company_interns')->onDelete('cascade');
            $table->foreignId('company_id')->constrained('companies')->onDelete('cascade');
            $table->foreignId('evaluator_id')->nullable()->constrained('users')->onDelete('set null');
            $table->foreignId('coordinator_id')->nullable()->constrained('users')->onDelete('set null');
            
            // Student Information (for PDF display)
            $table->string('trainee_name');
            $table->string('student_id_number');
            $table->string('course');
            $table->string('department');
            
            // Agency/Company Information
            $table->string('cooperating_agency');
            $table->text('agency_address')->nullable();
            $table->string('division_assigned')->nullable();
            $table->string('field_of_training')->nullable();
            
            // Training Period
            $table->date('training_start_date');
            $table->date('training_end_date');
            $table->integer('total_hours_rendered')->default(0);
            
            // Performance Criteria Ratings (1-100 scale, matching percentages)
            $table->integer('quality_of_work_rating')->default(0); // 20% weight
            $table->integer('quantity_of_work_rating')->default(0); // 20% weight
            $table->integer('dependability_rating')->default(0); // 10% weight
            $table->integer('judgment_rating')->default(0); // 10% weight
            $table->integer('cooperation_rating')->default(0); // 10% weight
            $table->integer('attendance_rating')->default(0); // 10% weight
            $table->integer('courtesy_rating')->default(0); // 10% weight
            $table->integer('safety_rating')->default(0); // 10% weight
            
            // Computed total (weighted average)
            $table->decimal('overall_rating', 5, 2)->default(0.00);
            $table->decimal('overall_percentage', 5, 2)->default(0.00);
            
            // Comments and Remarks
            $table->text('comments_remarks')->nullable();
            
            // Evaluator Information
            $table->string('evaluated_by_name');
            $table->string('evaluated_by_position')->nullable();
            $table->string('evaluated_by_signature')->nullable(); // Path to digital signature image
            $table->date('evaluation_date');
            
            // Status
            $table->enum('status', ['draft', 'submitted', 'reviewed', 'approved'])->default('draft');
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamp('approved_at')->nullable();
            
            // File attachment
            $table->string('pdf_file_path')->nullable();
            
            // Metadata
            $table->timestamps();
            $table->softDeletes();
            
            // Indexes
            $table->index(['company_id', 'status']);
            $table->index(['student_id', 'status']);
            $table->index(['coordinator_id', 'status']);
            $table->index('created_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('performance_evaluations');
    }
};
