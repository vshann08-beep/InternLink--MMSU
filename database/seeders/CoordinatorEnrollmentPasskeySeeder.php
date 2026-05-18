<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\User;

class CoordinatorEnrollmentPasskeySeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        // Get all coordinators without enrollment_passkey
        $coordinators = User::where('role', 'coordinator')
            ->whereNull('enrollment_passkey')
            ->get();

        foreach ($coordinators as $coordinator) {
            // Generate 6-character alphanumeric passkey
            $passkey = $this->generateUniquePasskey();
            
            $coordinator->update([
                'enrollment_passkey' => $passkey
            ]);

            $this->command->info("Generated passkey for {$coordinator->name}: {$passkey}");
        }

        $this->command->info("Enrollment passkeys generated for {$coordinators->count()} coordinators.");
    }

    /**
     * Generate a unique 6-character enrollment passkey
     */
    private function generateUniquePasskey(): string
    {
        $characters = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789'; // Removed similar looking characters
        
        do {
            $passkey = '';
            for ($i = 0; $i < 6; $i++) {
                $passkey .= $characters[random_int(0, strlen($characters) - 1)];
            }
            $passkey = strtoupper($passkey);
        } while (User::where('enrollment_passkey', $passkey)->exists());

        return $passkey;
    }
}
