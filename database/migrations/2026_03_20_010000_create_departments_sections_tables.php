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
        // Departments table
        Schema::create('departments', function (Blueprint $table) {
            $table->id();
            $table->string('name'); // Information Technology, Computer Science
            $table->string('code')->unique(); // IT, CS
            $table->string('description')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        // Sections table
        Schema::create('sections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('department_id')->constrained('departments')->onDelete('cascade');
            $table->string('name'); // Section A, Section B
            $table->string('code'); // A, B
            $table->string('passkey')->unique(); // Unique passkey for each section
            $table->integer('max_students')->default(50);
            $table->integer('enrolled_count')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            
            $table->unique(['department_id', 'code']);
        });

        // Student Enrollments table
        Schema::create('student_enrollments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->onDelete('cascade');
            $table->foreignId('department_id')->constrained('departments');
            $table->foreignId('section_id')->constrained('sections');
            $table->string('passkey_used');
            $table->timestamp('enrolled_at');
            $table->foreignId('enrolled_by')->nullable()->constrained('users'); // Coordinator who gave the passkey
            $table->timestamps();
            
            $table->unique(['user_id']);
        });

        // Add section_id to users table for quick access
        Schema::table('users', function (Blueprint $table) {
            $table->foreignId('section_id')->nullable()->after('department');
            $table->boolean('is_enrolled')->default(false)->after('section_id');
            $table->timestamp('enrolled_at')->nullable()->after('is_enrolled');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropForeign(['section_id']);
            $table->dropColumn(['section_id', 'is_enrolled', 'enrolled_at']);
        });
        
        Schema::dropIfExists('student_enrollments');
        Schema::dropIfExists('sections');
        Schema::dropIfExists('departments');
    }
};
