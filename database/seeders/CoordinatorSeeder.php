<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\Coordinator;
use App\Models\User;

class CoordinatorSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        // Get existing coordinator users
        $users = User::where('role', 'coordinator')->get();
        
        foreach ($users as $user) {
            Coordinator::firstOrCreate(
                ['email' => $user->email],
                [
                    'user_id' => $user->id,
                    'name' => $user->name,
                    'employee_id' => $user->employee_id,
                    'department' => $user->department,
                    'is_active' => true,
                ]
            );
        }
        
        $this->command->info('Coordinators seeded successfully!');
    }
}
