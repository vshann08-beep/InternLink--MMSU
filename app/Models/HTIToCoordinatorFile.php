<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class HTIToCoordinatorFile extends Model
{
    use HasFactory;

    protected $table = 'hti_to_coordinator_files';

    protected $fillable = [
        'hti_user_id',
        'coordinator_id',
        'student_id',
        'company_id',
        'file_name',
        'original_name',
        'file_path',
        'file_type',
        'file_size',
        'description',
        'evaluation_type',
        'period_start',
        'period_end',
        'status',
        'is_read',
        'read_at',
    ];

    protected $casts = [
        'is_read' => 'boolean',
        'read_at' => 'datetime',
        'file_size' => 'integer',
        'period_start' => 'date',
        'period_end' => 'date',
    ];

    /**
     * Get the HTI user who uploaded this file
     */
    public function htiUser()
    {
        return $this->belongsTo(User::class, 'hti_user_id');
    }

    /**
     * Get the coordinator who received this file
     */
    public function coordinator()
    {
        return $this->belongsTo(User::class, 'coordinator_id');
    }

    /**
     * Get the student associated with this file
     */
    public function student()
    {
        return $this->belongsTo(User::class, 'student_id', 'student_id');
    }

    /**
     * Get the company associated with this file
     */
    public function company()
    {
        return $this->belongsTo(Company::class, 'company_id');
    }

    /**
     * Get the file size in human readable format
     */
    public function getReadableSizeAttribute(): string
    {
        $bytes = $this->file_size;
        $units = ['B', 'KB', 'MB', 'GB'];
        $unitIndex = 0;

        while ($bytes >= 1024 && $unitIndex < count($units) - 1) {
            $bytes /= 1024;
            $unitIndex++;
        }

        return round($bytes, 2) . ' ' . $units[$unitIndex];
    }

    /**
     * Get file icon based on type
     */
    public function getFileIconAttribute(): string
    {
        $icons = [
            'pdf' => 'fa-file-pdf',
            'doc' => 'fa-file-word',
            'docx' => 'fa-file-word',
            'xls' => 'fa-file-excel',
            'xlsx' => 'fa-file-excel',
            'ppt' => 'fa-file-powerpoint',
            'pptx' => 'fa-file-powerpoint',
            'jpg' => 'fa-file-image',
            'jpeg' => 'fa-file-image',
            'png' => 'fa-file-image',
            'gif' => 'fa-file-image',
            'zip' => 'fa-file-archive',
            'rar' => 'fa-file-archive',
            'txt' => 'fa-file-alt',
        ];

        return $icons[$this->file_type] ?? 'fa-file';
    }

    /**
     * Get evaluation type display name
     */
    public function getEvaluationTypeDisplayAttribute(): string
    {
        return match($this->evaluation_type) {
            'monthly' => 'Monthly Evaluation',
            'final' => 'Final Evaluation',
            'milestone' => 'Milestone Review',
            'ad_hoc' => 'Ad-hoc Assessment',
            default => 'Evaluation Document',
        };
    }

    /**
     * Scope for active files
     */
    public function scopeActive($query)
    {
        return $query->where('status', 'active');
    }

    /**
     * Scope for unread files
     */
    public function scopeUnread($query)
    {
        return $query->where('is_read', false);
    }

    /**
     * Scope for coordinator's files
     */
    public function scopeForCoordinator($query, $coordinatorId)
    {
        return $query->where('coordinator_id', $coordinatorId);
    }

    /**
     * Scope for HTI user's files
     */
    public function scopeForHTI($query, $htiUserId)
    {
        return $query->where('hti_user_id', $htiUserId);
    }

    /**
     * Scope for student's files
     */
    public function scopeForStudent($query, $studentId)
    {
        return $query->where('student_id', $studentId);
    }

    /**
     * Mark file as read
     */
    public function markAsRead(): void
    {
        $this->is_read = true;
        $this->read_at = now();
        $this->save();
    }
}
