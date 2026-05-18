<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\Application;
use App\Models\Notification;

class NotificationSeeder extends Seeder
{
    /**
     * Run the database seeds.
     *
     * @return void
     */
    public function run()
    {
        // Create sample applications
        $applications = [
            [
                'student_name' => 'John Doe',
                'student_id' => 'TEMP-2023-001',
                'student_email' => 'temp.student@internlink.com',
                'company_name' => 'Tech Solutions Inc.',
                'position' => 'Web Developer Intern',
                'status' => 'accepted',
                'notes' => 'Great portfolio, strong technical skills',
            ],
            [
                'student_name' => 'John Doe',
                'student_id' => 'TEMP-2023-001',
                'student_email' => 'temp.student@internlink.com',
                'company_name' => 'Digital Agency',
                'position' => 'Frontend Developer',
                'status' => 'rejected',
                'notes' => 'Position filled, but impressive resume',
            ],
        ];

        foreach ($applications as $app) {
            Application::create($app);
        }

        // Create sample notifications
        $notifications = [
            [
                'student_id' => 'TEMP-2023-001',
                'title' => 'Application Accepted!',
                'message' => 'Your application for Web Developer Intern at Tech Solutions Inc. has been accepted.',
                'type' => 'application_accepted',
                'is_read' => false,
                'notifiable_type' => Application::class,
                'notifiable_id' => 1,
            ],
            [
                'student_id' => 'TEMP-2023-001',
                'title' => 'Application Rejected',
                'message' => 'Your application for Frontend Developer at Digital Agency has been rejected.',
                'type' => 'application_rejected',
                'is_read' => false,
                'notifiable_type' => Application::class,
                'notifiable_id' => 2,
            ],
            [
                'student_id' => 'TEMP-2023-001',
                'title' => 'Welcome to InternLink!',
                'message' => 'Your account has been successfully created. Start exploring available internship opportunities.',
                'type' => 'general',
                'is_read' => true,
                'notifiable_type' => null,
                'notifiable_id' => null,
            ],
        ];

        foreach ($notifications as $notif) {
            Notification::create($notif);
        }
    }
}
