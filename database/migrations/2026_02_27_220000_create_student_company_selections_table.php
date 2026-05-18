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
        // Add department and required_skills to companies table
        Schema::table('companies', function (Blueprint $table) {
            if (!Schema::hasColumn('companies', 'department')) {
                $table->string('department')->nullable()->after('industry');
            }
            if (!Schema::hasColumn('companies', 'required_skills')) {
                $table->json('required_skills')->nullable()->after('department');
            }
            if (!Schema::hasColumn('companies', 'total_slots')) {
                $table->integer('total_slots')->default(10)->after('company_size');
            }
            if (!Schema::hasColumn('companies', 'available_slots')) {
                $table->integer('available_slots')->default(10)->after('total_slots');
            }
            if (!Schema::hasColumn('companies', 'rating')) {
                $table->decimal('rating', 2, 1)->default(4.0)->after('available_slots');
            }
            if (!Schema::hasColumn('companies', 'reviews')) {
                $table->integer('reviews')->default(0)->after('rating');
            }
            if (!Schema::hasColumn('companies', 'benefits')) {
                $table->json('benefits')->nullable()->after('reviews');
            }
        });

        // Create student_company_selections table
        Schema::create('student_company_selections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('student_id')->constrained('users')->onDelete('cascade');
            $table->foreignId('company_id')->constrained('companies')->onDelete('cascade');
            $table->integer('preference_order')->default(1); // 1, 2, or 3 for the 3 choices
            $table->enum('status', ['pending', 'approved', 'rejected', 'withdrawn'])->default('pending');
            $table->text('student_notes')->nullable(); // Student's note about why they chose this company
            $table->text('coordinator_notes')->nullable(); // Coordinator's feedback
            $table->text('rejection_reason')->nullable(); // Reason if rejected
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->onDelete('set null'); // Coordinator who reviewed
            $table->timestamp('submitted_at')->useCurrent();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();

            // Indexes for performance
            $table->unique(['student_id', 'company_id']); // Prevent duplicate selections
            $table->index(['student_id', 'status']);
            $table->index(['company_id', 'status']);
            $table->index('status');
            $table->index('submitted_at');
        });

        // Add department field to users table if not exists
        Schema::table('users', function (Blueprint $table) {
            if (!Schema::hasColumn('users', 'department')) {
                $table->string('department')->nullable()->after('course');
            }
            if (!Schema::hasColumn('users', 'skills')) {
                $table->json('skills')->nullable()->after('department');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('student_company_selections');

        Schema::table('companies', function (Blueprint $table) {
            $table->dropColumnIfExists('department');
            $table->dropColumnIfExists('required_skills');
            $table->dropColumnIfExists('total_slots');
            $table->dropColumnIfExists('available_slots');
            $table->dropColumnIfExists('rating');
            $table->dropColumnIfExists('reviews');
            $table->dropColumnIfExists('benefits');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumnIfExists('department');
            $table->dropColumnIfExists('skills');
        });
    }
};
