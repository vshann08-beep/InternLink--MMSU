<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

class StudentDocument extends Model
{
    use HasFactory;

    protected $fillable = [
        'student_id',
        'user_id',
        'application_id',
        'document_type',
        'document_name',
        'description',
        'file_path',
        'original_filename',
        'file_extension',
        'file_size',
        'mime_type',
        'status',
        'verification_notes',
        'verified_by',
        'verified_at',
        'valid_until',
        'uploaded_by_role',
        'metadata',
    ];

    protected $casts = [
        'file_size' => 'integer',
        'verified_at' => 'datetime',
        'valid_until' => 'date',
        'metadata' => 'array',
        'is_expired' => 'boolean',
    ];

    protected $appends = ['file_url'];

    /**
     * Get the file URL attribute
     */
    public function getFileUrlAttribute(): ?string
    {
        if ($this->file_path) {
            $path = $this->file_path;
            // Remove leading /storage/ if present to avoid double storage in URL
            if (str_starts_with($path, '/storage/')) {
                $path = substr($path, 9); // Remove '/storage/' prefix
            } elseif (str_starts_with($path, 'storage/')) {
                $path = substr($path, 8); // Remove 'storage/' prefix
            }

            // Generate the storage URL
            $storageUrl = Storage::disk('public')->url($path);

            // If URL is relative (starts with /), make it absolute with current request host
            if (str_starts_with($storageUrl, '/')) {
                $scheme = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? 'https' : 'http';
                $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
                return $scheme . '://' . $host . $storageUrl;
            }

            // If URL has localhost without port, fix it
            if (str_contains($storageUrl, '://localhost/') && isset($_SERVER['HTTP_HOST'])) {
                $scheme = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? 'https' : 'http';
                return str_replace('://localhost/', '://' . $_SERVER['HTTP_HOST'] . '/', $storageUrl);
            }

            return $storageUrl;
        }
        return null;
    }

    /**
     * Get the student (user) who owns this document
     */
    public function user()
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Get the associated application
     */
    public function application()
    {
        return $this->belongsTo(Application::class);
    }

    /**
     * Get the user who verified this document
     */
    public function verifier()
    {
        return $this->belongsTo(User::class, 'verified_by');
    }

    /**
     * Scope for documents by student
     */
    public function scopeForStudent($query, $studentId)
    {
        return $query->where('student_id', $studentId);
    }

    /**
     * Scope for documents by type
     */
    public function scopeByType($query, $type)
    {
        return $query->where('document_type', $type);
    }

    /**
     * Scope for verified documents
     */
    public function scopeVerified($query)
    {
        return $query->where('status', 'verified');
    }

    /**
     * Scope for pending documents
     */
    public function scopePending($query)
    {
        return $query->where('status', 'pending');
    }

    /**
     * Scope for documents by application
     */
    public function scopeForApplication($query, $applicationId)
    {
        return $query->where('application_id', $applicationId);
    }

    /**
     * Check if document is expired
     */
    public function getIsExpiredAttribute()
    {
        if (!$this->valid_until) {
            return false;
        }
        return now()->isAfter($this->valid_until);
    }

    /**
     * Get formatted file size
     */
    public function getFormattedFileSizeAttribute()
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
     * Get status badge color
     */
    public function getStatusBadgeColorAttribute()
    {
        return match($this->status) {
            'verified' => 'green',
            'pending' => 'yellow',
            'rejected' => 'red',
            'expired' => 'gray',
            default => 'gray',
        };
    }

    /**
     * Get status display name
     */
    public function getStatusDisplayNameAttribute()
    {
        return match($this->status) {
            'verified' => 'Verified',
            'pending' => 'Pending Verification',
            'rejected' => 'Rejected',
            'expired' => 'Expired',
            default => ucfirst($this->status),
        };
    }

    /**
     * Get document icon based on type
     */
    public function getDocumentIconAttribute()
    {
        return match($this->document_type) {
            'resume' => 'document-text',
            'cover_letter' => 'mail',
            'school_id' => 'identification',
            'medical_certificate' => 'heart',
            'recommendation_letter' => 'thumb-up',
            'transcript' => 'academic-cap',
            'contract' => 'document-check',
            'clearance' => 'clipboard-check',
            default => 'document',
        };
    }

    /**
     * Verify the document
     */
    public function verify($verifierId, $notes = null)
    {
        $this->update([
            'status' => 'verified',
            'verified_by' => $verifierId,
            'verified_at' => now(),
            'verification_notes' => $notes,
        ]);
    }

    /**
     * Reject the document
     */
    public function reject($verifierId, $notes = null)
    {
        $this->update([
            'status' => 'rejected',
            'verified_by' => $verifierId,
            'verified_at' => now(),
            'verification_notes' => $notes,
        ]);
    }

    /**
     * Check if document is an image
     */
    public function getIsImageAttribute()
    {
        return str_starts_with($this->mime_type, 'image/');
    }

    /**
     * Check if document is a PDF
     */
    public function getIsPdfAttribute()
    {
        return $this->mime_type === 'application/pdf';
    }
}
