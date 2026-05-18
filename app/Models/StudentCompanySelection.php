<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class StudentCompanySelection extends Model
{
    use HasFactory;

    protected $fillable = [
        'student_id',
        'company_id',
        'preference_order',
        'status',
        'student_notes',
        'coordinator_notes',
        'rejection_reason',
        'reviewed_by',
        'submitted_at',
        'reviewed_at',
    ];

    protected $casts = [
        'submitted_at' => 'datetime',
        'reviewed_at' => 'datetime',
    ];

    /**
     * Get the student who made this selection
     */
    public function student()
    {
        return $this->belongsTo(User::class, 'student_id');
    }

    /**
     * Get the selected company
     */
    public function company()
    {
        return $this->belongsTo(Company::class, 'company_id');
    }

    /**
     * Get the coordinator who reviewed this selection
     */
    public function reviewer()
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    /**
     * Scope for pending selections
     */
    public function scopePending($query)
    {
        return $query->where('status', 'pending');
    }

    /**
     * Scope for approved selections
     */
    public function scopeApproved($query)
    {
        return $query->where('status', 'approved');
    }

    /**
     * Scope for rejected selections
     */
    public function scopeRejected($query)
    {
        return $query->where('status', 'rejected');
    }

    /**
     * Scope for selections by student
     */
    public function scopeByStudent($query, $studentId)
    {
        return $query->where('student_id', $studentId);
    }

    /**
     * Scope for selections by company
     */
    public function scopeByCompany($query, $companyId)
    {
        return $query->where('company_id', $companyId);
    }

    /**
     * Check if selection is pending
     */
    public function isPending()
    {
        return $this->status === 'pending';
    }

    /**
     * Check if selection is approved
     */
    public function isApproved()
    {
        return $this->status === 'approved';
    }

    /**
     * Check if selection is rejected
     */
    public function isRejected()
    {
        return $this->status === 'rejected';
    }

    /**
     * Approve the selection
     */
    public function approve($coordinatorId, $notes = null)
    {
        $this->update([
            'status' => 'approved',
            'reviewed_by' => $coordinatorId,
            'coordinator_notes' => $notes,
            'reviewed_at' => now(),
        ]);
    }

    /**
     * Reject the selection
     */
    public function reject($coordinatorId, $reason = null, $notes = null)
    {
        $this->update([
            'status' => 'rejected',
            'reviewed_by' => $coordinatorId,
            'rejection_reason' => $reason,
            'coordinator_notes' => $notes,
            'reviewed_at' => now(),
        ]);
    }
}
