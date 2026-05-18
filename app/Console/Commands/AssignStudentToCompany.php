<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use App\Models\CompanyIntern;
use App\Models\User;
use App\Models\Company;

class AssignStudentToCompany extends Command
{
    protected $signature = 'student:assign-to-company {student_id} {company_id}';
    protected $description = 'Assign a student to a company and update their attendance records';

    public function handle()
    {
        $studentId = $this->argument('student_id');
        $companyId = $this->argument('company_id');

        $this->info("Assigning student {$studentId} to company {$companyId}...");

        // Find the student
        $student = User::where('student_id', $studentId)->first();
        if (!$student) {
            $this->error("Student not found: {$studentId}");
            return 1;
        }
        $this->info("Found student: {$student->name} (ID: {$student->id})");

        // Find the company
        $company = Company::find($companyId);
        if (!$company) {
            $this->error("Company not found: {$companyId}");
            return 1;
        }
        $this->info("Found company: {$company->name}");

        // Check if already assigned
        $existing = CompanyIntern::where('user_id', $student->id)
            ->where('company_id', $companyId)
            ->first();

        if ($existing) {
            $this->info("Student already assigned to this company. Updating status to active...");
            $existing->update(['status' => 'active']);
        } else {
            // Find or create an application record
            $application = DB::table('applications')
                ->where('student_id', $student->student_id)
                ->where('company_name', $company->name)
                ->first();
            
            if (!$application) {
                $this->info("Creating application record...");
                $applicationId = DB::table('applications')->insertGetId([
                    'student_name' => $student->name,
                    'student_id' => $student->student_id,
                    'student_email' => $student->email,
                    'company_name' => $company->name,
                    'position' => 'Software Developer Trainee',
                    'status' => 'accepted',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            } else {
                $applicationId = $application->id;
            }
            
            // Get first company user as approver
            $approver = DB::table('company_users')->where('company_id', $companyId)->first();
            $approvedBy = $approver ? $approver->id : 1;
            
            // Create CompanyIntern record
            $this->info("Creating CompanyIntern record...");
            CompanyIntern::create([
                'company_id' => $companyId,
                'student_id' => $student->student_id,
                'user_id' => $student->id,
                'application_id' => $applicationId,
                'approved_by' => $approvedBy,
                'position' => 'Software Developer Trainee',
                'department' => $student->department ?? 'College of Computing and Information Sciences',
                'start_date' => '2026-02-01',
                'end_date' => '2026-05-01',
                'status' => 'active',
                'shift_type' => 'day',
                'shift_start_time' => '08:00:00',
                'shift_end_time' => '17:00:00',
                'required_daily_hours' => 8.0,
                'student_email' => $student->email,
                'student_name' => $student->name,
                'rfid_tag' => $student->rfid_tag,
                'approved_at' => now(),
            ]);
        }

        // Update attendance records for this student
        $updated = DB::table('attendance_records')
            ->where('student_id', $studentId)
            ->whereNull('company_id')
            ->update(['company_id' => $companyId, 'company_name' => $company->name]);

        $this->info("Updated {$updated} attendance records with company_id {$companyId}");

        $this->info("");
        $this->info("✓ Student assigned successfully!");
        $this->info("Student: {$student->name} ({$studentId})");
        $this->info("Company: {$company->name} (ID: {$companyId})");
        $this->info("Attendance records updated: {$updated}");

        return 0;
    }
}
