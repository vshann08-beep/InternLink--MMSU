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
        Schema::create('student_documents', function (Blueprint $table) {
            $table->id();
            $table->string('student_id')->index();
            $table->foreignId('user_id')->nullable()->constrained()->onDelete('cascade');
            $table->foreignId('application_id')->nullable()->constrained('applications')->onDelete('cascade');
            
            // Document categorization
            $table->string('document_type'); // resume, cover_letter, school_id, medical_certificate, recommendation_letter, etc.
            $table->string('document_name');
            $table->text('description')->nullable();
            
            // File storage
            $table->string('file_path');
            $table->string('original_filename');
            $table->string('file_extension', 10);
            $table->bigInteger('file_size'); // in bytes
            $table->string('mime_type');
            
            // Document status
            $table->enum('status', ['pending', 'verified', 'rejected', 'expired'])->default('pending');
            $table->text('verification_notes')->nullable();
            $table->foreignId('verified_by')->nullable()->constrained('users')->onDelete('set null');
            $table->timestamp('verified_at')->nullable();
            
            // Expiration for documents with validity period
            $table->date('valid_until')->nullable();
            
            // Metadata
            $table->string('uploaded_by_role')->default('student'); // student, coordinator, admin
            $table->json('metadata')->nullable(); // Additional flexible data
            
            $table->timestamps();
            
            // Indexes for efficient querying
            $table->index(['student_id', 'document_type']);
            $table->index(['status', 'document_type']);
            $table->index(['application_id', 'document_type']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('student_documents');
    }
};
