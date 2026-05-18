<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class FormFile extends Model
{
    use HasFactory;

    protected $fillable = [
        'folder_id',
        'name',
        'description',
        'filename',
        'original_filename',
        'file_path',
        'mime_type',
        'size',
        'extension',
        'uploaded_by',
        'download_count',
        'is_active'
    ];

    protected $casts = [
        'size' => 'integer',
        'download_count' => 'integer',
        'is_active' => 'boolean'
    ];

    /**
     * Get the folder this file belongs to
     */
    public function folder()
    {
        return $this->belongsTo(FormFolder::class, 'folder_id');
    }

    /**
     * Get the user who uploaded this file
     */
    public function uploader()
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    /**
     * Get formatted size attribute
     */
    public function getFormattedSizeAttribute()
    {
        $bytes = $this->size;
        if ($bytes === 0) return '0 Bytes';
        $k = 1024;
        $sizes = ['Bytes', 'KB', 'MB', 'GB'];
        $i = floor(log($bytes) / log($k));
        return round($bytes / pow($k, $i), 1) . ' ' . $sizes[$i];
    }
}
