<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\Company;

class SpecificCompaniesSeeder extends Seeder
{
    /**
     * Run the database seeds.
     *
     * This seeder creates only the sample company from CompanySignupCreds.
     */
    public function run(): void
    {
        $companies = [
            [
                'company_code' => 'HTI-SAMPLE-001',
                'name' => 'Sample Tech Solutions Inc.',
                'email' => 'sample.hti@company.local',
                'password' => bcrypt('HtiPass123!'),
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
                'is_active' => true,
                'is_verified' => true,
            ],
        ];

        foreach ($companies as $companyData) {
            Company::updateOrCreate(
                ['company_code' => $companyData['company_code']],
                $companyData
            );
        }

        // Deactivate any other companies that are not the sample company
        $allowedCodes = ['HTI-SAMPLE-001'];
        Company::whereNotIn('company_code', $allowedCodes)
            ->update(['is_active' => false]);

        $this->command->info('Created/updated sample company for internship applications:');
        foreach ($companies as $c) {
            $this->command->info("  - {$c['company_code']}: {$c['name']}");
        }
        $this->command->info('Other companies have been deactivated.');
    }
}
