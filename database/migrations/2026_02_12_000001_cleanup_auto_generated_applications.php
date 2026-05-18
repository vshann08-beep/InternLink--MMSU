<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     * 
     * This migration cleans up ALL auto-generated applications, company_interns, 
     * and student_documents. Only the 3 official OJT accounts should remain.
     */
    public function up(): void
    {
        // ONLY these 3 OJT accounts should exist (from OJT_INTERN_CREDENTIALS.md)
        $validOjtIds = ['OJT-MMSU-001', 'OJT-MMSU-002', 'OJT-MMSU-003'];
        
        // Also remove old test student IDs that may have been created
        $testStudentIds = ['2021-0001', '2021-0002', '2021-0003'];
        $allIdsToRemove = array_merge($testStudentIds);
        
        // Delete CompanyIntern records for test accounts
        DB::table('company_interns')
            ->whereIn('student_id', $allIdsToRemove)
            ->orWhereNotIn('student_id', $validOjtIds)
            ->delete();
        
        // Delete StudentDocuments for test accounts
        DB::table('student_documents')
            ->whereIn('student_id', $allIdsToRemove)
            ->orWhereNotIn('student_id', $validOjtIds)
            ->delete();
        
        // Delete Applications for test accounts and auto-generated ones
        DB::table('applications')
            ->whereIn('student_id', $allIdsToRemove)
            ->orWhereNotIn('student_id', $validOjtIds)
            ->delete();
        
        // Delete User accounts for test students
        DB::table('users')
            ->whereIn('student_id', $testStudentIds)
            ->delete();
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // This migration cannot be reversed as it deletes data
        $this->command->warn('Cannot reverse data cleanup migration');
    }
};
