<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\Company;
use App\Models\CompanyIntern;
use App\Models\CompanyApplication;
use App\Models\Application;
use App\Models\StudentDocument;
use App\Models\User;

class CompanyInternSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        // Find TechPartner Solutions company specifically for Reymond
        $techPartnerCompany = Company::where('name', 'TechPartner Solutions')->first();
        
        // If TechPartner doesn't exist, get the first company as fallback
        $company = $techPartnerCompany ?: Company::first();
        
        if (!$company) {
            $company = Company::create([
                'company_code' => 'HTI-001',
                'name' => 'MMSU HTI Technology',
                'email' => 'hti@example.com',
                'password' => bcrypt('password'),
                'phone' => '09123456789',
                'address' => 'MMSU Campus, Batac City, Ilocos Norte',
                'industry' => 'Technology',
                'company_size' => '50-100',
                'contact_person' => 'HTI Manager',
                'contact_position' => 'Training Manager',
                'is_active' => true,
                'is_verified' => true,
            ]);
        }
        
        // Get Reymond Sebastian by RFID
        $reymond = User::where('rfid_tag', '3348023269')->first();
        
        if ($reymond) {
            // Check if he already has a CompanyIntern record
            $existingIntern = CompanyIntern::where('student_id', $reymond->student_id)
                ->where('user_id', $reymond->id)
                ->first();
                
            if (!$existingIntern) {
                // Check for existing Application in applications table
                $application = Application::where('student_id', $reymond->student_id)
                    ->where('status', 'accepted')
                    ->first();
                
                // If no accepted application, create one in applications table
                if (!$application) {
                    $application = Application::create([
                        'student_name' => $reymond->name,
                        'student_id' => $reymond->student_id,
                        'student_email' => $reymond->email,
                        'company_name' => $company->name,
                        'position' => 'Software Developer Trainee',
                        'status' => 'accepted',
                        'notes' => 'Strong candidate with excellent technical skills.',
                    ]);
                    $this->command->info("Created accepted Application for {$reymond->name}");
                }
                    
                // Create CompanyIntern record for Reymond
                CompanyIntern::create([
                    'company_id' => $company->id,
                    'student_id' => $reymond->student_id,
                    'user_id' => $reymond->id,
                    'application_id' => $application->id,
                    'approved_by' => $company->users->first()?->id ?? 1,
                    'position' => $application->position ?? 'Software Developer Trainee',
                    'department' => $reymond->department ?? 'College of IT',
                    'start_date' => $reymond->start_date ?? '2026-02-01',
                    'end_date' => $reymond->end_date ?? '2026-05-01',
                    'status' => 'active',
                    'shift_type' => 'day',
                    'shift_start_time' => '08:00',
                    'shift_end_time' => '17:00',
                    'required_daily_hours' => 8.0,
                    'working_hours' => [
                        'start_time' => '08:00',
                        'end_time' => '17:00',
                        'required_hours' => 8.0,
                        'break_duration' => 60,
                    ],
                    'student_email' => $reymond->email,
                    'student_phone' => $reymond->phone,
                    'student_name' => $reymond->name,
                    'rfid_tag' => $reymond->rfid_tag,
                    'rfid_registered_at' => now(),
                    'approved_at' => now(),
                    'credentials_snapshot' => [
                        'name' => $reymond->name,
                        'email' => $reymond->email,
                        'phone' => $reymond->phone,
                        'student_id' => $reymond->student_id,
                        'department' => $reymond->department,
                        'course' => $reymond->course,
                    ],
                ]);
                
                // Update company info if we found TechPartner
                if ($techPartnerCompany && $company->id === $techPartnerCompany->id) {
                    $this->command->info("✓ Reymond Sebastian assigned to TechPartner Solutions (correct company)");
                } else {
                    $this->command->warn("⚠ TechPartner Solutions not found - Reymond assigned to: {$company->name}");
                }
            } else {
                // Update RFID if not set
                if (!$existingIntern->rfid_tag && $reymond->rfid_tag) {
                    $existingIntern->update(['rfid_tag' => $reymond->rfid_tag]);
                    $this->command->info("Updated RFID for {$reymond->name}");
                }
                $this->command->info("CompanyIntern already exists for {$reymond->name}");
            }
        }
        
        // Get some other students
        $students = User::whereIn('user_type', ['student', 'ojt', 'intern'])
            ->orWhere('role', 'student')
            ->take(5)
            ->get();
        
        if ($students->isEmpty()) {
            $this->command->info('No existing students found for additional CompanyIntern records.');
        } else {
            $this->command->info('Skipping additional application creation for existing students');
        }
        
        $this->command->info('CompanyInternSeeder completed successfully!');
        $this->command->info('Total company intern records: ' . CompanyIntern::count());
        $this->command->info('Total student documents: ' . StudentDocument::count());
    }
}
