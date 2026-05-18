<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Storage;

class VerifiedCompanyAccounts extends Seeder
{
    /**
     * Path to the JSON storage file
     */
    private static string $storagePath = 'app/verified_company_accounts.json';

    /**
     * Get the full path to the storage file
     */
    private static function getStoragePath(): string
    {
        return storage_path(self::$storagePath);
    }

    /**
     * Ensure the storage file exists
     */
    private static function ensureStorageExists(): void
    {
        $path = self::getStoragePath();
        if (!file_exists($path)) {
            file_put_contents($path, json_encode([], JSON_PRETTY_PRINT));
        }
    }

    /**
     * Get all verified company accounts
     */
    public static function getAllAccounts(): array
    {
        self::ensureStorageExists();
        $content = file_get_contents(self::getStoragePath());
        return json_decode($content, true) ?: [];
    }

    /**
     * Get accounts by status (pending, verified, rejected)
     */
    public static function getAccountsByStatus(string $status): array
    {
        $accounts = self::getAllAccounts();
        return array_filter($accounts, function ($account) use ($status) {
            return ($account['verification_status'] ?? 'pending') === $status;
        });
    }

    /**
     * Get a single account by ID
     */
    public static function getAccountById(string $id): ?array
    {
        $accounts = self::getAllAccounts();
        foreach ($accounts as $account) {
            if ($account['id'] === $id) {
                return $account;
            }
        }
        return null;
    }

    /**
     * Add a new verified company account
     */
    public static function addAccount(array $data): bool
    {
        self::ensureStorageExists();
        
        $accounts = self::getAllAccounts();
        
        // Generate unique ID
        $id = 'VCA-' . strtoupper(uniqid());
        
        $account = [
            'id' => $id,
            'company_name' => $data['company_name'] ?? '',
            'company_code' => $data['company_code'] ?? '',
            'email' => $data['email'] ?? '',
            'password_plain' => $data['password_plain'] ?? '',
            'industry' => $data['industry'] ?? '',
            'address' => $data['address'] ?? '',
            'contact_person' => $data['contact_person'] ?? '',
            'contact_position' => $data['contact_position'] ?? '',
            'contact_phone' => $data['contact_phone'] ?? '',
            'total_slots' => $data['total_slots'] ?? 0,
            'description' => $data['description'] ?? '',
            'verification_status' => $data['verification_status'] ?? 'pending',
            'created_at' => now()->toIso8601String(),
            'verified_at' => null,
            'verified_by' => null,
            'rejection_reason' => null,
        ];
        
        $accounts[] = $account;
        
        return self::saveAccounts($accounts);
    }

    /**
     * Update account verification status
     */
    public static function updateVerificationStatus(string $id, string $status, ?string $verifiedBy = null, ?string $rejectionReason = null): bool
    {
        $accounts = self::getAllAccounts();
        $found = false;
        
        foreach ($accounts as &$account) {
            if ($account['id'] === $id) {
                $account['verification_status'] = $status;
                
                if ($status === 'verified') {
                    $account['verified_at'] = now()->toIso8601String();
                    $account['verified_by'] = $verifiedBy;
                    $account['rejection_reason'] = null;
                } elseif ($status === 'rejected') {
                    $account['rejection_reason'] = $rejectionReason;
                }
                
                $found = true;
                break;
            }
        }
        
        if (!$found) {
            return false;
        }
        
        return self::saveAccounts($accounts);
    }

    /**
     * Update an account by ID
     */
    public static function updateAccount(string $id, array $data): bool
    {
        $accounts = self::getAllAccounts();
        $found = false;
        
        foreach ($accounts as &$account) {
            if ($account['id'] === $id) {
                // Update allowed fields
                $updatableFields = [
                    'company_name', 'company_code', 'email', 'industry',
                    'address', 'contact_person', 'contact_position',
                    'contact_phone', 'total_slots', 'description'
                ];
                
                foreach ($updatableFields as $field) {
                    if (isset($data[$field])) {
                        $account[$field] = $data[$field];
                    }
                }
                
                $account['updated_at'] = now()->toIso8601String();
                $found = true;
                break;
            }
        }
        
        if (!$found) {
            return false;
        }
        
        return self::saveAccounts($accounts);
    }

    /**
     * Delete an account by ID
     */
    public static function deleteAccount(string $id): bool
    {
        $accounts = self::getAllAccounts();
        $initialCount = count($accounts);
        
        $accounts = array_filter($accounts, function ($account) use ($id) {
            return $account['id'] !== $id;
        });
        
        if (count($accounts) === $initialCount) {
            return false;
        }
        
        // Re-index array
        $accounts = array_values($accounts);
        
        return self::saveAccounts($accounts);
    }

    /**
     * Get verification statistics
     */
    public static function getStats(): array
    {
        $accounts = self::getAllAccounts();
        
        $stats = [
            'total' => count($accounts),
            'pending' => 0,
            'verified' => 0,
            'rejected' => 0,
        ];
        
        foreach ($accounts as $account) {
            $status = $account['verification_status'] ?? 'pending';
            if (isset($stats[$status])) {
                $stats[$status]++;
            }
        }
        
        return $stats;
    }

    /**
     * Check if company code exists in verified accounts
     */
    public static function companyCodeExists(string $companyCode): bool
    {
        $accounts = self::getAllAccounts();
        foreach ($accounts as $account) {
            if (strcasecmp($account['company_code'], $companyCode) === 0) {
                return true;
            }
        }
        return false;
    }

    /**
     * Check if email exists in verified accounts
     */
    public static function emailExists(string $email): bool
    {
        $accounts = self::getAllAccounts();
        foreach ($accounts as $account) {
            if (strcasecmp($account['email'], $email) === 0) {
                return true;
            }
        }
        return false;
    }

    /**
     * Save accounts to storage file
     */
    private static function saveAccounts(array $accounts): bool
    {
        $json = json_encode($accounts, JSON_PRETTY_PRINT);
        return file_put_contents(self::getStoragePath(), $json) !== false;
    }

    /**
     * Clear all accounts (use with caution)
     */
    public static function clearAll(): bool
    {
        return self::saveAccounts([]);
    }

    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        // This seeder doesn't seed the database directly.
        // It manages a JSON file for storing verified company account requests.
        // Use the static methods to interact with the data.
        
        self::ensureStorageExists();
        
        // You can add default/sample data here if needed
        // Example:
        // self::addAccount([
        //     'company_name' => 'Sample Company',
        //     'company_code' => 'SAMPLE-001',
        //     'email' => 'sample@example.com',
        //     'industry' => 'Information Technology',
        //     'address' => '123 Sample St, Sample City',
        //     'contact_person' => 'John Doe',
        //     'contact_position' => 'HR Manager',
        //     'contact_phone' => '09123456789',
        //     'total_slots' => 5,
        //     'description' => 'Sample company for testing',
        //     'verification_status' => 'verified',
        // ]);
    }
}
