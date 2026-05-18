<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Announcement extends Model
{
    use HasFactory;

    protected $fillable = [
        'title',
        'content',
        'link',
        'author_type',
        'author_id',
        'coordinator_id',
        'company_id',
        'author_name',
        'is_active',
        'expires_at',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'expires_at' => 'datetime',
    ];

    /**
     * Get the coordinator that owns this announcement
     */
    public function coordinator()
    {
        return $this->belongsTo(User::class, 'coordinator_id');
    }

    /**
     * Get the company that owns this announcement (for HTI announcements)
     */
    public function company()
    {
        return $this->belongsTo(Company::class, 'company_id');
    }

    /**
     * Scope to get announcements for a specific coordinator's students
     * This returns:
     * - Announcements specifically targeted to this coordinator
     * - Global announcements (where coordinator_id is null)
     */
    public function scopeForCoordinator($query, $coordinatorId)
    {
        return $query->where(function ($q) use ($coordinatorId) {
            $q->where('coordinator_id', $coordinatorId)
              ->orWhereNull('coordinator_id');
        });
    }

    /**
     * Scope to get only coordinator-specific announcements
     */
    public function scopeCoordinatorSpecific($query, $coordinatorId = null)
    {
        if ($coordinatorId) {
            return $query->where('coordinator_id', $coordinatorId);
        }
        return $query->whereNotNull('coordinator_id');
    }

    /**
     * Scope to get only global announcements
     */
    public function scopeGlobal($query)
    {
        return $query->whereNull('coordinator_id');
    }

    /**
     * Scope to get announcements for a specific company's students
     * This returns:
     * - Announcements specifically targeted to this company
     * - Global announcements (where company_id is null and coordinator_id is null)
     * - Coordinator announcements (where coordinator_id is set)
     */
    public function scopeForCompany($query, $companyId)
    {
        return $query->where(function ($q) use ($companyId) {
            $q->where('company_id', $companyId)
              ->orWhereNull('company_id');
        });
    }

    /**
     * Scope to get only company-specific announcements
     */
    public function scopeCompanySpecific($query, $companyId = null)
    {
        if ($companyId) {
            return $query->where('company_id', $companyId);
        }
        return $query->whereNotNull('company_id');
    }

    /**
     * Scope to get only active announcements
     */
    public function scopeActive($query)
    {
        return $query->where('is_active', true)
                    ->where(function ($q) {
                        $q->whereNull('expires_at')
                          ->orWhere('expires_at', '>', now());
                    });
    }

    /**
     * Get formatted date for display
     */
    public function getFormattedDateAttribute()
    {
        return $this->created_at->format('F d, Y');
    }

    /**
     * Get formatted time for display
     */
    public function getFormattedTimeAttribute()
    {
        return $this->created_at->format('g:i A');
    }
}
