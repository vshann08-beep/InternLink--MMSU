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
        Schema::create('agreements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('hti_id')->constrained('companies')->onDelete('cascade');
            $table->foreignId('coordinator_id')->constrained('coordinators')->onDelete('cascade');
            $table->string('title');
            $table->text('description')->nullable();
            $table->string('agreement_number')->unique();
            $table->enum('type', ['moa', 'mou', 'contract', 'partnership'])->default('moa');
            $table->enum('status', ['draft', 'pending', 'under_review', 'approved', 'rejected', 'expired'])->default('draft');
            $table->string('file_path')->nullable();
            $table->string('original_filename')->nullable();
            $table->integer('file_size')->nullable();
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
            $table->text('terms_conditions')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->onDelete('set null');
            $table->text('notes')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();
            
            // Indexes for performance
            $table->index(['hti_id', 'status']);
            $table->index(['coordinator_id', 'status']);
            $table->index('agreement_number');
            $table->index('created_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('agreements');
    }
};
