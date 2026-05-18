<?php

namespace Database\Seeders;

use App\Models\Company;
use App\Models\CompanyUser;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class CompanySeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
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
                'website' => null,
                'description' => 'A sample HTI company for testing purposes',
                'industry' => 'Information Technology',
                'company_size' => 'medium',
                'total_slots' => 10,
                'available_slots' => 10,
                'is_active' => true,
                'is_verified' => true,
            ],
        ];

        foreach ($companies as $companyData) {
            $company = Company::updateOrCreate(
                ['company_code' => $companyData['company_code']],
                $companyData
            );

            // Create company users for each company
            $this->createCompanyUsers($company);
        }

        $this->command->info('Created ' . count($companies) . ' companies with their staff accounts.');
    }

    /**
     * Create company users for a company
     */
    private function createCompanyUsers(Company $company)
    {
        $users = [
            [
                'company_id' => $company->id,
                'username' => strtolower(str_replace([' ', '.'], ['', ''], $company->contact_person)) . '_admin',
                'email' => $company->contact_email,
                'password' => $company->password, // Same as company password
                'first_name' => explode(' ', $company->contact_person)[0] ?? 'Admin',
                'last_name' => explode(' ', $company->contact_person)[1] ?? 'User',
                'position' => $company->contact_position,
                'department' => 'Management',
                'phone' => $company->contact_phone,
                'role' => 'admin',
                'is_active' => true,
                'can_review_applications' => true,
                'can_hire' => true,
            ],
            [
                'company_id' => $company->id,
                'username' => $company->company_code . '_hr',
                'email' => 'hr@' . str_replace([' ', '.com', '.gov.ph', '.edu.ph'], ['', '', '', ''], $company->email),
                'password' => $company->password,
                'first_name' => 'HR',
                'last_name' => 'Manager',
                'position' => 'Human Resources Manager',
                'department' => 'Human Resources',
                'phone' => $company->contact_phone,
                'role' => 'hr_manager',
                'is_active' => true,
                'can_review_applications' => true,
                'can_hire' => true,
            ],
            [
                'company_id' => $company->id,
                'username' => $company->company_code . '_supervisor',
                'email' => 'supervisor@' . str_replace([' ', '.com', '.gov.ph', '.edu.ph'], ['', '', '', ''], $company->email),
                'password' => $company->password,
                'first_name' => 'Supervisor',
                'last_name' => 'Staff',
                'position' => 'Department Supervisor',
                'department' => 'Operations',
                'phone' => $company->contact_phone,
                'role' => 'supervisor',
                'is_active' => true,
                'can_review_applications' => true,
                'can_hire' => false,
            ],
        ];

        foreach ($users as $userData) {
            CompanyUser::updateOrCreate(
                ['username' => $userData['username']],
                $userData
            );
        }
    }
}
