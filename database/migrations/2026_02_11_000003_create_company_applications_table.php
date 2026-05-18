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
        Schema::create('company_applications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->onDelete('cascade'); // OJT/Intern who applied
            $table->foreignId('company_id')->constrained('companies')->onDelete('cascade'); // Company they applied to
            $table->string('position_applied')->nullable();
            $table->text('cover_letter')->nullable();
            $table->string('resume_path')->nullable();
            $table->enum('status', ['pending', 'reviewing', 'interview_scheduled', 'accepted', 'rejected', 'withdrawn'])->default('pending');
            $table->text('company_notes')->nullable(); // Notes from company about the applicant
            $table->text('rejection_reason')->nullable();
            $table->timestamp('applied_at')->useCurrent();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamp('interview_date')->nullable();
            $table->timestamp('decision_date')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->onDelete('set null'); // Company reviewer
            $table->timestamps();

            $table->unique(['user_id', 'company_id']); // Prevent duplicate applications
            $table->index('status');
            $table->index('applied_at');
            $table->index(['company_id', 'status']);
            $table->index(['user_id', 'status']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('company_applications');
    }
};
