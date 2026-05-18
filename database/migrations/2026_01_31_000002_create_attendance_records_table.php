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
        Schema::create('attendance_records', function (Blueprint $table) {
            $table->id();
            $table->string('student_id');
            $table->string('student_name');
            $table->string('student_email')->nullable();
            $table->string('rfid_tag');
            $table->enum('type', ['check_in', 'check_out']);
            $table->timestamp('recorded_at');
            $table->string('recorded_by')->nullable(); // Attendance officer name or ID
            $table->string('recorded_by_role')->default('attendance_officer'); // Who recorded it
            $table->string('device_id')->nullable(); // RFID scanner device ID
            $table->string('location')->nullable(); // Location of scan
            $table->text('notes')->nullable();
            $table->decimal('latitude', 10, 8)->nullable(); // GPS coordinates
            $table->decimal('longitude', 11, 8)->nullable();
            $table->timestamps();

            $table->index(['student_id', 'recorded_at']);
            $table->index(['rfid_tag', 'recorded_at']);
            $table->index('type');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('attendance_records');
    }
};
