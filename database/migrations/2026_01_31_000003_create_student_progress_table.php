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
        Schema::create('student_progress', function (Blueprint $table) {
            $table->id();
            $table->string('student_id')->unique();
            $table->string('student_name');
            $table->string('student_email')->nullable();
            $table->integer('total_hours_worked')->default(0); // Total hours from attendance
            $table->integer('hours_required')->default(480); // Default OJT hours required
            $table->integer('days_present')->default(0);
            $table->integer('days_absent')->default(0);
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
            $table->enum('status', ['active', 'completed', 'dropped'])->default('active');
            $table->decimal('completion_percentage', 5, 2)->default(0.00);
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index('student_id');
            $table->index('status');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('student_progress');
    }
};
