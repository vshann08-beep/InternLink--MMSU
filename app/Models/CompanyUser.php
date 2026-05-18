<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class CompanyUser extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable;

    protected $fillable = [
        'company_id',
        'username',
        'email',
        'password',
        'first_name',
        'last_name',
        'position',
        'department',
        'phone',
        'role',
        'is_active',
        'can_review_applications',
        'can_hire',
        'last_login_at',
        'last_login_ip',
        'email_verified_at',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected $casts = [
        'email_verified_at' => 'datetime',
        'last_login_at' => 'datetime',
        'is_active' => 'boolean',
        'can_review_applications' => 'boolean',
        'can_hire' => 'boolean',
    ];

    /**
     * Get the company this user belongs to
     */
    public function company()
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * Get applications reviewed by this user
     */
    public function reviewedApplications()
    {
        return $this->hasMany(CompanyApplication::class, 'reviewed_by');
    }

    /**
     * Get full name attribute
     */
    public function getFullNameAttribute()
    {
        return "{$this->first_name} {$this->last_name}";
    }

    /**
     * Get display name with role
     */
    public function getDisplayNameWithRoleAttribute()
    {
        return "{$this->full_name} ({$this->role})";
    }

    /**
     * Check if user can review applications
     */
    public function canReviewApplications()
    {
        return $this->can_review_applications && $this->is_active;
    }

    /**
     * Check if user can hire
     */
    public function canHire()
    {
        return $this->can_hire && $this->is_active;
    }

    /**
     * Check if user is admin
     */
    public function isAdmin()
    {
        return $this->role === 'admin' && $this->is_active;
    }

    /**
     * Scope for active users
     */
    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    /**
     * Scope by role
     */
    public function scopeByRole($query, $role)
    {
        return $query->where('role', $role);
    }

    /**
     * Scope by company
     */
    public function scopeByCompany($query, $companyId)
    {
        return $query->where('company_id', $companyId);
    }

    /**
     * Get role badge color
     */
    public function getRoleBadgeColorAttribute()
    {
        return match($this->role) {
            'admin' => 'red',
            'hr_manager' => 'blue',
            'supervisor' => 'green',
            'viewer' => 'gray',
            default => 'gray',
        };
    }

    /**
     * Update last login information
     */
    public function updateLastLogin($ipAddress = null)
    {
        $this->update([
            'last_login_at' => now(),
            'last_login_ip' => $ipAddress,
        ]);
    }
}
