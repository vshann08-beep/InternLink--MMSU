<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

class Certificate extends Model
{
    use HasFactory;

    protected $fillable = [
        'hti_id',
        'student_id',
        'title',
        'description',
        'file_path',
        'file_name',
        'file_type',
        'file_size',
        'certificate_type',
        'issued_at',
        'expires_at',
        'is_downloadable',
        'is_viewable',
        'student_viewed_at',
        'student_downloaded_at',
    ];

    protected $casts = [
        'issued_at' => 'datetime',
        'expires_at' => 'datetime',
        'student_viewed_at' => 'datetime',
        'student_downloaded_at' => 'datetime',
        'is_downloadable' => 'boolean',
        'is_viewable' => 'boolean',
        'file_size' => 'integer',
    ];

    protected $appends = ['file_url', 'formatted_size', 'status_badge'];

    /**
     * Get the HTI/Company that issued this certificate
     */
    public function hti(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'hti_id');
    }

    /**
     * Get the student who received this certificate
     */
    public function student(): BelongsTo
    {
        return $this->belongsTo(User::class, 'student_id');
    }

    /**
     * Get the file URL attribute
     */
    public function getFileUrlAttribute(): string
    {
        return Storage::url($this->file_path);
    }

    /**
     * Get formatted file size
     */
    public function getFormattedSizeAttribute(): string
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
     * Get status badge attribute
     */
    public function getStatusBadgeAttribute(): array
    {
        if ($this->expires_at && $this->expires_at->isPast()) {
            return ['label' => 'Expired', 'class' => 'expired'];
        }

        if ($this->student_downloaded_at) {
            return ['label' => 'Downloaded', 'class' => 'downloaded'];
        }

        if ($this->student_viewed_at) {
            return ['label' => 'Viewed', 'class' => 'viewed'];
        }

        return ['label' => 'New', 'class' => 'new'];
    }

    /**
     * Scope for active certificates
     */
    public function scopeActive($query)
    {
        return $query->where(function ($q) {
            $q->whereNull('expires_at')
              ->orWhere('expires_at', '>', now());
        });
    }

    /**
     * Scope for certificates by type
     */
    public function scopeOfType($query, string $type)
    {
        return $query->where('certificate_type', $type);
    }

    /**
     * Mark as viewed by student
     */
    public function markAsViewed(): void
    {
        if (!$this->student_viewed_at) {
            $this->update(['student_viewed_at' => now()]);
        }
    }

    /**
     * Mark as downloaded by student
     */
    public function markAsDownloaded(): void
    {
        $this->update(['student_downloaded_at' => now()]);
    }

    /**
     * Get certificate type options
     */
    public static function getTypeOptions(): array
    {
        return [
            'completion' => 'Completion Certificate',
            'appreciation' => 'Appreciation Certificate',
            'excellence' => 'Certificate of Excellence',
            'other' => 'Other',
        ];
    }

    /**
     * Get file icon based on type
     */
    public function getFileIcon(): string
    {
        return match ($this->file_type) {
            'application/pdf' => 'fa-file-pdf',
            'image/jpeg', 'image/png', 'image/jpg' => 'fa-file-image',
            'application/msword', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'fa-file-word',
            default => 'fa-file',
        };
    }

    /**
     * Get certificate type label
     */
    public function getTypeLabel(): string
    {
        return self::getTypeOptions()[$this->certificate_type] ?? 'Other';
    }
}
