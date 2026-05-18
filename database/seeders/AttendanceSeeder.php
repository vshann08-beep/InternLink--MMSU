<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\User;
use App\Models\StudentProgress;
use Illuminate\Support\Facades\Hash;

class AttendanceSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        // Create test students with RFID tags
        $students = [
            [
                'name' => 'John Smith',
                'email' => 'john.smith@example.com',
                'student_id' => '2023-001',
                'rfid_tag' => 'RFID-001-ABC',
                'password' => Hash::make('password'),
            ],
            [
                'name' => 'Sarah Johnson',
                'email' => 'sarah.j@example.com',
                'student_id' => '2023-002',
                'rfid_tag' => 'RFID-002-DEF',
                'password' => Hash::make('password'),
            ],
            [
                'name' => 'Michael Brown',
                'email' => 'm.brown@example.com',
                'student_id' => '2023-003',
                'rfid_tag' => 'RFID-003-GHI',
                'password' => Hash::make('password'),
            ],
            [
                'name' => 'Emily Davis',
                'email' => 'emily.d@example.com',
                'student_id' => '2023-004',
                'rfid_tag' => 'RFID-004-JKL',
                'password' => Hash::make('password'),
            ],
        ];

        foreach ($students as $studentData) {
            $user = User::updateOrCreate(
                ['email' => $studentData['email']],
                array_merge($studentData, ['role' => 'student'])
            );

            // Create student progress record
            StudentProgress::updateOrCreate(
                ['student_id' => $studentData['student_id']],
                [
                    'student_name' => $studentData['name'],
                    'student_email' => $studentData['email'],
                    'hours_required' => 480,
                    'start_date' => now()->subMonths(2),
                ]
            );
        }

        // Create attendance officer user
        User::updateOrCreate(
            ['email' => 'attendance@internlink.com'],
            [
                'name' => 'Attendance Officer',
                'password' => Hash::make('internlink123'),
                'role' => 'attendance',
            ]
        );

        $this->command->info('Attendance seeder completed successfully!');
        $this->command->info('Test RFID Tags:');
        foreach ($students as $student) {
            $this->command->info("  {$student['name']}: {$student['rfid_tag']}");
        }
    }
}
