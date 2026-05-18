<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\User;
use Illuminate\Support\Facades\Hash;

class SignUpCredentialsSeeder extends Seeder
{
    /**
     * Run the database seeds.
     *
     * This seeder creates users from credentials stored during student signup.
     * All student accounts created through the signup page are stored here
     * and will be seeded to the database.
     *
     * @return void
     */
    public function run(): void
    {
        // Path to the signup credentials storage file
        $storagePath = storage_path('app/signup_credentials.json');
        
        // Array to hold signup credentials
        $signupCredentials = [];
        
        // Check if storage file exists and load existing credentials
        if (file_exists($storagePath)) {
            $fileContents = file_get_contents($storagePath);
            $signupCredentials = json_decode($fileContents, true) ?? [];
            $this->command->info('Loaded ' . count($signupCredentials) . ' credentials from signup storage file.');
        }
        
        // If no credentials exist yet, provide default sample data for testing
        if (empty($signupCredentials)) {
            $this->command->warn('No signup credentials found in storage. Using sample data for testing.');
            
            $signupCredentials = [
                [
                    'name' => 'Sample Student User',
                    'student_id' => '22-039999',
                    'email' => 'sample.student@signup.local',
                    'department' => 'College of Computing and Information Sciences',
                    'year_section' => '4A',
                    'course' => 'Computer Science',
                    'gender' => 'male',
                    'password_plain' => 'StudentPass123!',
                    'created_at' => now()->toDateTimeString(),
                ],
            ];
        }
        
        $createdCount = 0;
        $skippedCount = 0;
        
        foreach ($signupCredentials as $credential) {
            // Check if user already exists
            $existingUser = User::where('student_id', $credential['student_id'])
                ->orWhere('email', $credential['email'])
                ->first();
            
            if ($existingUser) {
                $this->command->info("Skipping existing user: {$credential['name']} ({$credential['student_id']})");
                $skippedCount++;
                continue;
            }
            
            // Create the user from signup credentials
            $user = User::create([
                'name' => $credential['name'],
                'student_id' => $credential['student_id'],
                'email' => $credential['email'],
                'password' => Hash::make($credential['password_plain'] ?? $credential['student_id']),
                'role' => 'student',
                'user_type' => 'student',
                'department' => $credential['department'],
                'year_section' => $credential['year_section'],
                'course' => $credential['course'],
                'gender' => $credential['gender'] ?? 'male',
                'is_enrolled' => false,
                'is_active' => true,
                'verification_status' => 'pending',
                'verified_at' => null,
            ]);
            
            $this->command->info("Created user: {$credential['name']} ({$credential['student_id']}) - {$credential['course']} {$credential['year_section']}");
            $createdCount++;
        }
        
        // Summary output
        $this->command->info('');
        $this->command->info('========================================');
        $this->command->info('  SIGNUP CREDENTIALS SEEDING COMPLETE');
        $this->command->info('========================================');
        $this->command->info("Total credentials processed: " . count($signupCredentials));
        $this->command->info("Users created: {$createdCount}");
        $this->command->info("Users skipped (already exist): {$skippedCount}");
        $this->command->info('');
        $this->command->info('Login credentials for newly created accounts:');
        $this->command->info('----------------------------------------------');
        
        foreach ($signupCredentials as $credential) {
            $this->command->info("  Name:     {$credential['name']}");
            $this->command->info("  ID:       {$credential['student_id']}");
            $this->command->info("  Email:    {$credential['email']}");
            $this->command->info("  Password: " . ($credential['password_plain'] ?? $credential['student_id']));
            $this->command->info('');
        }
        
        $this->command->info('Note: Accounts are created with PENDING verification status.');
        $this->command->info('      An admin must verify the account before the student can log in.');
    }
    
    /**
     * Add a new credential to the seeder storage file.
     * This method can be called to programmatically add credentials.
     *
     * @param array $credentialData
     * @return bool
     */
    public static function addCredential(array $credentialData): bool
    {
        $storagePath = storage_path('app/signup_credentials.json');
        
        $existingData = [];
        if (file_exists($storagePath)) {
            $existingData = json_decode(file_get_contents($storagePath), true) ?? [];
        }
        
        // Add timestamp if not provided
        if (!isset($credentialData['created_at'])) {
            $credentialData['created_at'] = now()->toDateTimeString();
        }
        
        $existingData[] = $credentialData;
        
        return file_put_contents($storagePath, json_encode($existingData, JSON_PRETTY_PRINT)) !== false;
    }
    
    /**
     * Get all stored signup credentials.
     *
     * @return array
     */
    public static function getCredentials(): array
    {
        $storagePath = storage_path('app/signup_credentials.json');
        
        if (file_exists($storagePath)) {
            return json_decode(file_get_contents($storagePath), true) ?? [];
        }
        
        return [];
    }
    
    /**
     * Clear all stored signup credentials.
     *
     * @return bool
     */
    public static function clearCredentials(): bool
    {
        $storagePath = storage_path('app/signup_credentials.json');
        
        if (file_exists($storagePath)) {
            return file_put_contents($storagePath, json_encode([], JSON_PRETTY_PRINT)) !== false;
        }
        
        return true;
    }

    /**
     * Get all student IDs from signup credentials.
     * Used by RFID Registration Portal to filter students.
     *
     * @return array
     */
    public static function getCredentialsStudentIds(): array
    {
        $storagePath = storage_path('app/signup_credentials.json');
        
        if (!file_exists($storagePath)) {
            // Return sample student ID from default data
            return ['22-039999'];
        }
        
        $credentials = json_decode(file_get_contents($storagePath), true) ?? [];
        
        if (empty($credentials)) {
            return ['22-039999'];
        }
        
        return array_column($credentials, 'student_id');
    }
}
