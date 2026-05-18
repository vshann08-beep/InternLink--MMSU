<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

class StudentDocFile extends Model
{
    protected $table = 'student_doc_files';

    protected $fillable = [
        'folder_id',
        'user_id',
        'name',
        'original_name',
        'file_path',
        'mime_type',
        'size',
        'description',
        'file_type',
    ];

    protected $casts = [
        'size' => 'integer',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    protected $appends = ['formatted_size', 'url', 'file_exists', 'is_missing'];

    /**
     * Check if the physical file exists
     */
    public function getFileExistsAttribute(): bool
    {
        if (!$this->file_path) {
            return false;
        }
        return \Illuminate\Support\Facades\Storage::disk('public')->exists($this->file_path);
    }

    /**
     * Check if file is missing (orphaned record)
     */
    public function getIsMissingAttribute(): bool
    {
        return !$this->getFileExistsAttribute();
    }

    public function folder(): BelongsTo
    {
        return $this->belongsTo(StudentDocFolder::class, 'folder_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function getFormattedSizeAttribute(): string
    {
        $bytes = $this->size;
        $units = ['B', 'KB', 'MB', 'GB'];
        $unitIndex = 0;

        while ($bytes >= 1024 && $unitIndex < count($units) - 1) {
            $bytes /= 1024;
            $unitIndex++;
        }

        return round($bytes, 2) . ' ' . $units[$unitIndex];
    }

    public function getUrlAttribute(): ?string
    {
        // Return null if file doesn't exist physically
        if ($this->getIsMissingAttribute()) {
            return null;
        }
        // Use relative URL to avoid port/domain issues
        $path = ltrim($this->file_path, '/');
        return '/student-documents/' . $path;
    }

    public function isImage(): bool
    {
        return str_starts_with($this->mime_type, 'image/');
    }

    public function isDocument(): bool
    {
        return in_array($this->mime_type, [
            'application/pdf',
            'application/msword',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'application/vnd.ms-excel',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'text/plain',
        ]);
    }

    public function isVideo(): bool
    {
        return str_starts_with($this->mime_type, 'video/');
    }

    public function getIconClass(): string
    {
        return match($this->file_type) {
            'image' => 'fa-image',
            'document' => 'fa-file-alt',
            'video' => 'fa-video',
            default => 'fa-file',
        };
    }

    public function getPreviewUrl(): ?string
    {
        if ($this->isImage()) {
            return $this->url;
        }
        return null;
    }
}
