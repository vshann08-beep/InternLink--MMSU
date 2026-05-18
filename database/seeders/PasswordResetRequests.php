<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Storage;

class PasswordResetRequests extends Seeder
{
    /**
     * Path to the JSON storage file
     */
    private static string $storagePath = 'app/password_reset_requests.json';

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
     * Get all password reset requests
     */
    public static function getAllRequests(): array
    {
        self::ensureStorageExists();
        $content = file_get_contents(self::getStoragePath());
        return json_decode($content, true) ?: [];
    }

    /**
     * Get requests by status (pending, verified, completed, rejected)
     */
    public static function getRequestsByStatus(string $status): array
    {
        $requests = self::getAllRequests();
        return array_filter($requests, function ($request) use ($status) {
            return ($request['status'] ?? 'pending') === $status;
        });
    }

    /**
     * Get a single request by ID
     */
    public static function getRequestById(string $id): ?array
    {
        $requests = self::getAllRequests();
        foreach ($requests as $request) {
            if ($request['id'] === $id) {
                return $request;
            }
        }
        return null;
    }

    /**
     * Get request by token
     */
    public static function getRequestByToken(string $token): ?array
    {
        $requests = self::getAllRequests();
        foreach ($requests as $request) {
            if (($request['reset_token'] ?? '') === $token) {
                return $request;
            }
        }
        return null;
    }

    /**
     * Check if user has pending request
     */
    public static function hasPendingRequest(string $email, string $role): bool
    {
        $requests = self::getAllRequests();
        foreach ($requests as $request) {
            if ($request['email'] === $email && 
                $request['role'] === $role && 
                ($request['status'] ?? 'pending') === 'pending') {
                return true;
            }
        }
        return false;
    }

    /**
     * Add a new password reset request
     */
    public static function addRequest(array $data): array
    {
        self::ensureStorageExists();
        
        $requests = self::getAllRequests();
        
        // Generate unique ID and token
        $id = 'PWR-' . strtoupper(uniqid());
        $token = bin2hex(random_bytes(32));
        
        $request = [
            'id' => $id,
            'email' => $data['email'] ?? '',
            'role' => $data['role'] ?? '',
            'user_id' => $data['user_id'] ?? null,
            'username' => $data['username'] ?? '',
            'full_name' => $data['full_name'] ?? '',
            'reset_token' => $token,
            'status' => 'pending',
            'reason' => $data['reason'] ?? 'Forgot password',
            'created_at' => now()->toIso8601String(),
            'verified_at' => null,
            'verified_by' => null,
            'completed_at' => null,
            'rejection_reason' => null,
            'ip_address' => $data['ip_address'] ?? null,
            'user_agent' => $data['user_agent'] ?? null,
        ];
        
        $requests[] = $request;
        
        if (self::saveRequests($requests)) {
            return $request;
        }
        
        return [];
    }

    /**
     * Update request status
     */
    public static function updateStatus(string $id, string $status, ?string $adminId = null, ?string $reason = null): bool
    {
        $requests = self::getAllRequests();
        $found = false;
        
        foreach ($requests as &$request) {
            if ($request['id'] === $id) {
                $request['status'] = $status;
                
                if ($status === 'verified') {
                    $request['verified_at'] = now()->toIso8601String();
                    $request['verified_by'] = $adminId;
                    $request['rejection_reason'] = null;
                } elseif ($status === 'rejected') {
                    $request['rejection_reason'] = $reason;
                } elseif ($status === 'completed') {
                    $request['completed_at'] = now()->toIso8601String();
                }
                
                $found = true;
                break;
            }
        }
        
        if (!$found) {
            return false;
        }
        
        return self::saveRequests($requests);
    }

    /**
     * Mark request as completed (password changed)
     */
    public static function markCompleted(string $token): bool
    {
        $requests = self::getAllRequests();
        $found = false;
        
        foreach ($requests as &$request) {
            if (($request['reset_token'] ?? '') === $token) {
                $request['status'] = 'completed';
                $request['completed_at'] = now()->toIso8601String();
                $found = true;
                break;
            }
        }
        
        if (!$found) {
            return false;
        }
        
        return self::saveRequests($requests);
    }

    /**
     * Delete a request by ID
     */
    public static function deleteRequest(string $id): bool
    {
        $requests = self::getAllRequests();
        $initialCount = count($requests);
        
        $requests = array_filter($requests, function ($request) use ($id) {
            return $request['id'] !== $id;
        });
        
        if (count($requests) === $initialCount) {
            return false;
        }
        
        // Re-index array
        $requests = array_values($requests);
        
        return self::saveRequests($requests);
    }

    /**
     * Get statistics
     */
    public static function getStats(): array
    {
        $requests = self::getAllRequests();
        
        $stats = [
            'total' => count($requests),
            'pending' => 0,
            'verified' => 0,
            'completed' => 0,
            'rejected' => 0,
        ];
        
        foreach ($requests as $request) {
            $status = $request['status'] ?? 'pending';
            if (isset($stats[$status])) {
                $stats[$status]++;
            }
        }
        
        return $stats;
    }

    /**
     * Clean up old completed/rejected requests (older than 30 days)
     */
    public static function cleanupOldRequests(): int
    {
        $requests = self::getAllRequests();
        $cutoffDate = now()->subDays(30);
        $deletedCount = 0;
        
        $requests = array_filter($requests, function ($request) use ($cutoffDate, &$deletedCount) {
            $status = $request['status'] ?? 'pending';
            if (in_array($status, ['completed', 'rejected'])) {
                $date = isset($request['completed_at']) ? 
                    \Carbon\Carbon::parse($request['completed_at']) : 
                    (isset($request['verified_at']) ? \Carbon\Carbon::parse($request['verified_at']) : null);
                
                if ($date && $date->lt($cutoffDate)) {
                    $deletedCount++;
                    return false;
                }
            }
            return true;
        });
        
        $requests = array_values($requests);
        self::saveRequests($requests);
        
        return $deletedCount;
    }

    /**
     * Save requests to storage file
     */
    private static function saveRequests(array $requests): bool
    {
        $json = json_encode($requests, JSON_PRETTY_PRINT);
        return file_put_contents(self::getStoragePath(), $json) !== false;
    }

    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        self::ensureStorageExists();
        
        // Cleanup old requests on seed
        $cleaned = self::cleanupOldRequests();
        if ($cleaned > 0) {
            $this->command->info("Cleaned up {$cleaned} old password reset requests.");
        }
    }
}
