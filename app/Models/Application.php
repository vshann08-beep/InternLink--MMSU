<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Application extends Model
{
    use HasFactory;

    protected $fillable = [
        'student_name',
        'student_id',
        'student_email',
        'company_name',
        'position',
        'status',
        'notes',
        'documents_verified',
        'documents_completed_at',
        'document_status_snapshot',
        'rejected_document_types',
        'rejection_reason_category',
    ];

    protected $casts = [
        'status' => 'string',
        'documents_verified' => 'boolean',
        'documents_completed_at' => 'datetime',
        'document_status_snapshot' => 'array',
        'rejected_document_types' => 'array',
    ];

    /**
     * Get the company associated with this application
     */
    public function company()
    {
        return $this->belongsTo(Company::class, 'company_name', 'name');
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

    /**
     * Scope to get applications by student ID
     */
    public function scopeForStudent($query, $studentId)
    {
        return $query->where('student_id', $studentId);
    }

    /**
     * Scope to get applications by status
     */
    public function scopeByStatus($query, $status)
    {
        return $query->where('status', $status);
    }

    /**
     * Scope to get active pending applications (not cancelled or rejected)
     */
    public function scopeActivePending($query)
    {
        return $query->where('status', 'pending');
    }

    /**
     * Scope to get all applications for a student that count toward the limit
     * (pending or accepted, excluding rejected/terminated/cancelled)
     */
    public function scopeActiveApplications($query, $studentId)
    {
        return $query->where('student_id', $studentId)
                     ->whereIn('status', ['pending', 'accepted']);
    }

    /**
     * Check if student already has an accepted application
     */
    public static function hasAcceptedApplication($studentId)
    {
        return self::where('student_id', $studentId)
                   ->where('status', 'accepted')
                   ->exists();
    }

    /**
     * Get the accepted application for a student
     */
    public static function getAcceptedApplication($studentId)
    {
        return self::where('student_id', $studentId)
                   ->where('status', 'accepted')
                   ->first();
    }

    /**
     * Count active applications for a student
     */
    public static function countActiveApplications($studentId)
    {
        return self::where('student_id', $studentId)
                   ->whereIn('status', ['pending', 'accepted'])
                   ->count();
    }

    /**
     * Boot the model.
     * Note: Notification creation is handled in CoordinatorController to ensure
     * proper control over when and how notifications are sent.
     */
    protected static function boot()
    {
        parent::boot();

        // Notifications are now handled directly in CoordinatorController
        // to ensure proper real-time delivery and avoid duplicates
    }
}
