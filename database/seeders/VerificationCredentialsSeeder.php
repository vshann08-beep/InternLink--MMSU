<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\PendingCredential;
use Illuminate\Support\Facades\Hash;

class VerificationCredentialsSeeder extends Seeder
{
    /**
     * Run the database seeds.
     * Creates pending credentials for students and coordinators that need admin verification.
     */
    public function run(): void
    {
        // Student 1: Carrielyn Kate Rosaro
        PendingCredential::create([
            'credential_id' => '22-020764',
            'role' => 'student',
            'password' => Hash::make('22-020764'),
            'name' => 'Carrielyn Kate Rosaro',
            'email' => '22-020764@internlink.local',
            'department' => 'College of Computing and Information Sciences',
            'gender' => 'Female',
            'year_section' => '4A',
            'additional_info' => [
                'course' => 'BS Information Technology',
                'contact_number' => null,
                'address' => null,
            ],
            'status' => 'pending',
            'submitted_at' => now(),
        ]);

        // Student 2: Reymond Sebastian
        PendingCredential::create([
            'credential_id' => '22-020628',
            'role' => 'student',
            'password' => Hash::make('22-020628'),
            'name' => 'Reymond Sebastian',
            'email' => '22-020628@internlink.local',
            'department' => 'College of Computing and Information Sciences',
            'gender' => 'Male',
            'year_section' => '4A',
            'additional_info' => [
                'course' => 'BS Information Technology',
                'contact_number' => null,
                'address' => null,
            ],
            'status' => 'pending',
            'submitted_at' => now(),
        ]);

        // Coordinator: Christian Sagadraca
        PendingCredential::create([
            'credential_id' => '88-1000',
            'role' => 'coordinator',
            'password' => Hash::make('88-1000'),
            'name' => 'Christian Sagadraca',
            'email' => '88-1000@internlink.local',
            'department' => 'Department of Information Technology',
            'gender' => null,
            'year_section' => null,
            'additional_info' => [
                'position' => 'Internship Coordinator',
                'contact_number' => null,
                'office' => null,
            ],
            'status' => 'pending',
            'submitted_at' => now(),
        ]);

        $this->command->info('Verification credentials seeded successfully!');
        $this->command->info('');
        $this->command->info('Students:');
        $this->command->info('  - Carrielyn Kate Rosaro (22-020764) - Pending Verification');
        $this->command->info('  - Reymond Sebastian (22-020628) - Pending Verification');
        $this->command->info('');
        $this->command->info('Coordinator:');
        $this->command->info('  - Christian Sagadraca (88-1000) - Pending Verification');
        $this->command->info('');
        $this->command->info('Login credentials (will work after admin verification):');
        $this->command->info('  Students:');
        $this->command->info('    ID: 22-020764, Pass: 22-020764');
        $this->command->info('    ID: 22-020628, Pass: 22-020628');
        $this->command->info('  Coordinator:');
        $this->command->info('    ID: 88-1000, Pass: 88-1000');
    }
}
