<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\Company;
use App\Models\User;

class CompanySelectionSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        // Update existing companies with department and skills
        $companies = [
            [
                'name' => 'Tech Solutions Philippines',
                'company_code' => 'HTI-001',
                'email' => 'contact@techsolutions.ph',
                'department' => 'College of Engineering',
                'required_skills' => ['Programming', 'Problem Solving', 'Teamwork'],
                'industry' => 'Information Technology',
                'total_slots' => 10,
                'available_slots' => 8,
                'rating' => 4.5,
                'reviews' => 25,
                'benefits' => ['Internship Allowance', 'Certificate', 'Job Offer Opportunity'],
            ],
            [
                'name' => 'Digital Innovations Corp',
                'company_code' => 'HTI-002',
                'email' => 'hr@digitalinnovations.com',
                'department' => 'College of IT',
                'required_skills' => ['Web Development', 'Database Management', 'Communication'],
                'industry' => 'Information Technology',
                'total_slots' => 15,
                'available_slots' => 12,
                'rating' => 4.2,
                'reviews' => 18,
                'benefits' => ['Flexible Hours', 'Mentorship Program', 'Certificate'],
            ],
            [
                'name' => 'Engineering Excellence Ltd',
                'company_code' => 'HTI-003',
                'email' => 'careers@engexcellence.com',
                'department' => 'College of Engineering',
                'required_skills' => ['CAD Design', 'Project Management', 'Analytical Thinking'],
                'industry' => 'Engineering',
                'total_slots' => 8,
                'available_slots' => 6,
                'rating' => 4.7,
                'reviews' => 32,
                'benefits' => ['Training Programs', 'Certificate', 'Employment Referral'],
            ],
            [
                'name' => 'Business Solutions Inc',
                'company_code' => 'HTI-004',
                'email' => 'internship@bizsolutions.com',
                'department' => 'College of Business',
                'required_skills' => ['Communication', 'Data Analysis', 'Presentation'],
                'industry' => 'Business',
                'total_slots' => 12,
                'available_slots' => 10,
                'rating' => 4.0,
                'reviews' => 15,
                'benefits' => ['Monthly Stipend', 'Certificate', 'Networking Events'],
            ],
            [
                'name' => 'Creative Media Agency',
                'company_code' => 'HTI-005',
                'email' => 'team@creativemedia.ph',
                'department' => 'All',
                'required_skills' => ['Creativity', 'Graphic Design', 'Social Media'],
                'industry' => 'Marketing',
                'total_slots' => 6,
                'available_slots' => 4,
                'rating' => 4.3,
                'reviews' => 20,
                'benefits' => ['Portfolio Building', 'Certificate', 'Creative Workshops'],
            ],
        ];

        foreach ($companies as $companyData) {
            Company::updateOrCreate(
                ['company_code' => $companyData['company_code']],
                [
                    'name' => $companyData['name'],
                    'email' => $companyData['email'],
                    'password' => bcrypt('password'),
                    'department' => $companyData['department'],
                    'required_skills' => json_encode($companyData['required_skills']),
                    'industry' => $companyData['industry'],
                    'total_slots' => $companyData['total_slots'],
                    'available_slots' => $companyData['available_slots'],
                    'rating' => $companyData['rating'],
                    'reviews' => $companyData['reviews'],
                    'benefits' => json_encode($companyData['benefits']),
                    'is_active' => true,
                    'address' => 'MMSU Campus Area, Batac City, Ilocos Norte',
                    'description' => 'Leading company offering quality internship opportunities for MMSU students.',
                ]
            );
        }

        // Update students with departments and skills
        $students = [
            [
                'email' => 'student.juan@internlink.com',
                'department' => 'College of Engineering',
                'skills' => ['Programming', 'Problem Solving', 'CAD Design', 'Teamwork'],
            ],
            [
                'email' => 'student.maria@internlink.com',
                'department' => 'College of IT',
                'skills' => ['Web Development', 'Database Management', 'Communication', 'Problem Solving'],
            ],
            [
                'email' => 'temp.student@internlink.com',
                'department' => 'College of Engineering',
                'skills' => ['Programming', 'Analytical Thinking', 'Teamwork'],
            ],
        ];

        foreach ($students as $studentData) {
            User::where('email', $studentData['email'])->update([
                'department' => $studentData['department'],
                'skills' => json_encode($studentData['skills']),
            ]);
        }

        $this->command->info('Companies and students updated with department and skills data!');
    }
}
