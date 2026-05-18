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
        Schema::table('company_interns', function (Blueprint $table) {
            // Shift assignment
            $table->enum('shift_type', ['day', 'night'])->default('day')->after('status');
            
            // Working hours configuration (stored as JSON for flexibility)
            // Example: {"start_time": "08:00", "end_time": "17:00", "required_hours": 8, "break_duration": 60}
            $table->json('working_hours')->nullable()->after('shift_type');
            
            // Computed fields for quick access
            $table->time('shift_start_time')->nullable()->after('working_hours');
            $table->time('shift_end_time')->nullable()->after('shift_start_time');
            $table->decimal('required_daily_hours', 3, 1)->default(8.0)->after('shift_end_time');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('company_interns', function (Blueprint $table) {
            $table->dropColumn(['shift_type', 'working_hours', 'shift_start_time', 'shift_end_time', 'required_daily_hours']);
        });
    }
};
