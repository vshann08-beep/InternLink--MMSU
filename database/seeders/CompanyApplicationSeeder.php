<?php

namespace Database\Seeders;

use App\Models\Company;
use App\Models\CompanyApplication;
use App\Models\User;
use Illuminate\Database\Seeder;

class CompanyApplicationSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        // Disable foreign key constraints temporarily
        \DB::statement('PRAGMA foreign_keys = OFF');
        
        // Clear existing applications to avoid duplicates
        CompanyApplication::truncate();
        
        // Re-enable foreign key constraints
        \DB::statement('PRAGMA foreign_keys = ON');

        // Get all OJT and Intern users with their IDs
        $ojtInterns = User::whereIn('user_type', [User::TYPE_OJT, User::TYPE_INTERN])->get();
        $companies = Company::with('users')->get();

        if ($ojtInterns->isEmpty() || $companies->isEmpty()) {
            $this->command->warn('No OJT/Interns or companies found. Please run OjtInternSeeder and CompanySeeder first.');
            return;
        }

        // Build a map of company users for quick lookup
        $companyUsersMap = [];
        foreach ($companies as $company) {
            $firstUser = $company->users->first();
            $companyUsersMap[$company->id] = $firstUser ? $firstUser->id : null;
        }

        $positions = [
            'Software Developer Trainee',
            'IT Support Assistant',
            'Network Administrator Trainee',
            'Web Developer Intern',
            'Data Entry Clerk',
            'Technical Support Intern',
            'Junior Programmer',
            'Systems Assistant',
            'Database Administrator Trainee',
            'UI/UX Design Intern',
        ];

        $coverLetters = [
            'I am eager to apply my skills in software development and learn from your experienced team.',
            'My background in IT support makes me a strong candidate for this position.',
            'I am seeking hands-on experience in network administration and infrastructure.',
            'I have completed several web development projects and am excited to contribute to your team.',
            'I am a dedicated student looking for practical experience in a professional environment.',
        ];

        $applicationCount = 0;

        // Create applications for each OJT/Intern to 2-4 random companies
        foreach ($ojtInterns as $user) {
            $numApplications = rand(2, min(4, $companies->count()));
            $selectedCompanies = $companies->random($numApplications);

            foreach ($selectedCompanies as $company) {
                $position = $positions[array_rand($positions)];
                $status = $this->getRandomStatus();
                $appliedAt = now()->subDays(rand(1, 30));

                $applicationData = [
                    'user_id' => $user->id,
                    'company_id' => $company->id,
                    'position_applied' => $position,
                    'cover_letter' => $coverLetters[array_rand($coverLetters)],
                    'resume_path' => 'resumes/' . $user->ojt_intern_id . '_resume.pdf',
                    'status' => $status,
                    'applied_at' => $appliedAt,
                ];

                // Get valid company user ID from map
                $validReviewerId = $companyUsersMap[$company->id] ?? null;

                // Add status-specific timestamps only if we have a valid reviewer
                if ($validReviewerId && in_array($status, ['reviewing', 'interview_scheduled', 'accepted', 'rejected'])) {
                    $applicationData['reviewed_at'] = $appliedAt->copy()->addDays(rand(1, 5));
                    $applicationData['reviewed_by'] = $validReviewerId;
                }

                if ($status === 'interview_scheduled' && isset($applicationData['reviewed_at'])) {
                    $applicationData['interview_date'] = $applicationData['reviewed_at']->copy()->addDays(rand(3, 7));
                }

                if (in_array($status, ['accepted', 'rejected']) && isset($applicationData['reviewed_at'])) {
                    $applicationData['decision_date'] = $applicationData['reviewed_at']->copy()->addDays(rand(1, 3));

                    if ($status === 'rejected') {
                        $applicationData['rejection_reason'] = 'Position has been filled. We will keep your application on file.';
                    }

                    if ($status === 'accepted') {
                        $applicationData['company_notes'] = 'Strong candidate with excellent technical skills.';
                    }
                }

                CompanyApplication::create($applicationData);
                $applicationCount++;
            }
        }

        $this->command->info("Created {$applicationCount} company applications.");
    }

    /**
     * Get random application status with weighted probability
     */
    private function getRandomStatus(): string
    {
        $statuses = [
            'pending' => 30,
            'reviewing' => 25,
            'interview_scheduled' => 15,
            'accepted' => 15,
            'rejected' => 15,
        ];

        $total = array_sum($statuses);
        $random = rand(1, $total);

        $cumulative = 0;
        foreach ($statuses as $status => $weight) {
            $cumulative += $weight;
            if ($random <= $cumulative) {
                return $status;
            }
        }

        return 'pending';
    }
}
