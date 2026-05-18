<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class Company extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable;

    protected $fillable = [
        'company_code',
        'name',
        'email',
        'password',
        'phone',
        'address',
        'website',
        'description',
        'industry',
        'company_size',
        'total_slots',
        'filled_slots',
        'available_slots',
        'is_full',
        'contact_person',
        'contact_position',
        'contact_email',
        'contact_phone',
        'is_active',
        'is_verified',
        'email_verified_at',
        'metadata',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected $casts = [
        'email_verified_at' => 'datetime',
        'is_active' => 'boolean',
        'is_verified' => 'boolean',
        'is_full' => 'boolean',
        'total_slots' => 'integer',
        'filled_slots' => 'integer',
        'available_slots' => 'integer',
        'metadata' => 'array',
    ];

    /**
     * Get company users (staff members)
     */
    public function users()
    {
        return $this->hasMany(CompanyUser::class);
    }

    /**
     * Get all applications to this company
     */
    public function applications()
    {
        return $this->hasMany(CompanyApplication::class);
    }

    /**
     * Get pending applications
     */
    public function pendingApplications()
    {
        return $this->applications()->where('status', 'pending');
    }

    /**
     * Get accepted applications
     */
    public function acceptedApplications()
    {
        return $this->applications()->where('status', 'accepted');
    }

    /**
     * Get rejected applications
     */
    public function rejectedApplications()
    {
        return $this->applications()->where('status', 'rejected');
    }

    /**
     * Get total applicants count
     */
    public function getTotalApplicantsAttribute()
    {
        return $this->applications()->count();
    }

    /**
     * Get pending applicants count
     */
    public function getPendingApplicantsAttribute()
    {
        return $this->pendingApplications()->count();
    }

    /**
     * Scope for active companies
     */
    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    /**
     * Scope for verified companies
     */
    public function scopeVerified($query)
    {
        return $query->where('is_verified', true);
    }

    /**
     * Scope by industry
     */
    public function scopeByIndustry($query, $industry)
    {
        return $query->where('industry', $industry);
    }

    /**
     * Get full address attribute
     */
    public function getFullAddressAttribute()
    {
        return $this->address ?? 'No address provided';
    }

    /**
     * Get display name for dropdowns
     */
    public function getDisplayNameAttribute()
    {
        return "{$this->name} ({$this->company_code})";
    }
}
