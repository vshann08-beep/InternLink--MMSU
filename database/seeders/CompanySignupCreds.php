<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\Company;
use App\Models\CompanyUser;
use Illuminate\Support\Facades\Hash;

class CompanySignupCreds extends Seeder
{
    /**
     * Run the database seeds.
     *
     * This seeder creates HTI/Company accounts from signup credentials.
     * All HTI company accounts created through the signup page are stored here
     * and will be seeded to the database after admin verification.
     *
     * @return void
     */
    public function run(): void
    {
        // Path to the HTI signup credentials storage file
        $storagePath = storage_path('app/hti_signup_credentials.json');
        
        // Array to hold signup credentials
        $htiCredentials = [];
        
        // Check if storage file exists and load existing credentials
        if (file_exists($storagePath)) {
            $fileContents = file_get_contents($storagePath);
            $htiCredentials = json_decode($fileContents, true) ?? [];
            $this->command->info('Loaded ' . count($htiCredentials) . ' HTI credentials from signup storage file.');
        }
        
        // ALSO load from verified_company_accounts.json (used by admin panel)
        $verifiedAccountsPath = storage_path('app/verified_company_accounts.json');
        if (file_exists($verifiedAccountsPath)) {
            $verifiedAccounts = json_decode(file_get_contents($verifiedAccountsPath), true) ?? [];
            $this->command->info('Loaded ' . count($verifiedAccounts) . ' accounts from verified_company_accounts.json.');
            
            // Merge verified accounts into htiCredentials (avoiding duplicates by company_code)
            $existingCodes = array_column($htiCredentials, 'company_code');
            foreach ($verifiedAccounts as $account) {
                if (!in_array($account['company_code'] ?? '', $existingCodes)) {
                    // Convert account format to match htiCredentials format
                    $htiCredentials[] = [
                        'id' => str_replace('VCA-', '', $account['id'] ?? uniqid()),
                        'company_name' => $account['company_name'] ?? '',
                        'company_code' => $account['company_code'] ?? '',
                        'email' => $account['email'] ?? '',
                        'contact_person' => $account['contact_person'] ?? '',
                        'contact_position' => $account['contact_position'] ?? '',
                        'contact_phone' => $account['contact_phone'] ?? '',
                        'industry' => $account['industry'] ?? 'General',
                        'address' => $account['address'] ?? '',
                        'description' => $account['description'] ?? '',
                        'total_slots' => $account['total_slots'] ?? 5,
                        'verification_status' => $account['verification_status'] ?? 'pending',
                        'verified_at' => $account['verified_at'] ?? null,
                        'verified_by' => $account['verified_by'] ?? null,
                        'created_at' => $account['created_at'] ?? now()->toDateTimeString(),
                    ];
                    $this->command->info("Added from verified_company_accounts: {$account['company_name']}");
                }
            }
        }
        
        // Sync verification status from database to JSON file
        // This handles cases where admin verified companies through the UI but JSON wasn't updated
        $updatedInJson = false;
        foreach ($htiCredentials as &$credential) {
            if (($credential['verification_status'] ?? 'pending') === 'pending') {
                // Check if this company is verified in the database
                $dbCompany = Company::where('company_code', $credential['company_code'] ?? '')
                    ->where('is_verified', true)
                    ->first();
                
                if ($dbCompany) {
                    // Update the JSON file to match database status
                    $credential['verification_status'] = 'verified';
                    $credential['verified_at'] = $dbCompany->email_verified_at?->toDateTimeString() ?? now()->toDateTimeString();
                    $credential['verified_by'] = 1; // Default admin
                    $updatedInJson = true;
                    $this->command->info("Synced verified status from DB to JSON: {$credential['company_name']}");
                }
            }
        }
        
        // Save updated credentials back to file if any were synced
        if ($updatedInJson) {
            file_put_contents($storagePath, json_encode($htiCredentials, JSON_PRETTY_PRINT));
            $this->command->info('Updated JSON file with synced verification statuses.');
        }
        
        // Filter only verified credentials for seeding
        $verifiedCredentials = array_filter($htiCredentials, function($cred) {
            return ($cred['verification_status'] ?? 'pending') === 'verified';
        });
        
        // If no verified credentials exist yet, provide default sample data for testing
        if (empty($verifiedCredentials)) {
            $this->command->warn('No verified HTI credentials found. Using sample data for testing.');
            
            $verifiedCredentials = [
                [
                    'id' => 1,
                    'company_name' => 'Sample Tech Solutions Inc.',
                    'company_code' => 'HTI-SAMPLE-001',
                    'email' => 'sample.hti@company.local',
                    'contact_person' => 'John Doe',
                    'contact_position' => 'HR Manager',
                    'contact_phone' => '09123456789',
                    'industry' => 'Information Technology',
                    'address' => '123 Sample Street, Tech City',
                    'description' => 'A sample HTI company for testing purposes',
                    'total_slots' => 10,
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
            // Check if company already exists
            $existingCompany = Company::where('company_code', $credential['company_code'])
                ->orWhere('email', $credential['email'])
                ->first();
            
            if ($existingCompany) {
                $this->command->info("Skipping existing company: {$credential['company_name']} ({$credential['company_code']})");
                $skippedCount++;
                continue;
            }
            
            // Create the Company
            $company = Company::create([
                'name' => $credential['company_name'],
                'company_code' => $credential['company_code'],
                'email' => $credential['email'],
                'password' => Hash::make($credential['password_plain'] ?? $credential['company_code'] . '_TempPass123!'),
                'contact_person' => $credential['contact_person'] ?? null,
                'contact_position' => $credential['contact_position'] ?? null,
                'contact_phone' => $credential['contact_phone'] ?? null,
                'contact_email' => $credential['email'],
                'industry' => $credential['industry'] ?? 'General',
                'address' => $credential['address'] ?? null,
                'description' => $credential['description'] ?? null,
                'total_slots' => $credential['total_slots'] ?? 5,
                'filled_slots' => 0,
                'available_slots' => $credential['total_slots'] ?? 5,
                'is_active' => true,
                'is_verified' => true,
                'email_verified_at' => now(),
            ]);
            
            // Create the primary CompanyUser (admin role for the company)
            $companyUser = CompanyUser::create([
                'company_id' => $company->id,
                'username' => $credential['company_code'],
                'email' => $credential['email'],
                'password' => Hash::make($credential['password_plain'] ?? $credential['company_code'] . '_TempPass123!'),
                'first_name' => explode(' ', $credential['contact_person'] ?? 'Admin')[0],
                'last_name' => explode(' ', $credential['contact_person'] ?? 'User')[1] ?? '',
                'position' => $credential['contact_position'] ?? 'Administrator',
                'department' => 'Management',
                'phone' => $credential['contact_phone'] ?? null,
                'role' => 'admin',
                'is_active' => true,
                'can_review_applications' => true,
                'can_hire' => true,
                'email_verified_at' => now(),
            ]);
            
            $this->command->info("Created HTI Company: {$credential['company_name']} ({$credential['company_code']})");
            $createdCount++;
        }
        
        // Count pending credentials
        $pendingCredentials = array_filter($htiCredentials, function($cred) {
            return ($cred['verification_status'] ?? 'pending') === 'pending';
        });
        $pendingCount = count($pendingCredentials);
        
        // Summary output
        $this->command->info('');
        $this->command->info('========================================');
        $this->command->info('  HTI SIGNUP CREDENTIALS SEEDING');
        $this->command->info('========================================');
        $this->command->info("Total credentials in storage: " . count($htiCredentials));
        $this->command->info("Verified credentials seeded: {$createdCount}");
        $this->command->info("Companies skipped (already exist): {$skippedCount}");
        $this->command->info("Pending verification: {$pendingCount}");
        $this->command->info('');
        
        if ($createdCount > 0) {
            $this->command->info('Login credentials for newly created HTI accounts:');
            $this->command->info('--------------------------------------------------');
            
            foreach ($verifiedCredentials as $credential) {
                if (!Company::where('company_code', $credential['company_code'])->exists()) {
                    continue;
                }
                $this->command->info("  Company: {$credential['company_name']}");
                $this->command->info("  Code:    {$credential['company_code']}");
                $this->command->info("  Email:   {$credential['email']}");
                $this->command->info("  Contact: {$credential['contact_person']}");
                $this->command->info('');
            }
        }
        
        if ($pendingCount > 0) {
            $this->command->info("Note: {$pendingCount} credential(s) are pending admin verification.");
            $this->command->info('      Run this seeder again after admin verification to create those accounts.');
        }
    }
    
    /**
     * Add a new HTI credential to the seeder storage file.
     * This method is called when a new HTI company signs up.
     *
     * @param array $credentialData
     * @return bool
     */
    public static function addCredential(array $credentialData): bool
    {
        $storagePath = storage_path('app/hti_signup_credentials.json');
        
        $existingData = [];
        if (file_exists($storagePath)) {
            $existingData = json_decode(file_get_contents($storagePath), true) ?? [];
        }
        
        // Generate unique ID if not provided
        if (!isset($credentialData['id'])) {
            $credentialData['id'] = count($existingData) + 1;
        }
        
        // Add timestamps
        if (!isset($credentialData['created_at'])) {
            $credentialData['created_at'] = now()->toDateTimeString();
        }
        
        // Set default verification status
        if (!isset($credentialData['verification_status'])) {
            $credentialData['verification_status'] = 'pending';
        }
        
        $existingData[] = $credentialData;
        
        return file_put_contents($storagePath, json_encode($existingData, JSON_PRETTY_PRINT)) !== false;
    }
    
    /**
     * Get all stored HTI signup credentials.
     *
     * @return array
     */
    public static function getCredentials(): array
    {
        $storagePath = storage_path('app/hti_signup_credentials.json');
        
        if (file_exists($storagePath)) {
            return json_decode(file_get_contents($storagePath), true) ?? [];
        }
        
        return [];
    }
    
    /**
     * Get a specific HTI credential by ID.
     *
     * @param int $id
     * @return array|null
     */
    public static function getCredentialById(int $id): ?array
    {
        $credentials = self::getCredentials();
        
        foreach ($credentials as $credential) {
            if (($credential['id'] ?? null) === $id) {
                return $credential;
            }
        }
        
        return null;
    }
    
    /**
     * Update a credential's verification status.
     * Called by admin when verifying HTI accounts.
     *
     * @param int $id
     * @param string $status 'verified' or 'rejected'
     * @param int|null $adminId
     * @param string|null $reason Rejection reason (if rejected)
     * @return bool
     */
    public static function updateVerificationStatus(int $id, string $status, ?int $adminId = null, ?string $reason = null): bool
    {
        $storagePath = storage_path('app/hti_signup_credentials.json');
        
        $credentials = self::getCredentials();
        $updated = false;
        
        foreach ($credentials as &$credential) {
            if (($credential['id'] ?? null) === $id) {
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
            return file_put_contents($storagePath, json_encode($credentials, JSON_PRETTY_PRINT)) !== false;
        }
        
        return false;
    }
    
    /**
     * Clear all stored HTI signup credentials.
     *
     * @return bool
     */
    public static function clearCredentials(): bool
    {
        $storagePath = storage_path('app/hti_signup_credentials.json');
        
        if (file_exists($storagePath)) {
            return file_put_contents($storagePath, json_encode([], JSON_PRETTY_PRINT)) !== false;
        }
        
        return true;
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
     * Check if a company code already exists in pending credentials.
     *
     * @param string $companyCode
     * @return bool
     */
    public static function companyCodeExists(string $companyCode): bool
    {
        $credentials = self::getCredentials();
        
        foreach ($credentials as $credential) {
            if (($credential['company_code'] ?? '') === $companyCode) {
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
}
