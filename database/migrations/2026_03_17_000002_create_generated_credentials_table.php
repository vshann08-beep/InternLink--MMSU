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
        Schema::create('generated_credentials', function (Blueprint $table) {
            $table->id();
            $table->string('credential_id')->unique(); // Unique ID (e.g., 11-0001, 22-0001)
            $table->string('role'); // student, coordinator, hti, admin, attendance_officer
            $table->string('password');
            $table->string('name')->nullable(); // For display purposes
            $table->string('email')->nullable();
            $table->string('department')->nullable();
            $table->text('additional_info')->nullable(); // JSON for role-specific data
            $table->boolean('is_assigned')->default(false);
            $table->timestamp('assigned_at')->nullable();
            $table->string('assigned_to_user_id')->nullable(); // User ID of recipient
            $table->string('assigned_by_admin_id')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();

            // Indexes for optimization
            $table->index('role');
            $table->index('is_assigned');
            $table->index('is_active');
            $table->index('credential_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('generated_credentials');
    }
};
