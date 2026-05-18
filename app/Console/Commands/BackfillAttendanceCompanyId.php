<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class BackfillAttendanceCompanyId extends Command
{
    protected $signature = 'attendance:backfill-company-id';
    protected $description = 'Backfill company_id for existing attendance records based on company_interns';

    public function handle()
    {
        $this->info('Starting backfill of company_id for attendance records...');
        
        // Build a map of student_id -> company_id
        // Path: attendance.student_id -> users.student_id -> users.id -> company_interns.user_id -> company_interns.company_id
        $this->info('Building student_id -> company_id mapping from users and company_interns...');
        
        $studentToCompany = [];
        
        // Get all active company interns with their user_ids
        $interns = DB::table('company_interns')
            ->where('status', 'active')
            ->whereNotNull('user_id')
            ->select('company_id', 'user_id')
            ->get();
            
        $this->info("Found {$interns->count()} active company interns");
        
        foreach ($interns as $intern) {
            // Get the student_id from users table for this user_id
            $user = DB::table('users')->where('id', $intern->user_id)->first();
            
            if ($user && $user->student_id) {
                $studentToCompany[$user->student_id] = $intern->company_id;
                $this->info("  Mapped: {$user->student_id} -> Company {$intern->company_id} (User {$intern->user_id})");
            } else {
                $this->warn("  No student_id found for user_id: {$intern->user_id}");
            }
        }
        
        $this->info("");
        $this->info("Found " . count($studentToCompany) . " student_id -> company_id mappings");
        
        // Get all attendance records with NULL company_id
        $records = DB::table('attendance_records')
            ->whereNull('company_id')
            ->select('id', 'student_id')
            ->get();
            
        $this->info("");
        $this->info("Found {$records->count()} attendance records with NULL company_id");
        
        // Show sample attendance student_ids
        $sampleAttendanceIds = $records->take(5)->pluck('student_id')->toArray();
        $this->info("Sample attendance student_ids: " . implode(', ', $sampleAttendanceIds));
            
        $updated = 0;
        $notFound = 0;
        $sampleNotFound = [];
        
        foreach ($records as $record) {
            if (isset($studentToCompany[$record->student_id])) {
                DB::table('attendance_records')
                    ->where('id', $record->id)
                    ->update(['company_id' => $studentToCompany[$record->student_id]]);
                $updated++;
            } else {
                $notFound++;
                if (count($sampleNotFound) < 5) {
                    $sampleNotFound[] = $record->student_id;
                }
            }
        }
        
        $this->info("");
        $this->info("Results:");
        $this->info("  Updated: {$updated} records");
        $this->info("  Not found: {$notFound} records");
        
        if (!empty($sampleNotFound)) {
            $this->warn("  Sample unmatched student_ids: " . implode(', ', $sampleNotFound));
        }
        
        // Show final counts
        $withCompanyId = DB::table('attendance_records')
            ->whereNotNull('company_id')
            ->count();
            
        $remaining = DB::table('attendance_records')
            ->whereNull('company_id')
            ->count();
            
        $this->info("");
        $this->info("Final status:");
        $this->info("  Records with company_id: {$withCompanyId}");
        $this->info("  Records still with NULL company_id: {$remaining}");
        
        return 0;
    }
}
