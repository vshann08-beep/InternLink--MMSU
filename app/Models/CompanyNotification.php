<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class CompanyNotification extends Model
{
    use HasFactory;

    protected $fillable = [
        'company_id',
        'title',
        'message',
        'type',
        'is_read',
        'notifiable_type',
        'notifiable_id',
        'metadata',
    ];

    protected $casts = [
        'is_read' => 'boolean',
        'metadata' => 'array',
    ];

    /**
     * Get the company this notification belongs to
     */
    public function company()
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * Get the notifiable model (application, etc.)
     */
    public function notifiable()
    {
        return $this->morphTo();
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
     * Scope to get notifications for a specific company
     */
    public function scopeForCompany($query, $companyId)
    {
        return $query->where('company_id', $companyId);
    }

    /**
     * Scope to get unread notifications
     */
    public function scopeUnread($query)
    {
        return $query->where('is_read', false);
    }

    /**
     * Scope to get notifications by type
     */
    public function scopeByType($query, $type)
    {
        return $query->where('type', $type);
    }

    /**
     * Mark notification as read
     */
    public function markAsRead()
    {
        $this->update(['is_read' => true]);
    }

    /**
     * Get the icon class based on notification type
     */
    public function getIconClassAttribute()
    {
        return match($this->type) {
            'application_accepted' => 'fas fa-check-circle text-green-500',
            'new_intern' => 'fas fa-user-plus text-blue-500',
            'intern_completed' => 'fas fa-graduation-cap text-purple-500',
            'general' => 'fas fa-info-circle text-blue-500',
            default => 'fas fa-bell text-gray-500',
        };
    }

    /**
     * Get notification title prefix based on type
     */
    public function getTitlePrefixAttribute()
    {
        return match($this->type) {
            'application_accepted' => '🎉 ',
            'new_intern' => '👋 ',
            'intern_completed' => '🎓 ',
            'general' => '📢 ',
            default => '🔔 ',
        };
    }

    /**
     * Create notification for new intern assigned to company
     */
    public static function notifyNewIntern($companyId, $application, $studentName, $position)
    {
        return self::create([
            'company_id' => $companyId,
            'title' => 'New Intern Assigned',
            'message' => "{$studentName} has been assigned to your company for the position of {$position}.",
            'type' => 'new_intern',
            'notifiable_type' => Application::class,
            'notifiable_id' => $application->id,
            'metadata' => [
                'student_name' => $studentName,
                'student_id' => $application->student_id,
                'position' => $position,
                'department' => $application->department ?? 'General',
            ],
        ]);
    }

    /**
     * Create notification for application accepted
     */
    public static function notifyApplicationAccepted($companyId, $application, $studentName)
    {
        return self::create([
            'company_id' => $companyId,
            'title' => 'Internship Application Approved',
            'message' => "{$studentName}'s application for {$application->position} has been approved by the coordinator.",
            'type' => 'application_accepted',
            'notifiable_type' => Application::class,
            'notifiable_id' => $application->id,
            'metadata' => [
                'student_name' => $studentName,
                'student_id' => $application->student_id,
                'position' => $application->position,
                'student_email' => $application->student_email,
            ],
        ]);
    }
}
