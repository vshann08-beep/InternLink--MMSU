<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

return new class extends Migration
{
    /**
     * Run the migration - backfill company_id for existing attendance records.
     */
    public function up(): void
    {
        // Get all attendance records with NULL company_id
        $records = DB::table('attendance_records')
            ->whereNull('company_id')
            ->select('id', 'student_id')
            ->get();
            
        $updated = 0;
        
        foreach ($records as $record) {
            // Find company_id from company_interns
            $companyIntern = DB::table('company_interns')
                ->where('student_id', $record->student_id)
                ->where('status', 'active')
                ->first();
                
            if ($companyIntern) {
                DB::table('attendance_records')
                    ->where('id', $record->id)
                    ->update(['company_id' => $companyIntern->company_id]);
                $updated++;
            }
        }
        
        // Log the results
        $remaining = DB::table('attendance_records')
            ->whereNull('company_id')
            ->count();
            
        $withCompanyId = DB::table('attendance_records')
            ->whereNotNull('company_id')
            ->count();
            
        Log::info("Backfill migration: Updated {$updated} attendance records with company_id");
        Log::info("Backfill migration: Records with company_id: {$withCompanyId}");
        Log::info("Backfill migration: Records still with NULL company_id: {$remaining}");
    }

    /**
     * Reverse the migration.
     */
    public function down(): void
    {
        // Cannot reverse this - company_id data would be lost
    }
};
