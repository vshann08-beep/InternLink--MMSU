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
        Schema::create('certificates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('hti_id')->constrained('companies')->onDelete('cascade');
            $table->foreignId('student_id')->constrained('users')->onDelete('cascade');
            $table->string('title');
            $table->text('description')->nullable();
            $table->string('file_path');
            $table->string('file_name');
            $table->string('file_type', 50);
            $table->integer('file_size');
            $table->enum('certificate_type', ['completion', 'appreciation', 'excellence', 'other'])->default('other');
            $table->timestamp('issued_at');
            $table->timestamp('expires_at')->nullable();
            $table->boolean('is_downloadable')->default(true);
            $table->boolean('is_viewable')->default(true);
            $table->timestamp('student_viewed_at')->nullable();
            $table->timestamp('student_downloaded_at')->nullable();
            $table->timestamps();

            // Indexes for optimized queries
            $table->index(['hti_id', 'created_at']);
            $table->index(['student_id', 'created_at']);
            $table->index('certificate_type');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('certificates');
    }
};
