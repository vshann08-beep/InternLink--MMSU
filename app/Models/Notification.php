<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Notification extends Model
{
    use HasFactory;

    protected $fillable = [
        'student_id',
        'title',
        'message',
        'type',
        'is_read',
        'notifiable_type',
        'notifiable_id',
        'data',
    ];

    protected $casts = [
        'is_read' => 'boolean',
        'data' => 'array',
    ];

    /**
     * Get the notifiable model (application, announcement, etc.)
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
     * Scope to get notifications for a specific student
     */
    public function scopeForStudent($query, $studentId)
    {
        return $query->where('student_id', $studentId);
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
            'application_rejected' => 'fas fa-times-circle text-red-500',
            'company_recommendation' => 'fas fa-handshake text-blue-500',
            'recommendation_accepted' => 'fas fa-check-double text-green-500',
            'recommendation_rejected' => 'fas fa-user-times text-orange-500',
            'intern_removed' => 'fas fa-user-slash text-red-600',
            'performance_rated' => 'fas fa-star text-yellow-500',
            'general' => 'fas fa-info-circle text-blue-500',
            default => 'fas fa-bell text-gray-500',
        };
    }
}
