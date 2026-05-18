<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class AdminSeeder extends Seeder
{
    /**
     * Run the database seeds for Admin accounts.
     */
    public function run(): void
    {
        $this->command->info('Creating Admin accounts...');

        $admins = [
            [
                'name' => 'System Administrator',
                'email' => 'admin@internlink.com',
                'password' => Hash::make('Admin@2026!'),
                'student_id' => 'ADMIN-2026-001',
                'role' => 'admin',
                'user_type' => User::TYPE_STUDENT,
                'department' => 'System Administration',
                'phone' => '09191234567',
                'is_active' => true,
            ],
            [
                'name' => 'Super Admin',
                'email' => 'superadmin@internlink.com',
                'password' => Hash::make('SuperAdmin@2026!'),
                'student_id' => 'ADMIN-2026-002',
                'role' => 'admin',
                'user_type' => User::TYPE_STUDENT,
                'department' => 'System Administration',
                'phone' => '09192345678',
                'is_active' => true,
            ],
            [
                'name' => 'Mariano Marcos',
                'email' => 'marcos.admin@internlink.com',
                'password' => Hash::make('Marcos@2026!'),
                'student_id' => 'ADMIN-MMSU-001',
                'role' => 'admin',
                'user_type' => User::TYPE_STUDENT,
                'department' => 'University Administration',
                'phone' => '09193456789',
                'is_active' => true,
            ],
        ];

        foreach ($admins as $admin) {
            User::updateOrCreate(
                ['email' => $admin['email']],
                $admin
            );
        }

        $this->command->info('========================================');
        $this->command->info('Admin accounts created successfully!');
        $this->command->info('========================================');
        $this->command->info('Admin Login Credentials:');
        $this->command->info('----------------------------------------');
        $this->command->info('Email: admin@internlink.com');
        $this->command->info('Password: Admin@2026!');
        $this->command->info('----------------------------------------');
        $this->command->info('Email: superadmin@internlink.com');
        $this->command->info('Password: SuperAdmin@2026!');
        $this->command->info('----------------------------------------');
        $this->command->info('Email: marcos.admin@internlink.com');
        $this->command->info('Password: Marcos@2026!');
        $this->command->info('========================================');
    }
}
