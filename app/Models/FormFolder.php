<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class FormFolder extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'description',
        'coordinator_id',
        'department',
        'is_active'
    ];

    protected $casts = [
        'is_active' => 'boolean'
    ];

    /**
     * Get the files in this folder
     */
    public function files()
    {
        return $this->hasMany(FormFile::class, 'folder_id');
    }

    /**
     * Get the coordinator who created this folder
     */
    public function coordinator()
    {
        return $this->belongsTo(User::class, 'coordinator_id');
    }
}
