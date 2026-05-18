<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class CompanyApplication extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'company_id',
        'position_applied',
        'cover_letter',
        'resume_path',
        'status',
        'company_notes',
        'rejection_reason',
        'applied_at',
        'reviewed_at',
        'interview_date',
        'decision_date',
        'reviewed_by',
    ];

    protected $casts = [
        'applied_at' => 'datetime',
        'reviewed_at' => 'datetime',
        'interview_date' => 'datetime',
        'decision_date' => 'datetime',
    ];

    /**
     * Get the user (OJT/Intern) who applied
     */
    public function user()
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Get the company that received the application
     */
    public function company()
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * Get the company user who reviewed the application
     */
    public function reviewer()
    {
        return $this->belongsTo(CompanyUser::class, 'reviewed_by');
    }

    /**
     * Scope for pending applications
     */
    public function scopePending($query)
    {
        return $query->where('status', 'pending');
    }

    /**
     * Scope for reviewing applications
     */
    public function scopeReviewing($query)
    {
        return $query->where('status', 'reviewing');
    }

    /**
     * Scope for interview scheduled
     */
    public function scopeInterviewScheduled($query)
    {
        return $query->where('status', 'interview_scheduled');
    }

    /**
     * Scope for accepted applications
     */
    public function scopeAccepted($query)
    {
        return $query->where('status', 'accepted');
    }

    /**
     * Scope for rejected applications
     */
    public function scopeRejected($query)
    {
        return $query->where('status', 'rejected');
    }

    /**
     * Scope for withdrawn applications
     */
    public function scopeWithdrawn($query)
    {
        return $query->where('status', 'withdrawn');
    }

    /**
     * Scope applications by user
     */
    public function scopeForUser($query, $userId)
    {
        return $query->where('user_id', $userId);
    }

    /**
     * Scope applications by company
     */
    public function scopeForCompany($query, $companyId)
    {
        return $query->where('company_id', $companyId);
    }

    /**
     * Get status badge color
     */
    public function getStatusBadgeColorAttribute()
    {
        return match($this->status) {
            'pending' => 'yellow',
            'reviewing' => 'blue',
            'interview_scheduled' => 'purple',
            'accepted' => 'green',
            'rejected' => 'red',
            'withdrawn' => 'gray',
            default => 'gray',
        };
    }

    /**
     * Get status display name
     */
    public function getStatusDisplayNameAttribute()
    {
        return match($this->status) {
            'pending' => 'Pending Review',
            'reviewing' => 'Under Review',
            'interview_scheduled' => 'Interview Scheduled',
            'accepted' => 'Accepted',
            'rejected' => 'Rejected',
            'withdrawn' => 'Withdrawn',
            default => ucfirst($this->status),
        };
    }

    /**
     * Check if application can be withdrawn
     */
    public function canBeWithdrawn()
    {
        return in_array($this->status, ['pending', 'reviewing']);
    }

    /**
     * Check if application can be edited
     */
    public function canBeEdited()
    {
        return $this->status === 'pending';
    }

    /**
     * Accept the application
     */
    public function accept($reviewerId = null, $notes = null)
    {
        $this->update([
            'status' => 'accepted',
            'reviewed_by' => $reviewerId,
            'company_notes' => $notes,
            'decision_date' => now(),
        ]);

        $this->createNotification('accepted');
    }

    /**
     * Reject the application
     */
    public function reject($reviewerId = null, $reason = null)
    {
        $this->update([
            'status' => 'rejected',
            'reviewed_by' => $reviewerId,
            'rejection_reason' => $reason,
            'decision_date' => now(),
        ]);

        $this->createNotification('rejected');
    }

    /**
     * Schedule interview
     */
    public function scheduleInterview($reviewerId, $interviewDate, $notes = null)
    {
        $this->update([
            'status' => 'interview_scheduled',
            'reviewed_by' => $reviewerId,
            'interview_date' => $interviewDate,
            'company_notes' => $notes,
        ]);

        $this->createNotification('interview_scheduled');
    }

    /**
     * Start reviewing
     */
    public function startReview($reviewerId)
    {
        $this->update([
            'status' => 'reviewing',
            'reviewed_by' => $reviewerId,
            'reviewed_at' => now(),
        ]);
    }

    /**
     * Withdraw application
     */
    public function withdraw()
    {
        $this->update([
            'status' => 'withdrawn',
            'decision_date' => now(),
        ]);
    }

    /**
     * Create notification for user
     */
    protected function createNotification($type)
    {
        $messages = [
            'accepted' => "Congratulations! Your application for {$this->position_applied} at {$this->company->name} has been accepted.",
            'rejected' => "Your application for {$this->position_applied} at {$this->company->name} has been rejected.",
            'interview_scheduled' => "You have been invited for an interview at {$this->company->name} for {$this->position_applied} position.",
        ];

        if (isset($messages[$type])) {
            Notification::create([
                'student_id' => $this->user->student_id ?? $this->user_id,
                'title' => match($type) {
                    'accepted' => 'Application Accepted!',
                    'rejected' => 'Application Update',
                    'interview_scheduled' => 'Interview Scheduled',
                    default => 'Application Update',
                },
                'message' => $messages[$type],
                'type' => "company_application_{$type}",
                'notifiable_type' => self::class,
                'notifiable_id' => $this->id,
            ]);
        }
    }

    /**
     * Get days since applied
     */
    public function getDaysSinceAppliedAttribute()
    {
        return $this->applied_at->diffInDays(now());
    }

    /**
     * Get formatted applied date
     */
    public function getFormattedAppliedDateAttribute()
    {
        return $this->applied_at->format('F d, Y');
    }
}
