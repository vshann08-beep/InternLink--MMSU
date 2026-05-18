<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\User;
use App\Models\Coordinator;
use App\Models\GeneratedCredential;
use Illuminate\Support\Facades\Hash;

class CoordinatorSignUpCreds extends Seeder
{
    /**
     * Path to the JSON storage file for coordinator signup credentials.
     */
    private static string $storagePath = 'app/coordinator_signup_credentials.json';

    /**
     * Run the database seeds.
     *
     * This seeder creates coordinator accounts from signup credentials.
     * All coordinator accounts created through the signup page are stored here
     * and will be seeded to the database after admin verification.
     *
     * @return void
     */
    public function run(): void
    {
        $credentials = self::getCredentials();
        
        $this->command->info('Loaded ' . count($credentials) . ' coordinator credentials from signup storage file.');
        
        // Filter only verified credentials for seeding
        $verifiedCredentials = array_filter($credentials, function($cred) {
            return ($cred['verification_status'] ?? 'pending') === 'verified';
        });
        
        // If no verified credentials exist yet, provide default sample data for testing
        if (empty($verifiedCredentials)) {
            $this->command->warn('No verified coordinator credentials found. Using sample data for testing.');
            
            $verifiedCredentials = [
                [
                    'id' => 'COORD-SAMPLE-001',
                    'name' => 'Sample Coordinator',
                    'email' => 'sample.coordinator@internlink.local',
                    'employee_id' => 'COORD-SAMPLE-001',
                    'password_plain' => 'CoordinatorPass123!',
                    'department' => 'Information Technology',
                    'phone' => '09123456789',
                    'verification_status' => 'verified',
                    'verified_at' => now()->toDateTimeString(),
                    'verified_by' => 1,
                    'created_at' => now()->toDateTimeString(),
                ],
            ];
        }
        
        $createdCount = 0;
        $skippedCount = 0;
        $pendingCount = 0;
        
        foreach ($verifiedCredentials as $credential) {
            // Check if user already exists
            $existingUser = User::where('email', $credential['email'])
                ->orWhere('employee_id', $credential['employee_id'])
                ->first();
            
            if ($existingUser) {
                $this->command->info("Skipping existing coordinator: {$credential['name']} ({$credential['employee_id']})");
                $skippedCount++;
                continue;
            }
            
            // Create the User
            $user = User::create([
                'name' => $credential['name'],
                'email' => $credential['email'],
                'password' => Hash::make($credential['password_plain'] ?? $credential['employee_id']),
                'role' => 'coordinator',
                'user_type' => 'coordinator',
                'employee_id' => $credential['employee_id'],
                'department' => $credential['department'],
                'phone' => $credential['phone'] ?? null,
                'is_active' => true,
                'verification_status' => 'verified',
                'verified_at' => now(),
                'is_enrolled' => true,
                'enrolled_at' => now(),
            ]);
            
            // Create the Coordinator record
            Coordinator::create([
                'user_id' => $user->id,
                'name' => $credential['name'],
                'email' => $credential['email'],
                'employee_id' => $credential['employee_id'],
                'department' => $credential['department'],
                'phone' => $credential['phone'] ?? null,
                'is_active' => true,
            ]);
            
            // Create the GeneratedCredential record for login
            GeneratedCredential::updateOrCreate(
                ['credential_id' => $credential['employee_id']],
                [
                    'role' => 'coordinator',
                    'password' => Hash::make($credential['password_plain'] ?? $credential['employee_id']),
                    'name' => $credential['name'],
                    'email' => $credential['email'],
                    'department' => $credential['department'],
                    'additional_info' => [
                        'department' => $credential['department'],
                        'employee_id' => $credential['employee_id'],
                        'phone' => $credential['phone'] ?? null,
                    ],
                    'is_active' => true,
                    'is_assigned' => true,
                    'assigned_at' => now(),
                    'assigned_to_user_id' => $credential['employee_id'],
                    'assigned_by_admin_id' => $credential['verified_by'] ?? 1,
                ]
            );
            
            $this->command->info("Created Coordinator: {$credential['name']} ({$credential['employee_id']}) - {$credential['department']}");
            $createdCount++;
        }
        
        // Count pending credentials
        $pendingCredentials = array_filter($credentials, function($cred) {
            return ($cred['verification_status'] ?? 'pending') === 'pending';
        });
        $pendingCount = count($pendingCredentials);
        
        // Summary output
        $this->command->info('');
        $this->command->info('========================================');
        $this->command->info('  COORDINATOR SIGNUP CREDENTIALS SEEDING');
        $this->command->info('========================================');
        $this->command->info("Total credentials in storage: " . count($credentials));
        $this->command->info("Verified credentials seeded: {$createdCount}");
        $this->command->info("Coordinators skipped (already exist): {$skippedCount}");
        $this->command->info("Pending verification: {$pendingCount}");
        $this->command->info('');
        
        if ($createdCount > 0) {
            $this->command->info('Login credentials for newly created coordinator accounts:');
            $this->command->info('--------------------------------------------------');
            
            foreach ($verifiedCredentials as $credential) {
                if (User::where('employee_id', $credential['employee_id'])->exists()) {
                    $this->command->info("  Name:     {$credential['name']}");
                    $this->command->info("  ID:       {$credential['employee_id']}");
                    $this->command->info("  Email:    {$credential['email']}");
                    $this->command->info("  Password: " . ($credential['password_plain'] ?? $credential['employee_id']));
                    $this->command->info("  Department: {$credential['department']}");
                    $this->command->info('');
                }
            }
        }
        
        if ($pendingCount > 0) {
            $this->command->info("Note: {$pendingCount} credential(s) are pending admin verification.");
            $this->command->info('      Run this seeder again after admin verification to create those accounts.');
        }
    }
    
