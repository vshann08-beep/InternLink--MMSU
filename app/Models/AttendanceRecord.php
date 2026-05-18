<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class AttendanceRecord extends Model
{
    use HasFactory;

    protected $fillable = [
        'student_id',
        'student_name',
        'student_email',
        'rfid_tag',
        'type',
        'recorded_at',
        'recorded_by',
        'recorded_by_role',
        'device_id',
        'location',
        'notes',
        'latitude',
        'longitude',
        'company_id',
        'company_name',
        'shift_type',
        'shift_start_time',
        'shift_end_time',
        'required_daily_hours',
        'hours_worked',
        'status_label',
        'status_details',
    ];

    protected $casts = [
        'recorded_at' => 'datetime',
        'latitude' => 'decimal:8',
        'longitude' => 'decimal:8',
        'hours_worked' => 'decimal:2',
        'required_daily_hours' => 'decimal:2',
        'status_details' => 'array',
    ];

    /**
     * Scope to get records by student ID
     */
    public function scopeForStudent($query, $studentId)
    {
        return $query->where('student_id', $studentId);
    }

    /**
     * Scope to get records by date range
     */
    public function scopeBetweenDates($query, $startDate, $endDate)
    {
        return $query->whereBetween('recorded_at', [$startDate, $endDate]);
    }

    /**
     * Scope to get today's records
     */
    public function scopeToday($query)
    {
        return $query->whereDate('recorded_at', today());
    }

    /**
     * Get formatted recorded time
     */
    public function getFormattedTimeAttribute()
    {
        return $this->recorded_at->format('g:i A');
    }

    /**
     * Get formatted recorded date
     */
    public function getFormattedDateAttribute()
    {
        return $this->recorded_at->format('F d, Y');
    }
}
