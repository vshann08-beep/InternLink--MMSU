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
        // Table for credentials awaiting admin verification
        Schema::create('pending_credentials', function (Blueprint $table) {
            $table->id();
            $table->string('credential_id')->unique(); // Student ID or Employee ID
            $table->string('role'); // student, coordinator
            $table->string('password');
            $table->string('name');
            $table->string('email')->nullable();
            $table->string('department');
            $table->string('gender')->nullable();
            $table->string('year_section')->nullable(); // For students only
            $table->string('course')->nullable(); // For students only
            $table->text('additional_info')->nullable(); // JSON for extra data
            $table->enum('status', ['pending', 'verified', 'rejected'])->default('pending');
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->unsignedBigInteger('verified_by')->nullable(); // Admin user ID
            $table->text('rejection_reason')->nullable();
            $table->timestamp('rejected_at')->nullable();
            $table->unsignedBigInteger('rejected_by')->nullable(); // Admin user ID
            $table->timestamps();

            // Indexes for optimization
            $table->index('status');
            $table->index('role');
            $table->index('credential_id');
            $table->index('department');
        });

        // Add verification status to existing users table
        Schema::table('users', function (Blueprint $table) {
            $table->enum('verification_status', ['pending', 'verified', 'rejected'])->default('pending')->after('role');
            $table->timestamp('verified_at')->nullable()->after('verification_status');
            $table->unsignedBigInteger('verified_by')->nullable()->after('verified_at');
            $table->string('employee_id')->nullable()->after('student_id'); // For coordinators
            $table->string('gender')->nullable()->after('employee_id');
            $table->string('year_section')->nullable()->after('gender');
            $table->text('rejection_reason')->nullable()->after('year_section');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('pending_credentials');

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn([
                'verification_status',
                'verified_at',
                'verified_by',
                'employee_id',
                'gender',
                'year_section',
                'rejection_reason'
            ]);
        });
    }
};