    /**
     * Get the full path to the storage file.
     */
    private static function getStoragePath(): string
    {
        return storage_path(self::$storagePath);
    }
    
    /**
     * Ensure the storage file exists.
     */
    private static function ensureStorageExists(): void
    {
        $path = self::getStoragePath();
        if (!file_exists($path)) {
            file_put_contents($path, json_encode([], JSON_PRETTY_PRINT));
        }
    }
    
    /**
     * Add a new coordinator credential to the storage file.
     * This method is called when a new coordinator signs up.
     *
     * @param array $credentialData
     * @return bool
     */
    public static function addCredential(array $credentialData): bool
    {
        self::ensureStorageExists();
        
        $credentials = self::getCredentials();
        
        // Generate unique ID if not provided
        if (!isset($credentialData['id'])) {
            $credentialData['id'] = 'COORD-' . strtoupper(uniqid());
        }
        
        // Add timestamps
        if (!isset($credentialData['created_at'])) {
            $credentialData['created_at'] = now()->toDateTimeString();
        }
        
        // Set default verification status
        if (!isset($credentialData['verification_status'])) {
            $credentialData['verification_status'] = 'pending';
        }
        
        $credentials[] = $credentialData;
        
        return self::saveCredentials($credentials);
    }
    
    /**
     * Get all stored coordinator signup credentials.
     *
     * @return array
     */
    public static function getCredentials(): array
    {
        self::ensureStorageExists();
        
        $content = file_get_contents(self::getStoragePath());
        return json_decode($content, true) ?? [];
    }
    
    /**
     * Get a specific coordinator credential by ID.
     *
     * @param string $id
     * @return array|null
     */
    public static function getCredentialById(string $id): ?array
    {
        $credentials = self::getCredentials();
        
        foreach ($credentials as $credential) {
            if (($credential['id'] ?? '') === $id) {
                return $credential;
            }
        }
        
        return null;
    }
    
    /**
     * Update a credential's verification status.
     * Called by admin when verifying coordinator accounts.
     *
     * @param string $id
     * @param string $status 'verified' or 'rejected'
     * @param int|null $adminId
     * @param string|null $reason Rejection reason (if rejected)
     * @return bool
     */
    public static function updateVerificationStatus(string $id, string $status, ?int $adminId = null, ?string $reason = null): bool
    {
        $credentials = self::getCredentials();
        $updated = false;
        
        foreach ($credentials as &$credential) {
            if (($credential['id'] ?? '') === $id) {
                $credential['verification_status'] = $status;
                $credential['verified_at'] = now()->toDateTimeString();
                $credential['verified_by'] = $adminId;
                if ($reason) {
                    $credential['rejection_reason'] = $reason;
                }
                $updated = true;
                break;
            }
        }
        
        if ($updated) {
            return self::saveCredentials($credentials);
        }
        
        return false;
    }
    
    /**
     * Save credentials to storage file.
     */
    private static function saveCredentials(array $credentials): bool
    {
        return file_put_contents(self::getStoragePath(), json_encode($credentials, JSON_PRETTY_PRINT)) !== false;
    }
    
    /**
     * Clear all stored coordinator signup credentials.
     *
     * @return bool
     */
    public static function clearCredentials(): bool
    {
        return self::saveCredentials([]);
    }
    
    /**
     * Get credentials pending verification.
     *
     * @return array
     */
    public static function getPendingCredentials(): array
    {
        $credentials = self::getCredentials();
        
        return array_filter($credentials, function($cred) {
            return ($cred['verification_status'] ?? 'pending') === 'pending';
        });
    }
    
    /**
     * Get verified credentials.
     *
     * @return array
     */
    public static function getVerifiedCredentials(): array
    {
        $credentials = self::getCredentials();
        
        return array_filter($credentials, function($cred) {
            return ($cred['verification_status'] ?? 'pending') === 'verified';
        });
    }
    
    /**
     * Check if an employee ID already exists in pending credentials.
     *
     * @param string $employeeId
     * @return bool
     */
    public static function employeeIdExists(string $employeeId): bool
    {
        $credentials = self::getCredentials();
        
        foreach ($credentials as $credential) {
            if (($credential['employee_id'] ?? '') === $employeeId) {
                return true;
            }
        }
        
        return false;
    }
    
    /**
     * Check if an email already exists in pending credentials.
     *
     * @param string $email
     * @return bool
     */
    public static function emailExists(string $email): bool
    {
        $credentials = self::getCredentials();
        
        foreach ($credentials as $credential) {
            if (($credential['email'] ?? '') === $email) {
                return true;
            }
        }
        
        return false;
    }
    
    /**
     * Get verification statistics.
     *
     * @return array
     */
    public static function getStats(): array
    {
        $credentials = self::getCredentials();
        
        $stats = [
            'total' => count($credentials),
            'pending' => 0,
            'verified' => 0,
            'rejected' => 0,
        ];
        
        foreach ($credentials as $credential) {
            $status = $credential['verification_status'] ?? 'pending';
            if (isset($stats[$status])) {
                $stats[$status]++;
            }
        }
        
        return $stats;
    }
}
