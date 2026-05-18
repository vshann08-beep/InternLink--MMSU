<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class StudentDocFolder extends Model
{
    protected $fillable = [
        'user_id',
        'name',
        'description',
        'color',
    ];

    protected $casts = [
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function files(): HasMany
    {
        return $this->hasMany(StudentDocFile::class, 'folder_id');
    }

    public function getFileCountAttribute(): int
    {
        return $this->files()->count();
    }

    public function getTotalSizeAttribute(): int
    {
        return $this->files()->sum('size');
    }
}
