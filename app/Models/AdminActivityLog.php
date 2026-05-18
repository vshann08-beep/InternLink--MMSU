<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class AdminActivityLog extends Model
{
    use HasFactory;

    protected $fillable = [
        'admin_id',
        'action',
        'entity_type',
        'entity_id',
        'details',
        'ip_address',
        'user_agent'
    ];

    protected $casts = [
        'details' => 'array',
        'created_at' => 'datetime',
        'updated_at' => 'datetime'
    ];

    /**
     * Get the admin who performed the action
     */
    public function admin()
    {
        return $this->belongsTo(User::class, 'admin_id');
    }

    /**
     * Get action display name
     */
    public function getActionDisplayAttribute()
    {
        return match($this->action) {
            'create_coordinator' => 'Created Coordinator',
            'update_coordinator' => 'Updated Coordinator',
            'delete_coordinator' => 'Deleted Coordinator',
            'create_company' => 'Created Company',
            'update_company' => 'Updated Company',
            'delete_company' => 'Deleted Company',
            'create_student' => 'Created Student',
            'update_student' => 'Updated Student',
            'delete_student' => 'Deleted Student',
            'login' => 'Admin Login',
            'logout' => 'Admin Logout',
            default => ucfirst(str_replace('_', ' ', $this->action))
        };
    }
}
