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
        Schema::create('intern_evaluations', function (Blueprint $table) {
            $table->id();
            
            // Relationships
            $table->unsignedBigInteger('company_intern_id');
            $table->unsignedBigInteger('student_id');
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('evaluated_by');
            
            // Evaluation Type
            $table->string('evaluation_type')->default('monthly'); // monthly, final, milestone, ad_hoc
            $table->date('evaluation_period_start')->nullable();
            $table->date('evaluation_period_end')->nullable();
            
            // Performance Ratings (1-5 scale)
            $table->tinyInteger('technical_skills_rating')->nullable();
            $table->tinyInteger('communication_rating')->nullable();
            $table->tinyInteger('teamwork_rating')->nullable();
            $table->tinyInteger('punctuality_rating')->nullable();
            $table->tinyInteger('initiative_rating')->nullable();
            $table->tinyInteger('problem_solving_rating')->nullable();
            $table->tinyInteger('adaptability_rating')->nullable();
            $table->tinyInteger('professionalism_rating')->nullable();
            
            // Overall Assessment
            $table->decimal('overall_rating', 3, 2)->nullable();
            $table->decimal('overall_percentage', 5, 2)->nullable();
            $table->string('recommendation_status')->nullable(); // highly_recommended, recommended, conditional, not_recommended
            
            // Detailed Feedback
            $table->text('strengths')->nullable();
            $table->text('areas_for_improvement')->nullable();
            $table->text('general_feedback')->nullable();
            $table->text('goals_set')->nullable();
            $table->text('goals_achieved')->nullable();
            
            // Progress Tracking
            $table->integer('tasks_completed')->default(0);
            $table->integer('tasks_total')->default(0);
            $table->decimal('hours_logged', 8, 2)->default(0);
            $table->decimal('attendance_percentage', 5, 2)->default(0);
            $table->integer('documents_submitted')->default(0);
            $table->integer('documents_verified')->default(0);
            
            // Sharing Status
            $table->boolean('is_draft')->default(true);
            $table->boolean('is_shared_with_student')->default(false);
            $table->boolean('is_shared_with_coordinator')->default(false);
            $table->timestamp('submitted_at')->nullable();
            
            $table->timestamps();
            
            // Indexes for optimized queries
            $table->index(['company_id', 'evaluation_type']);
            $table->index(['student_id', 'company_id']);
            $table->index(['company_intern_id', 'evaluation_type']);
            $table->index(['is_draft', 'company_id']);
            $table->index(['is_shared_with_coordinator', 'is_draft']);
            $table->index(['evaluation_period_start', 'evaluation_period_end']);
            $table->index(['overall_rating']);
            $table->index(['created_at']);
            
            // Foreign keys
            $table->foreign('company_intern_id')
                  ->references('id')
                  ->on('company_interns')
                  ->onDelete('cascade');
            
            $table->foreign('student_id')
                  ->references('id')
                  ->on('users')
                  ->onDelete('cascade');
            
            $table->foreign('company_id')
                  ->references('id')
                  ->on('companies')
                  ->onDelete('cascade');
            
            $table->foreign('evaluated_by')
                  ->references('id')
                  ->on('users')
                  ->onDelete('cascade');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('intern_evaluations');
    }
};
