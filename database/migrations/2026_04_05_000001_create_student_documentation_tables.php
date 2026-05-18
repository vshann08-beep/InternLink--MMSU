<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Student documentation folders
        Schema::create('student_doc_folders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->onDelete('cascade');
            $table->string('name');
            $table->text('description')->nullable();
            $table->string('color', 7)->default('#4CAF50');
            $table->timestamps();
            
            $table->index('user_id');
        });

        // Student documentation files
        Schema::create('student_doc_files', function (Blueprint $table) {
            $table->id();
            $table->foreignId('folder_id')->constrained('student_doc_folders')->onDelete('cascade');
            $table->foreignId('user_id')->constrained()->onDelete('cascade');
            $table->string('name');
            $table->string('original_name');
            $table->string('file_path');
            $table->string('mime_type');
            $table->bigInteger('size');
            $table->text('description')->nullable();
            $table->string('file_type', 20); // 'image', 'document', 'video', 'other'
            $table->timestamps();
            
            $table->index(['folder_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('student_doc_files');
        Schema::dropIfExists('student_doc_folders');
    }
};
