<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class CompanyIntern extends Model
{
    use HasFactory;

    protected $fillable = [
        'company_id',
        'student_id',
        'user_id',
        'application_id',
        'approved_by',
        'position',
        'department',
        'notes',
        'start_date',
        'end_date',
        'status',
        'shift_type',
        'working_hours',
        'shift_start_time',
        'shift_end_time',
        'required_daily_hours',
        'approved_at',
        'performance_rating',
        'evaluation_notes',
        'student_email',
        'student_phone',
        'student_name',
        'rfid_tag',
        'rfid_registered_at',
        'credentials_snapshot',
        'metadata',
    ];

    protected $casts = [
        'start_date' => 'date',
        'end_date' => 'date',
        'approved_at' => 'datetime',
        'rfid_registered_at' => 'datetime',
        'performance_rating' => 'decimal:1',
        'credentials_snapshot' => 'array',
        'metadata' => 'array',
        'working_hours' => 'array',
        'required_daily_hours' => 'decimal:1',
        'shift_start_time' => 'datetime:H:i',
        'shift_end_time' => 'datetime:H:i',
    ];

    /**
     * Get the company this intern belongs to
     */
    public function company()
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * Get the user (student) record
     */
    public function user()
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Get the original application
     */
    public function application()
    {
        return $this->belongsTo(Application::class);
    }

    /**
     * Get the coordinator who approved
     */
    public function approver()
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /**
     * Get all documents for this intern
     */
    public function documents()
    {
        return $this->hasMany(StudentDocument::class, 'student_id', 'student_id')
            ->where('application_id', $this->application_id);
    }

    /**
     * Get attendance records for this intern
     */
    public function attendanceRecords()
    {
        return $this->hasMany(AttendanceRecord::class, 'student_id', 'student_id');
    }

    /**
     * Get student progress
     */
    public function progress()
    {
        return $this->hasOne(StudentProgress::class, 'student_id', 'student_id');
    }

    /**
     * Get evaluations for this intern
     */
    public function evaluations()
    {
        return $this->hasMany(InternEvaluation::class, 'company_intern_id');
    }

    /**
     * Scope for active interns
     */
    public function scopeActive($query)
    {
        return $query->where('status', 'active');
    }

    /**
     * Scope for completed internships
     */
    public function scopeCompleted($query)
    {
        return $query->where('status', 'completed');
    }

    /**
     * Scope by company
     */
    public function scopeForCompany($query, $companyId)
    {
        return $query->where('company_id', $companyId);
    }

    /**
     * Scope by student
     */
    public function scopeForStudent($query, $studentId)
    {
        return $query->where('student_id', $studentId);
    }

    /**
     * Check if intern has completed required hours
     */
    public function hasCompletedHours($requiredHours = 486)
    {
        $progress = $this->progress;
        if (!$progress) {
            return false;
        }
        return $progress->total_hours_worked >= $requiredHours;
    }

    /**
     * Get internship duration in days
     */
    public function getDurationDaysAttribute()
    {
        if (!$this->start_date || !$this->end_date) {
            return null;
        }
        return $this->start_date->diffInDays($this->end_date);
    }

    /**
     * Get remaining days
     */
    public function getRemainingDaysAttribute()
    {
        if (!$this->end_date) {
            return null;
        }
        $remaining = now()->diffInDays($this->end_date, false);
        return $remaining > 0 ? $remaining : 0;
    }

    /**
     * Check if RFID is registered
     * Also checks RfidRegistration model for admin-registered RFIDs
     */
    public function getRfidRegisteredAttribute()
    {
        // Check local rfid_tag first
        if (!empty($this->rfid_tag)) {
            return true;
        }

        // Also check RfidRegistration model (admin portal)
        // Try student_id first, then user_id as fallback
        $rfidRegistration = RfidRegistration::where('student_id', $this->student_id)
            ->where('status', '!=', 'inactive')
            ->first();

        if (!$rfidRegistration && $this->user_id) {
            $rfidRegistration = RfidRegistration::where('user_id', $this->user_id)
                ->where('status', '!=', 'inactive')
                ->first();
        }

        return !empty($rfidRegistration);
    }

    /**
     * Get RFID tag from either local record or RfidRegistration
     */
    public function getEffectiveRfidTagAttribute()
    {
        // Return local rfid_tag if exists
        if (!empty($this->rfid_tag)) {
            return $this->rfid_tag;
        }

        // Otherwise check RfidRegistration model
        // Try student_id first, then user_id as fallback
        $rfidRegistration = RfidRegistration::where('student_id', $this->student_id)
            ->where('status', '!=', 'inactive')
            ->first();

        if (!$rfidRegistration && $this->user_id) {
            $rfidRegistration = RfidRegistration::where('user_id', $this->user_id)
                ->where('status', '!=', 'inactive')
                ->first();
        }

        return $rfidRegistration?->rfid_tag;
    }

    /**
     * Get status badge color
     */
    public function getStatusBadgeColorAttribute()
    {
        return match($this->status) {
            'active' => 'green',
            'completed' => 'blue',
            'terminated' => 'red',
            'on_leave' => 'yellow',
            default => 'gray',
        };
    }

    /**
     * Get status display name
     */
    public function getStatusDisplayNameAttribute()
    {
        return match($this->status) {
            'active' => 'Active',
            'completed' => 'Completed',
            'terminated' => 'Terminated',
            'on_leave' => 'On Leave',
            default => ucfirst($this->status),
        };
    }

    /**
     * Mark internship as completed
     */
    public function markCompleted($notes = null)
    {
        $this->update([
            'status' => 'completed',
            'evaluation_notes' => $notes,
        ]);
    }

    /**
     * Register RFID tag
     */
    public function registerRfid($rfidTag)
    {
        $this->update([
            'rfid_tag' => $rfidTag,
            'rfid_registered_at' => now(),
        ]);

        // Also update user record if exists
        if ($this->user) {
            $this->user->update(['rfid_tag' => $rfidTag]);
        }
    }

    /**
     * Get shift display name
     */
    public function getShiftDisplayNameAttribute()
    {
        return match($this->shift_type) {
            'day' => 'Day Shift',
            'night' => 'Night Shift',
            default => 'Day Shift',
        };
    }

    /**
     * Get shift badge color
     */
    public function getShiftBadgeColorAttribute()
    {
        return match($this->shift_type) {
            'day' => 'yellow',
            'night' => 'indigo',
            default => 'gray',
        };
    }

    /**
     * Set working hours with validation
     */
    public function setWorkingHours($startTime, $endTime, $requiredHours = 8, $breakMinutes = 60)
    {
        $this->update([
            'shift_start_time' => $startTime,
            'shift_end_time' => $endTime,
            'required_daily_hours' => $requiredHours,
            'working_hours' => [
                'start_time' => $startTime,
                'end_time' => $endTime,
                'required_hours' => $requiredHours,
                'break_duration' => $breakMinutes,
            ],
        ]);
    }

    /**
     * Calculate if student is undertime based on hours worked
     */
    public function calculateUndertime($hoursWorked)
    {
        $required = $this->required_daily_hours ?? 8.0;
        
        if ($hoursWorked < $required) {
            return [
                'is_undertime' => true,
                'hours_short' => round($required - $hoursWorked, 2),
                'required_hours' => $required,
                'actual_hours' => $hoursWorked,
            ];
        }
        
        return [
            'is_undertime' => false,
            'hours_short' => 0,
            'required_hours' => $required,
            'actual_hours' => $hoursWorked,
        ];
    }

    /**
     * Calculate if student is overtime based on hours worked
     */
    public function calculateOvertime($hoursWorked)
    {
        $required = $this->required_daily_hours ?? 8.0;
        
        if ($hoursWorked > $required) {
            return [
                'is_overtime' => true,
                'hours_excess' => round($hoursWorked - $required, 2),
                'required_hours' => $required,
                'actual_hours' => $hoursWorked,
            ];
        }
        
        return [
            'is_overtime' => false,
            'hours_excess' => 0,
            'required_hours' => $required,
            'actual_hours' => $hoursWorked,
        ];
    }

    /**
     * Get attendance status for a given day
     */
    public function getAttendanceStatus($date)
    {
        $record = $this->attendanceRecords()
            ->whereDate('date', $date)
            ->first();
            
        if (!$record) {
            return ['status' => 'absent', 'hours_worked' => 0];
        }
        
        $hoursWorked = $record->total_hours ?? 0;
        $undertime = $this->calculateUndertime($hoursWorked);
        $overtime = $this->calculateOvertime($hoursWorked);
        
        if ($undertime['is_undertime']) {
            return [
                'status' => 'undertime',
                'hours_worked' => $hoursWorked,
                'hours_short' => $undertime['hours_short'],
                'record' => $record,
            ];
        }
        
        if ($overtime['is_overtime']) {
            return [
                'status' => 'overtime',
                'hours_worked' => $hoursWorked,
                'hours_excess' => $overtime['hours_excess'],
                'record' => $record,
            ];
        }
        
        return [
            'status' => 'complete',
            'hours_worked' => $hoursWorked,
            'record' => $record,
        ];
    }

    /**
     * Scope by shift type
     */
    public function scopeByShift($query, $shiftType)
    {
        return $query->where('shift_type', $shiftType);
    }

    /**
     * Get default working hours configuration
     */
    public static function getDefaultWorkingHours($shiftType = 'day')
    {
        return match($shiftType) {
            'night' => [
                'start_time' => '22:00',
                'end_time' => '06:00',
                'required_hours' => 8.0,
                'break_duration' => 60,
            ],
            default => [
                'start_time' => '08:00',
                'end_time' => '17:00',
                'required_hours' => 8.0,
                'break_duration' => 60,
            ],
        };
    }

    /**
     * Calculate progress percentage
     */
    public function getProgressPercentageAttribute()
    {
        if (!$this->start_date || !$this->end_date) {
            return 0;
        }

        $totalDays = $this->start_date->diffInDays($this->end_date);
        $elapsedDays = $this->start_date->diffInDays(now());

        if ($totalDays <= 0) return 0;

        $percentage = ($elapsedDays / $totalDays) * 100;
        return min(100, max(0, $percentage));
    }
}
