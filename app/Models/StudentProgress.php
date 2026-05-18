<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class StudentProgress extends Model
{
    use HasFactory;

    protected $table = 'student_progress';

    protected $fillable = [
        'student_id',
        'student_name',
        'student_email',
        'total_hours_worked',
        'hours_required',
        'days_present',
        'days_absent',
        'start_date',
        'end_date',
        'status',
        'completion_percentage',
        'notes',
    ];

    protected $casts = [
        'start_date' => 'date',
        'end_date' => 'date',
        'completion_percentage' => 'decimal:2',
    ];

    /**
     * Calculate completion percentage based on hours
     */
    public function calculateCompletionPercentage()
    {
        if ($this->hours_required > 0) {
            $this->completion_percentage = min(100, ($this->total_hours_worked / $this->hours_required) * 100);
        }
        return $this->completion_percentage;
    }

    /**
     * Get remaining hours
     */
    public function getRemainingHoursAttribute()
    {
        return max(0, $this->hours_required - $this->total_hours_worked);
    }

    /**
     * Scope to get active students
     */
    public function scopeActive($query)
    {
        return $query->where('status', 'active');
    }

    /**
     * Scope to get completed students
     */
    public function scopeCompleted($query)
    {
        return $query->where('status', 'completed');
    }

    /**
     * Get attendance records for this student
     */
    public function attendanceRecords()
    {
        return AttendanceRecord::forStudent($this->student_id)->orderBy('recorded_at', 'desc');
    }

    /**
     * Update progress from attendance records
     */
    public function updateFromAttendance()
    {
        $records = AttendanceRecord::forStudent($this->student_id)->get();
        
        $totalHours = 0;
        $daysPresent = [];
        
        // Group records by date to calculate daily hours
        $recordsByDate = $records->groupBy(function ($record) {
            return $record->recorded_at->format('Y-m-d');
        });
        
        foreach ($recordsByDate as $date => $dayRecords) {
            $checkIn = $dayRecords->firstWhere('type', 'check_in');
            $checkOut = $dayRecords->firstWhere('type', 'check_out');
            
            if ($checkIn && $checkOut) {
                // Calculate hours precisely using minutes to capture fractional hours
                $minutes = $checkIn->recorded_at->diffInMinutes($checkOut->recorded_at);
                $hours = round($minutes / 60, 2);
                $totalHours += $hours;
                $daysPresent[] = $date;
            }
        }
        
        $this->total_hours_worked = $totalHours;
        $this->days_present = count($daysPresent);
        $this->calculateCompletionPercentage();
        $this->save();
        
        return [
            'total_hours' => $totalHours,
            'days_present' => count($daysPresent),
            'completion_percentage' => $this->completion_percentage,
        ];
    }
}
