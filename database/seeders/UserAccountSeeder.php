<?php

namespace Database\Seeders;

use App\Models\User;
use App\Models\Company;
use App\Models\CompanyUser;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class UserAccountSeeder extends Seeder
{
    /**
     * Unique account credentials for InternLink System
     * These accounts are fully functional and ready to use
     */
    public function run(): void
    {
        $this->command->info('Creating unique functional accounts for InternLink...');

        // ============================================
        // 1. COORDINATOR ACCOUNTS
        // ============================================
        $this->createCoordinatorAccounts();

        // ============================================
        // 2. STUDENT ACCOUNTS (Different User Types)
        // ============================================
        $this->createStudentAccounts();

        // ============================================
        // 3. OJT TRAINEE ACCOUNTS
        // ============================================
        $this->createOJTAccounts();

        // ============================================
        // 4. INTERN ACCOUNTS
        // ============================================
        $this->createInternAccounts();

        // ============================================
        // 5. HTI COMPANY ACCOUNTS
        // ============================================
        $this->createHTICompanyAccounts();

        // ============================================
        // 6. HTI COMPANY USER (STAFF) ACCOUNTS
        // ============================================
        $this->createHTIStaffAccounts();

        // ============================================
        // 7. ATTENDANCE OFFICER ACCOUNTS
        // ============================================
        $this->createAttendanceOfficerAccounts();

        $this->command->info('========================================');
        $this->command->info('All accounts created successfully!');
        $this->command->info('Check OJT_INTERN_CREDENTIALS.md for details');
        $this->command->info('========================================');
    }

    /**
     * Create Coordinator Accounts
     */
    private function createCoordinatorAccounts(): void
    {
        $this->command->info('Creating coordinator accounts...');

        // Note: Coordinators are now created via Admin panel
        // This method is kept for future coordinator seeding if needed

        $this->command->info('No coordinators seeded - create via Admin panel');
    }

    /**
     * Create Student Accounts
     */
    private function createStudentAccounts(): void
    {
        $this->command->info('Creating Student accounts...');

        $students = [
            [
                'name' => 'Juan Dela Cruz',
                'email' => '11-0001',
                'password' => Hash::make('11-0001'),
                'student_id' => 'STUD-2026-001',
                'role' => 'student',
                'user_type' => User::TYPE_STUDENT,
                'department' => 'College of Engineering',
                'course' => 'BS Computer Engineering',
                'phone' => '09183456789',
                'address' => 'Batac City, Ilocos Norte',
                'is_active' => true,
            ],
            [
                'name' => 'Maria Clara Reyes',
                'email' => '11-0002',
                'password' => Hash::make('11-0002'),
                'student_id' => 'STUD-2026-002',
                'role' => 'student',
                'user_type' => User::TYPE_STUDENT,
                'department' => 'College of IT',
                'course' => 'BS Information Technology',
                'phone' => '09184567890',
                'address' => 'Laoag City, Ilocos Norte',
                'is_active' => true,
            ],
        ];

        foreach ($students as $student) {
            User::updateOrCreate(
                ['email' => $student['email']],
                $student
            );
        }

        $this->command->info('Created ' . count($students) . ' student accounts');
    }

    /**
     * Create OJT Trainee Accounts
     */
    private function createOJTAccounts(): void
    {
        $this->command->info('Creating OJT Trainee accounts...');

        $ojtTrainees = [
            [
                'name' => 'Miguel Santos',
                'email' => '11-0003',
                'password' => Hash::make('11-0003'),
                'student_id' => 'OJT-2026-001',
                'role' => 'student',
                'user_type' => User::TYPE_OJT,
                'ojt_intern_id' => 'OJT-MMSU-001',
                'department' => 'College of Engineering',
                'course' => 'BS Computer Engineering',
                'phone' => '09185678901',
                'address' => 'Dingras, Ilocos Norte',
                'start_date' => '2026-01-15',
                'end_date' => '2026-04-15',
                'supervisor_name' => 'Engr. Maria Santos',
                'supervisor_contact' => '09187654321',
                'is_active' => true,
            ],
            [
                'name' => 'Sofia Mendoza',
                'email' => '11-0004',
                'password' => Hash::make('11-0004'),
                'student_id' => 'OJT-2026-002',
                'role' => 'student',
                'user_type' => User::TYPE_OJT,
                'ojt_intern_id' => 'OJT-MMSU-002',
                'department' => 'College of Business',
                'course' => 'BS Business Administration',
                'phone' => '09186789012',
                'address' => 'Paoay, Ilocos Norte',
                'start_date' => '2026-01-20',
                'end_date' => '2026-04-20',
                'supervisor_name' => 'Mr. Pedro Reyes',
                'supervisor_contact' => '09187654322',
                'is_active' => true,
            ],
        ];

        foreach ($ojtTrainees as $ojt) {
            User::updateOrCreate(
                ['email' => $ojt['email']],
                $ojt
            );
        }

        $this->command->info('Created ' . count($ojtTrainees) . ' OJT trainee accounts');
    }

    /**
     * Create Intern Accounts
     */
    private function createInternAccounts(): void
    {
        $this->command->info('Creating Intern accounts...');

        $interns = [
            [
                'name' => 'Isabella Torres',
                'email' => '11-0005',
                'password' => Hash::make('11-0005'),
                'student_id' => 'INT-2026-001',
                'role' => 'student',
                'user_type' => User::TYPE_INTERN,
                'ojt_intern_id' => 'INT-MMSU-001',
                'department' => 'College of Engineering',
                'course' => 'BS Civil Engineering',
                'phone' => '09187890123',
                'address' => 'Vintar, Ilocos Norte',
                'start_date' => '2026-01-10',
                'end_date' => '2026-06-10',
                'supervisor_name' => 'Engr. Jose Ramos',
                'supervisor_contact' => '09187654324',
                'is_active' => true,
            ],
            [
                'name' => 'Gabriel Lim',
                'email' => '11-0006',
                'password' => Hash::make('11-0006'),
                'student_id' => 'INT-2026-002',
                'role' => 'student',
                'user_type' => User::TYPE_INTERN,
                'ojt_intern_id' => 'INT-MMSU-002',
                'department' => 'College of IT',
                'course' => 'BS Computer Science',
                'phone' => '09188901234',
                'address' => 'Batac City, Ilocos Norte',
                'start_date' => '2026-02-15',
                'end_date' => '2026-07-15',
                'supervisor_name' => 'Dr. Elena Cruz',
                'supervisor_contact' => '09187654325',
                'is_active' => true,
            ],
        ];

        foreach ($interns as $intern) {
            User::updateOrCreate(
                ['email' => $intern['email']],
                $intern
            );
        }

        $this->command->info('Created ' . count($interns) . ' intern accounts');
    }

    /**
     * Create HTI Company Accounts
     */
    private function createHTICompanyAccounts(): void
    {
        $this->command->info('Creating HTI Company accounts...');

        $companies = [
            [
                'company_code' => 'HTI-SAMPLE-001',
                'name' => 'Sample Tech Solutions Inc.',
                'email' => 'sample.hti@company.local',
                'password' => Hash::make('HtiPass123!'),
                'contact_person' => 'John Doe',
                'contact_position' => 'HR Manager',
                'contact_email' => 'sample.hti@company.local',
                'contact_phone' => '09123456789',
                'phone' => '09123456789',
                'address' => '123 Sample Street, Tech City',
                'description' => 'A sample HTI company for testing purposes',
                'industry' => 'Information Technology',
                'company_size' => 'medium',
                'is_active' => true,
                'is_verified' => true,
            ],
        ];

        foreach ($companies as $company) {
            Company::updateOrCreate(
                ['email' => $company['email']],
                $company
            );
        }

        $this->command->info('Created ' . count($companies) . ' HTI company accounts');
    }

    /**
     * Create HTI Company Staff Accounts
     */
    private function createHTIStaffAccounts(): void
    {
        $this->command->info('Creating HTI Staff accounts...');

        // Get companies for relationship
        $techCompany = Company::where('email', '22-0001')->first();
        $digitalCompany = Company::where('email', '22-0002')->first();

        if (!$techCompany || !$digitalCompany) {
            $this->command->warn('Companies not found, skipping staff creation');
            return;
        }

        $staff = [
            [
                'company_id' => $techCompany->id,
                'first_name' => 'Roberto',
                'last_name' => 'Cruz',
                'email' => '22-0008',
                'username' => 'roberto.cruz.tech',
                'password' => Hash::make('22-0008'),
                'role' => 'hr_manager',
                'department' => 'Human Resources',
                'phone' => '09189012345',
                'is_active' => true,
            ],
            [
                'company_id' => $digitalCompany->id,
                'first_name' => 'Diana',
                'last_name' => 'Fernandez',
                'email' => '22-0009',
                'username' => 'diana.fernandez.digital',
                'password' => Hash::make('22-0009'),
                'role' => 'supervisor',
                'department' => 'Engineering',
                'phone' => '09190123456',
                'is_active' => true,
            ],
        ];

        foreach ($staff as $staffMember) {
            CompanyUser::updateOrCreate(
                ['email' => $staffMember['email']],
                $staffMember
            );
        }

        $this->command->info('Created ' . count($staff) . ' HTI staff accounts');
    }

    /**
     * Create Attendance Officer Accounts
     */
    private function createAttendanceOfficerAccounts(): void
    {
        $this->command->info('Creating Attendance Officer accounts...');

        // Attendance officers are stored in the users table with role 'attendance_officer'
        $attendanceOfficers = [
            [
                'name' => 'Carlos Ramirez',
                'email' => '00-0002',
                'password' => Hash::make('00-0002'),
                'student_id' => 'ATT-2026-001',
                'role' => 'attendance_officer',
                'user_type' => User::TYPE_STUDENT,
                'department' => 'Administration',
                'phone' => '09191234567',
                'is_active' => true,
            ],
            [
                'name' => 'Elena Domingo',
                'email' => '00-0003',
                'password' => Hash::make('00-0003'),
                'student_id' => 'ATT-2026-002',
                'role' => 'attendance_officer',
                'user_type' => User::TYPE_STUDENT,
                'department' => 'Administration',
                'phone' => '09192345678',
                'is_active' => true,
            ],
        ];

        foreach ($attendanceOfficers as $officer) {
            User::updateOrCreate(
                ['email' => $officer['email']],
                $officer
            );
        }

        $this->command->info('Created ' . count($attendanceOfficers) . ' attendance officer accounts');
    }
}
