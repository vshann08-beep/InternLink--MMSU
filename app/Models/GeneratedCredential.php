<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class GeneratedCredential extends Model
{
    use HasFactory;

    protected $table = 'generated_credentials';

    protected $fillable = [
        'credential_id',
        'role',
        'password',
        'name',
        'email',
        'department',
        'additional_info',
        'skills',
        'is_assigned',
        'assigned_at',
        'assigned_to_user_id',
        'assigned_by_admin_id',
        'is_active',
        'expires_at',
    ];

    protected $casts = [
        'is_assigned' => 'boolean',
        'is_active' => 'boolean',
        'assigned_at' => 'datetime',
        'expires_at' => 'datetime',
        'additional_info' => 'array',
    ];

    /**
     * Scope for active credentials
     */
    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    /**
     * Scope for assigned credentials
     */
    public function scopeAssigned($query)
    {
        return $query->where('is_assigned', true);
    }

    /**
     * Scope for unassigned credentials
     */
    public function scopeUnassigned($query)
    {
        return $query->where('is_assigned', false);
    }

    /**
     * Scope by role
     */
    public function scopeByRole($query, $role)
    {
        return $query->where('role', $role);
    }

    /**
     * Get role display name
     */
    public function getRoleDisplayAttribute(): string
    {
        return match($this->role) {
            'student' => 'Student',
            'coordinator' => 'Coordinator',
            'hti' => 'HTI Company',
            'admin' => 'Administrator',
            'attendance_officer' => 'Attendance Officer',
            default => ucfirst($this->role),
        };
    }

    /**
     * Get status badge color
     */
    public function getStatusColorAttribute(): string
    {
        if (!$this->is_active) {
            return 'gray';
        }
        if ($this->is_assigned) {
            return 'green';
        }
        return 'blue';
    }

    /**
     * Get status text
     */
    public function getStatusTextAttribute(): string
    {
        if (!$this->is_active) {
            return 'Inactive';
        }
        if ($this->is_assigned) {
            return 'Assigned';
        }
        return 'Available';
    }

    /**
     * Assign credential to a user
     */
    public function assignTo(string $userId, string $adminId): bool
    {
        $this->update([
            'is_assigned' => true,
            'assigned_at' => now(),
            'assigned_to_user_id' => $userId,
            'assigned_by_admin_id' => $adminId,
        ]);

        return true;
    }

    /**
     * Revoke credential assignment
     */
    public function revoke(): bool
    {
        $this->update([
            'is_assigned' => false,
            'assigned_at' => null,
            'assigned_to_user_id' => null,
            'assigned_by_admin_id' => null,
        ]);

        return true;
    }

    /**
     * Generate unique credential ID for a role
     */
    public static function generateCredentialId(string $role): string
    {
        $prefix = match($role) {
            'student' => '11',
            'coordinator' => '33',
            'hti' => '22',
            'admin' => '99',
            'attendance_officer' => '55',
            default => '00',
        };

        // Find the next available number
        $lastCredential = self::where('role', $role)
            ->where('credential_id', 'like', "$prefix-%")
            ->orderBy('credential_id', 'desc')
            ->first();

        $nextNumber = 1;
        if ($lastCredential) {
            $parts = explode('-', $lastCredential->credential_id);
            if (count($parts) >= 2) {
                $nextNumber = intval($parts[1]) + 1;
            }
        }

        return sprintf("%s-%04d", $prefix, $nextNumber);
    }

    /**
     * Generate password (same as credential_id by default)
     */
    public static function generatePassword(string $credentialId): string
    {
        return $credentialId;
    }

    /**
     * Create credentials in bulk for a role
     */
    public static function createBulk(string $role, int $count, array $additionalInfo = []): array
    {
        $credentials = [];
        
        for ($i = 0; $i < $count; $i++) {
            $credentialId = self::generateCredentialId($role);
            $password = self::generatePassword($credentialId);

            $credential = self::create([
                'credential_id' => $credentialId,
                'role' => $role,
                'password' => bcrypt($password),
                'additional_info' => $additionalInfo,
                'is_active' => true,
                'is_assigned' => false,
            ]);

            $credentials[] = [
                'id' => $credential->id,
                'credential_id' => $credentialId,
                'password' => $password, // Return plain password for initial display
                'role' => $role,
            ];
        }

        return $credentials;
    }
}
