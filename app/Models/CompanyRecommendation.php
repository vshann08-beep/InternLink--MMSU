<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class CompanyRecommendation extends Model
{
    use HasFactory;

    protected $fillable = [
        'coordinator_id',
        'student_id',
        'company_id',
        'position',
        'message',
        'status',
        'rejection_reason',
        'responded_at',
    ];

    protected $casts = [
        'responded_at' => 'datetime',
    ];

    /**
     * Get the coordinator who made the recommendation
     */
    public function coordinator()
    {
        return $this->belongsTo(User::class, 'coordinator_id');
    }

    /**
     * Get the student who received the recommendation
     */
    public function student()
    {
        return $this->belongsTo(User::class, 'student_id', 'student_id');
    }

    /**
     * Get the recommended company
     */
    public function company()
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * Scope to get pending recommendations
     */
    public function scopePending($query)
    {
        return $query->where('status', 'pending');
    }

    /**
     * Scope to get recommendations for a specific student
     */
    public function scopeForStudent($query, $studentId)
    {
        return $query->where('student_id', $studentId);
    }

    /**
     * Scope to get recommendations from a specific coordinator
     */
    public function scopeFromCoordinator($query, $coordinatorId)
    {
        return $query->where('coordinator_id', $coordinatorId);
    }

    /**
     * Accept the recommendation
     */
    public function accept()
    {
        $this->update([
            'status' => 'accepted',
            'responded_at' => now(),
        ]);

        // Create notification for coordinator
        Notification::create([
            'student_id' => $this->coordinator_id,
            'title' => 'Recommendation Accepted',
            'message' => "Student has accepted your company recommendation for {$this->company->name}.",
            'type' => 'recommendation_accepted',
            'notifiable_type' => self::class,
            'notifiable_id' => $this->id,
        ]);
    }

    /**
     * Reject the recommendation
     */
    public function reject($reason = null)
    {
        $this->update([
            'status' => 'rejected',
            'rejection_reason' => $reason,
            'responded_at' => now(),
        ]);

        // Create notification for coordinator
        Notification::create([
            'student_id' => $this->coordinator_id,
            'title' => 'Recommendation Rejected',
            'message' => "Student has rejected your company recommendation for {$this->company->name}." . ($reason ? " Reason: {$reason}" : ""),
            'type' => 'recommendation_rejected',
            'notifiable_type' => self::class,
            'notifiable_id' => $this->id,
        ]);
    }

    /**
     * Get formatted status badge
     */
    public function getStatusBadgeAttribute()
    {
        return match($this->status) {
            'pending' => '<span class="badge badge-warning">Pending</span>',
            'accepted' => '<span class="badge badge-success">Accepted</span>',
            'rejected' => '<span class="badge badge-danger">Rejected</span>',
            default => '<span class="badge badge-secondary">Unknown</span>',
        };
    }

    /**
     * Get formatted date
     */
    public function getFormattedDateAttribute()
    {
        return $this->created_at?->format('M d, Y');
    }

    /**
     * Get formatted response date
     */
    public function getFormattedResponseDateAttribute()
    {
        return $this->responded_at?->format('M d, Y g:i A');
    }
}
