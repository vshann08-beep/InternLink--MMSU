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
        Schema::table('attendance_records', function (Blueprint $table) {
            // Company reference for HTI visibility
            $table->unsignedBigInteger('company_id')->nullable()->after('longitude');
            $table->string('company_name')->nullable()->after('company_id');
            
            // Shift schedule information
            $table->enum('shift_type', ['day', 'night'])->default('day')->after('company_name');
            $table->time('shift_start_time')->nullable()->after('shift_type');
            $table->time('shift_end_time')->nullable()->after('shift_start_time');
            $table->decimal('required_daily_hours', 4, 2)->default(8.0)->after('shift_end_time');
            
            // Hours worked and status tracking
            $table->decimal('hours_worked', 5, 2)->nullable()->after('required_daily_hours');
            $table->enum('status_label', ['complete', 'undertime', 'overtime', 'absent'])->nullable()->after('hours_worked');
            $table->json('status_details')->nullable()->after('status_label');
            
            // Add index for company-based queries
            $table->index(['company_id', 'recorded_at']);
            $table->index(['status_label', 'recorded_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('attendance_records', function (Blueprint $table) {
            $table->dropColumn([
                'company_id',
                'company_name',
                'shift_type',
                'shift_start_time',
                'shift_end_time',
                'required_daily_hours',
                'hours_worked',
                'status_label',
                'status_details',
            ]);
            $table->dropIndex(['company_id', 'recorded_at']);
            $table->dropIndex(['status_label', 'recorded_at']);
        });
    }
};
