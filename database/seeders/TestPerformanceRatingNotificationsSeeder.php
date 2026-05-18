<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\Notification;
use App\Models\User;

class TestPerformanceRatingNotificationsSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        // CCIS 4th Year Student IDs from CCISFourthYearStudentsSeeder
        $studentIds = [
            '22-030001', // Maria Santos
            '22-030045', // John Michael Cruz
            '22-030089', // Angela Marie Reyes
            '22-030112', // Mark Daniel Garcia
            '22-030156', // Princess Joy Mendoza
            '22-030178', // Kenneth Bryan Lim
            '22-030234', // Jenica Mae Flores
            '22-030267', // Ryan Joseph Torres
            '22-030298', // Christine Joy Aquino
            '22-030334', // Michael Angelo Bautista
        ];

        $companies = [
            'Ilocos Norte Provincial Government',
            'Northwind Technologies Inc.',
            'MMSU IT Services',
            'Digital Solutions PH',
        ];

        $ratings = [3, 4, 5, 4, 5]; // Good to Excellent ratings
        $ratingLabels = [
            1 => 'Poor - Needs significant improvement',
            2 => 'Fair - Below expectations',
            3 => 'Good - Meets expectations',
            4 => 'Very Good - Exceeds expectations',
            5 => 'Excellent - Outstanding performance',
        ];

        $notes = [
            'Shows great initiative and dedication to assigned tasks. Keep up the good work!',
            'Consistently meets deadlines and produces quality output. A valuable team member.',
            'Demonstrates strong technical skills and willingness to learn new technologies.',
            'Excellent communication skills and works well with the team. Highly recommended!',
            'Outstanding performance throughout the internship period. Exceeds all expectations!',
        ];

        $createdCount = 0;

        foreach ($studentIds as $index => $studentId) {
            // Check if student exists in database
            $user = User::where('student_id', $studentId)->first();
            
            if (!$user) {
                $this->command->warn("Student {$studentId} not found, skipping...");
                continue;
            }

            // Use student_id from user record to ensure correct format
            $targetStudentId = $user->student_id;

            $rating = $ratings[$index % count($ratings)];
            $company = $companies[$index % count($companies)];
            $note = $notes[$index % count($notes)];

            // Check if notification already exists to avoid duplicates
            $existing = Notification::where('student_id', $targetStudentId)
                ->where('type', 'performance_rated')
                ->where('data->rating', $rating)
                ->first();

            if ($existing) {
                $this->command->info("Notification already exists for {$user->name} ({$targetStudentId}), skipping...");
                continue;
            }

            // Create performance rating notification
            $notification = Notification::create([
                'student_id' => $targetStudentId,
                'title' => 'Performance Rating Updated',
                'message' => "Your performance has been rated {$rating}/5: {$ratingLabels[$rating]}",
                'type' => 'performance_rated',
                'notifiable_type' => \App\Models\CompanyIntern::class,
                'notifiable_id' => $index + 1,
                'is_read' => false,
                'data' => [
                    'rating' => $rating,
                    'rating_label' => $ratingLabels[$rating],
                    'notes' => $note,
                    'company_name' => $company,
                    'evaluated_at' => now()->subDays(rand(1, 7))->toISOString(),
                ],
            ]);

            $createdCount++;
            $this->command->info("Created rating notification for {$user->name} ({$targetStudentId}): {$rating}/5 stars from {$company}");
        }

        $this->command->info("");
        $this->command->info("✅ Successfully created {$createdCount} performance rating notifications!");
        $this->command->info("");
        $this->command->info("Students can now login and see their rating notifications in the bell icon.");
        $this->command->info("Example student login:");
        $this->command->info("  ID: 22-030001");
        $this->command->info("  Password: 22-030001");
    }
}
