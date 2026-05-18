<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\Announcement;

class AnnouncementSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        // Sample announcements for testing
        $announcements = [
            [
                'title' => 'Internship Orientation Schedule',
                'content' => 'All interns are required to attend the orientation session on January 15, 2024 at 9:00 AM. Please bring your internship requirements and be at the venue 30 minutes early.',
                'author_type' => 'coordinator',
                'author_id' => 1,
                'author_name' => 'Coordinator - Dr. Smith',
                'is_active' => true,
                'expires_at' => null,
                'created_at' => now()->subDays(2),
                'updated_at' => now()->subDays(2),
            ],
            [
                'title' => 'Company Partnerships Update',
                'content' => 'We are pleased to announce new partnership opportunities with leading tech companies. Interested students should submit their resumes by the end of this month.',
                'author_type' => 'hti',
                'author_id' => 2,
                'author_name' => 'HTI - Tech Innovations Inc.',
                'is_active' => true,
                'expires_at' => null,
                'created_at' => now()->subDays(3),
                'updated_at' => now()->subDays(3),
            ],
            [
                'title' => 'Deadline Extension for Requirements',
                'content' => 'The submission deadline for internship requirements has been extended to January 31, 2024. Please ensure all documents are complete and properly signed.',
                'author_type' => 'coordinator',
                'author_id' => 1,
                'author_name' => 'Coordinator - Prof. Johnson',
                'is_active' => true,
                'expires_at' => null,
                'created_at' => now()->subDays(4),
                'updated_at' => now()->subDays(4),
            ],
        ];

        foreach ($announcements as $announcement) {
            Announcement::create($announcement);
        }
    }
}
