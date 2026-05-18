<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PendingCredential extends Model
{
    use HasFactory;

    protected $table = 'pending_credentials';

    protected $fillable = [
        'credential_id',
        'role',
        'password',
        'name',
        'email',
        'department',
        'gender',
        'year_section',
        'course',
        'additional_info',
        'status',
        'submitted_at',
        'verified_at',
        'verified_by',
        'rejection_reason',
        'rejected_at',
        'rejected_by',
    ];

    protected $casts = [
        'additional_info' => 'array',
        'submitted_at' => 'datetime',
        'verified_at' => 'datetime',
        'rejected_at' => 'datetime',
    ];

    /**
     * Get the admin who verified this credential
     */
    public function verifiedByAdmin(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }

    /**
     * Get the admin who rejected this credential
     */
    public function rejectedByAdmin(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rejected_by');
    }

    /**
     * Scope for pending credentials
     */
    public function scopePending($query)
    {
        return $query->where('status', 'pending');
    }

    /**
     * Scope for verified credentials
     */
    public function scopeVerified($query)
    {
        return $query->where('status', 'verified');
    }

    /**
     * Scope for rejected credentials
     */
    public function scopeRejected($query)
    {
        return $query->where('status', 'rejected');
    }

    /**
     * Scope by role
     */
    public function scopeByRole($query, $role)
    {
        return $query->where('role', $role);
    }

    /**
     * Scope by department
     */
    public function scopeByDepartment($query, $department)
    {
        return $query->where('department', $department);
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
            default => ucfirst($this->role),
        };
    }

    /**
     * Get status badge color
     */
    public function getStatusColorAttribute(): string
    {
        return match($this->status) {
            'pending' => 'yellow',
            'verified' => 'green',
            'rejected' => 'red',
            default => 'gray',
        };
    }

    /**
     * Get status text with icon
     */
    public function getStatusTextAttribute(): string
    {
        return match($this->status) {
            'pending' => 'Pending Verification',
            'verified' => 'Verified',
            'rejected' => 'Rejected',
            default => 'Unknown',
        };
    }

    /**
     * Mark credential as verified
     */
    public function markAsVerified(int $adminId): bool
    {
        $this->update([
            'status' => 'verified',
            'verified_at' => now(),
            'verified_by' => $adminId,
        ]);

        return true;
    }

    /**
     * Mark credential as rejected
     */
    public function markAsRejected(int $adminId, string $reason): bool
    {
        $this->update([
            'status' => 'rejected',
            'rejected_at' => now(),
            'rejected_by' => $adminId,
            'rejection_reason' => $reason,
        ]);

        return true;
    }

    /**
     * Create a user account from verified credential
     */
    public function createUserAccount(): User
    {
        $userData = [
            'name' => $this->name,
            'email' => $this->email ?? $this->credential_id . '@internlink.local',
            'password' => $this->password, // Already hashed
            'role' => $this->role,
            'verification_status' => 'verified',
            'verified_at' => now(),
            'verified_by' => $this->verified_by,
            'department' => $this->department,
            'gender' => $this->gender,
        ];

        // Add role-specific fields
        if ($this->role === 'student') {
            $userData['student_id'] = $this->credential_id;
            $userData['year_section'] = $this->year_section;
        } elseif ($this->role === 'coordinator') {
            $userData['employee_id'] = $this->credential_id;
        }

        return User::create($userData);
    }

    /**
     * Check if credential is pending
     */
    public function isPending(): bool
    {
        return $this->status === 'pending';
    }

    /**
     * Check if credential is verified
     */
    public function isVerified(): bool
    {
        return $this->status === 'verified';
    }

    /**
     * Check if credential is rejected
     */
    public function isRejected(): bool
    {
        return $this->status === 'rejected';
    }

    /**
     * Get credentials statistics by status
     */
    public static function getStatistics(): array
    {
        return [
            'pending' => self::pending()->count(),
            'verified' => self::verified()->count(),
            'rejected' => self::rejected()->count(),
            'total' => self::count(),
        ];
    }

    /**
     * Get credentials by department statistics
     */
    public static function getDepartmentStatistics(): array
    {
        return self::select('department')
            ->selectRaw('COUNT(*) as total')
            ->selectRaw('SUM(CASE WHEN status = "pending" THEN 1 ELSE 0 END) as pending')
            ->selectRaw('SUM(CASE WHEN status = "verified" THEN 1 ELSE 0 END) as verified')
            ->selectRaw('SUM(CASE WHEN status = "rejected" THEN 1 ELSE 0 END) as rejected')
            ->groupBy('department')
            ->get()
            ->toArray();
    }
}
