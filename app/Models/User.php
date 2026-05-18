<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable;

    /**
     * User type constants
     */
    const TYPE_STUDENT = 'student';
    const TYPE_OJT = 'ojt';
    const TYPE_INTERN = 'intern';

    /**
     * Role constants
     */
    const ROLE_STUDENT = 'student';
    const ROLE_COORDINATOR = 'coordinator';
    const ROLE_ADMIN = 'admin';
    const ROLE_ATTENDANCE_OFFICER = 'attendance_officer';
    const ROLE_HTI = 'hti';

    /**
     * Status constants for student verification workflow
     */
    const STATUS_PENDING_VERIFICATION = 'pending_verification';
    const STATUS_APPROVED = 'approved';
    const STATUS_REJECTED = 'rejected';

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'student_id',
        'employee_id',
        'rfid_tag',
        'role',
        'user_type',
        'ojt_intern_id',
        'department',
        'course',
        'phone',
        'address',
        'gender',
        'year_section',
        'start_date',
        'end_date',
        'supervisor_name',
        'supervisor_contact',
        'is_active',
        'verification_status',
        'verified_at',
        'verified_by',
        'rejection_reason',
        'field_of_focus',
        'coordinator_id',
        'coordinator_name',
        'enrollment_passkey',
        'section_id',
        'is_enrolled',
        'enrolled_at',
        'academic_year',
        'status',
        'verified_by_user_id',
        'verification_notes',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'email_verified_at' => 'datetime',
        'verified_at' => 'datetime',
        'start_date' => 'date',
        'end_date' => 'date',
        'is_active' => 'boolean',
        'is_enrolled' => 'boolean',
        'enrolled_at' => 'datetime',
        'field_of_focus' => 'array',
    ];

    /**
     * Get the section this user belongs to
     */
    public function section()
    {
        return $this->belongsTo(Section::class, 'section_id');
    }

    /**
     * Get the coordinator for this user (for students)
     */
    public function coordinator()
    {
        return $this->belongsTo(User::class, 'coordinator_id');
    }

    /**
     * Get company applications for this user
     */
    public function companyApplications()
    {
        return $this->hasMany(CompanyApplication::class);
    }

    /**
     * Get pending company applications
     */
    public function pendingCompanyApplications()
    {
        return $this->companyApplications()->where('status', 'pending');
    }

    /**
     * Get accepted company applications
     */
    public function acceptedCompanyApplications()
    {
        return $this->companyApplications()->where('status', 'accepted');
    }

    /**
     * Check if user is Admin
     */
    public function isAdmin()
    {
        return $this->role === self::ROLE_ADMIN;
    }

    /**
     * Check if user is Coordinator
     */
    public function isCoordinator()
    {
        return $this->role === self::ROLE_COORDINATOR;
    }

    /**
     * Check if user is Attendance Officer
     */
    public function isAttendanceOfficer()
    {
        return $this->role === self::ROLE_ATTENDANCE_OFFICER;
    }

    /**
     * Check if user is OJT
     */
    public function isOJT()
    {
        return $this->user_type === self::TYPE_OJT;
    }

    /**
     * Check if user is Intern
     */
    public function isIntern()
    {
        return $this->user_type === self::TYPE_INTERN;
    }

    /**
     * Check if user is Student
     */
    public function isStudent()
    {
        return $this->user_type === self::TYPE_STUDENT;
    }

    /**
     * Check if user is active OJT/Intern
     */
    public function isActiveOjtIntern()
    {
        return in_array($this->user_type, [self::TYPE_OJT, self::TYPE_INTERN]) && $this->is_active;
    }

    /**
     * Check if student account is pending verification
     */
    public function isPendingVerification()
    {
        return $this->status === self::STATUS_PENDING_VERIFICATION;
    }

    /**
     * Check if student account is approved
     */
    public function isApproved()
    {
        return $this->status === self::STATUS_APPROVED;
    }

    /**
     * Check if student account is rejected
     */
    public function isRejected()
    {
        return $this->status === self::STATUS_REJECTED;
    }

    /**
     * Check if user has full access (is approved student)
     */
    public function hasFullAccess()
    {
        if ($this->role !== self::ROLE_STUDENT) {
            return true; // Non-students always have full access
        }
        return $this->isApproved();
    }

    /**
     * Get user type display name
     */
    public function getUserTypeDisplayAttribute()
    {
        return match($this->user_type) {
            self::TYPE_OJT => 'OJT Trainee',
            self::TYPE_INTERN => 'Intern',
            self::TYPE_STUDENT => 'Student',
            default => ucfirst($this->user_type),
        };
    }

    /**
     * Get user type badge color
     */
    public function getUserTypeBadgeColorAttribute()
    {
        return match($this->user_type) {
            self::TYPE_OJT => 'blue',
            self::TYPE_INTERN => 'green',
            self::TYPE_STUDENT => 'gray',
            default => 'gray',
        };
    }

    /**
     * Scope for OJT users
     */
    public function scopeOJT($query)
    {
        return $query->where('user_type', self::TYPE_OJT);
    }

    /**
     * Scope for Intern users
     */
    public function scopeIntern($query)
    {
        return $query->where('user_type', self::TYPE_INTERN);
    }

    /**
     * Scope for active OJT/Interns
     */
    public function scopeActiveOjtInterns($query)
    {
        return $query->whereIn('user_type', [self::TYPE_OJT, self::TYPE_INTERN])
                     ->where('is_active', true);
    }

    /**
     * Scope by department
     */
    public function scopeByDepartment($query, $department)
    {
        return $query->where('department', $department);
    }

    /**
     * Scope for pending verification students
     */
    public function scopePendingVerification($query)
    {
        return $query->where('status', self::STATUS_PENDING_VERIFICATION);
    }

    /**
     * Scope for approved students
     */
    public function scopeApproved($query)
    {
        return $query->where('status', self::STATUS_APPROVED);
    }

    /**
     * Scope for rejected students
     */
    public function scopeRejected($query)
    {
        return $query->where('status', self::STATUS_REJECTED);
    }

    /**
     * Scope for students only
     */
    public function scopeStudentsOnly($query)
    {
        return $query->where('role', self::ROLE_STUDENT);
    }

    /**
     * Get full name (same as name for compatibility)
     */
    public function getFullNameAttribute()
    {
        return $this->name;
    }

    /**
     * Check if currently on OJT/Internship period
     */
    public function isCurrentlyOnTraining()
    {
        if (!$this->start_date || !$this->end_date) {
            return false;
        }
        
        $today = now();
        return $today->between($this->start_date, $this->end_date) && $this->is_active;
    }

    /**
     * Get remaining days in training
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
     * Get training progress percentage
     */
    public function getTrainingProgressAttribute()
    {
        if (!$this->start_date || !$this->end_date) {
            return 0;
        }
        
        $totalDays = $this->start_date->diffInDays($this->end_date);
        $elapsedDays = $this->start_date->diffInDays(now());
        
        if ($totalDays <= 0) return 0;
        
        $progress = ($elapsedDays / $totalDays) * 100;
        return min(100, max(0, $progress));
    }
}
