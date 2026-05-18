<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Cache;

class PerformanceEvaluation extends Model
{
    use HasFactory, SoftDeletes;

    protected $table = 'performance_evaluations';

    protected $fillable = [
        'student_id',
        'company_intern_id',
        'company_id',
        'evaluator_id',
        'coordinator_id',
        'trainee_name',
        'student_id_number',
        'course',
        'department',
        'cooperating_agency',
        'agency_address',
        'division_assigned',
        'field_of_training',
        'training_start_date',
        'training_end_date',
        'total_hours_rendered',
        'quality_of_work_rating',
        'quantity_of_work_rating',
        'dependability_rating',
        'judgment_rating',
        'cooperation_rating',
        'attendance_rating',
        'courtesy_rating',
        'safety_rating',
        'overall_rating',
        'overall_percentage',
        'comments_remarks',
        'evaluated_by_name',
        'evaluated_by_position',
        'evaluated_by_signature',
        'evaluation_date',
        'status',
        'submitted_at',
        'reviewed_at',
        'approved_at',
        'pdf_file_path',
    ];

    protected $casts = [
        'training_start_date' => 'date',
        'training_end_date' => 'date',
        'evaluation_date' => 'date',
        'submitted_at' => 'datetime',
        'reviewed_at' => 'datetime',
        'approved_at' => 'datetime',
        'quality_of_work_rating' => 'integer',
        'quantity_of_work_rating' => 'integer',
        'dependability_rating' => 'integer',
        'judgment_rating' => 'integer',
        'cooperation_rating' => 'integer',
        'attendance_rating' => 'integer',
        'courtesy_rating' => 'integer',
        'safety_rating' => 'integer',
        'overall_rating' => 'decimal:2',
        'overall_percentage' => 'decimal:2',
        'total_hours_rendered' => 'integer',
    ];

    /**
     * Boot method to clear cache on changes
     */
    protected static function boot()
    {
        parent::boot();

        static::created(function () {
            self::clearCache();
        });

        static::updated(function () {
            self::clearCache();
        });

        static::deleted(function () {
            self::clearCache();
        });
    }

    /**
     * Clear evaluation caches
     */
    public static function clearCache(): void
    {
        Cache::forget('performance_evaluations:company');
        Cache::forget('performance_evaluations:coordinator');
        
        try {
            Cache::tags(['performance_evaluations'])->flush();
        } catch (\Exception $e) {
            // Cache driver doesn't support tags
        }
    }

    /**
     * Relationships
     */
    public function student()
    {
        return $this->belongsTo(User::class, 'student_id');
    }

    public function companyIntern()
    {
        return $this->belongsTo(CompanyIntern::class, 'company_intern_id');
    }

    public function company()
    {
        return $this->belongsTo(Company::class, 'company_id');
    }

    public function evaluator()
    {
        return $this->belongsTo(User::class, 'evaluator_id');
    }

    public function coordinator()
    {
        return $this->belongsTo(User::class, 'coordinator_id');
    }

    /**
     * Scopes
     */
    public function scopeForCompany($query, int $companyId)
    {
        return $query->where('company_id', $companyId);
    }

    public function scopeForStudent($query, int $studentId)
    {
        return $query->where('student_id', $studentId);
    }

    public function scopeForCoordinator($query, int $coordinatorId)
    {
        return $query->where('coordinator_id', $coordinatorId);
    }

    public function scopeByStatus($query, string $status)
    {
        return $query->where('status', $status);
    }

    public function scopeDraft($query)
    {
        return $query->where('status', 'draft');
    }

    public function scopeSubmitted($query)
    {
        return $query->where('status', 'submitted');
    }

    public function scopeReviewed($query)
    {
        return $query->where('status', 'reviewed');
    }

    public function scopeApproved($query)
    {
        return $query->where('status', 'approved');
    }

    public function scopeNotDraft($query)
    {
        return $query->where('status', '!=', 'draft');
    }

    /**
     * Calculate overall rating based on weighted criteria
     */
    public function calculateOverallRating(): float
    {
        $weightedSum = (
            ($this->quality_of_work_rating * 0.20) +
            ($this->quantity_of_work_rating * 0.20) +
            ($this->dependability_rating * 0.10) +
            ($this->judgment_rating * 0.10) +
            ($this->cooperation_rating * 0.10) +
            ($this->attendance_rating * 0.10) +
            ($this->courtesy_rating * 0.10) +
            ($this->safety_rating * 0.10)
        );

        return round($weightedSum, 2);
    }

    /**
     * Calculate overall percentage (0-100%)
     */
    public function calculateOverallPercentage(): float
    {
        $rating = $this->calculateOverallRating();
        return round($rating, 2);
    }

    /**
     * Get performance level based on overall percentage
     */
    public function getPerformanceLevelAttribute(): string
    {
        $percentage = $this->overall_percentage;
        
        if ($percentage >= 90) return 'Outstanding';
        if ($percentage >= 80) return 'Very Satisfactory';
        if ($percentage >= 70) return 'Satisfactory';
        if ($percentage >= 60) return 'Fair';
        return 'Needs Improvement';
    }

    /**
     * Get rating color for UI
     */
    public function getRatingColorAttribute(): string
    {
        $rating = $this->overall_rating;
        
        if ($rating >= 90) return '#22c55e'; // Green
        if ($rating >= 80) return '#3b82f6'; // Blue
        if ($rating >= 70) return '#f59e0b'; // Yellow
        if ($rating >= 60) return '#f97316'; // Orange
        return '#ef4444'; // Red
    }

    /**
     * Get individual criteria with weights
     */
    public function getCriteriaWithWeightsAttribute(): array
    {
        return [
            'quality_of_work' => [
                'label' => 'Quality of Work',
                'description' => 'thoroughness, accuracy, neatness and effectiveness of work',
                'rating' => $this->quality_of_work_rating,
                'weight' => 20,
                'max_score' => 20,
            ],
            'quantity_of_work' => [
                'label' => 'Quantity of Work',
                'description' => 'ability to complete work at allotted time',
                'rating' => $this->quantity_of_work_rating,
                'weight' => 20,
                'max_score' => 20,
            ],
            'dependability' => [
                'label' => 'Dependability, Reliability, and Resourcefulness',
                'description' => 'ability to work with minimum amount of supervision',
                'rating' => $this->dependability_rating,
                'weight' => 10,
                'max_score' => 10,
            ],
            'judgment' => [
                'label' => 'Judgment',
                'description' => 'sound decision, ability to identify and evaluate pertinent factors',
                'rating' => $this->judgment_rating,
                'weight' => 10,
                'max_score' => 10,
            ],
            'cooperation' => [
                'label' => 'Cooperation',
                'description' => 'works well with anyone, good teamwork',
                'rating' => $this->cooperation_rating,
                'weight' => 10,
                'max_score' => 10,
            ],
            'attendance' => [
                'label' => 'Attendance',
                'description' => 'regularity and punctuality',
                'rating' => $this->attendance_rating,
                'weight' => 10,
                'max_score' => 10,
            ],
            'courtesy' => [
                'label' => 'Courtesy and Good Manners',
                'description' => 'professional conduct and behavior',
                'rating' => $this->courtesy_rating,
                'weight' => 10,
                'max_score' => 10,
            ],
            'safety' => [
                'label' => 'Safety',
                'description' => 'awareness of safety practices',
                'rating' => $this->safety_rating,
                'weight' => 10,
                'max_score' => 10,
            ],
        ];
    }

    /**
     * Submit the evaluation
     */
    public function submit(): void
    {
        $this->overall_rating = $this->calculateOverallRating();
        $this->overall_percentage = $this->calculateOverallPercentage();
        $this->status = 'submitted';
        $this->submitted_at = now();
        $this->save();
        
        self::clearCache();
    }

    /**
     * Mark as reviewed
     */
    public function markAsReviewed(): void
    {
        $this->status = 'reviewed';
        $this->reviewed_at = now();
        $this->save();
        
        self::clearCache();
    }

    /**
     * Mark as approved
     */
    public function markAsApproved(): void
    {
        $this->status = 'approved';
        $this->approved_at = now();
        $this->save();
        
        self::clearCache();
    }

    /**
     * Get cached evaluations for company
     */
    public static function getCachedForCompany(int $companyId, int $minutes = 5): array
    {
        return Cache::remember("performance_evaluations:company:{$companyId}", $minutes * 60, function () use ($companyId) {
            return self::forCompany($companyId)
                ->with(['student', 'companyIntern', 'coordinator'])
                ->orderBy('created_at', 'desc')
                ->get()
                ->map(function ($evaluation) {
                    return [
                        'id' => $evaluation->id,
                        'student_id' => $evaluation->student_id,
                        'student_name' => $evaluation->trainee_name,
                        'student_id_number' => $evaluation->student_id_number,
                        'course' => $evaluation->course,
                        'department' => $evaluation->department,
                        'cooperating_agency' => $evaluation->cooperating_agency,
                        'training_period' => $evaluation->training_start_date?->format('M d, Y') . ' - ' . $evaluation->training_end_date?->format('M d, Y'),
                        'total_hours' => $evaluation->total_hours_rendered,
                        'overall_rating' => $evaluation->overall_rating,
                        'overall_percentage' => $evaluation->overall_percentage,
                        'performance_level' => $evaluation->performance_level,
                        'rating_color' => $evaluation->rating_color,
                        'status' => $evaluation->status,
                        'evaluated_by' => $evaluation->evaluated_by_name,
                        'evaluation_date' => $evaluation->evaluation_date?->format('M d, Y'),
                        'coordinator_name' => $evaluation->coordinator?->name ?? 'Not Assigned',
                        'criteria' => $evaluation->criteria_with_weights,
                        'created_at' => $evaluation->created_at->toISOString(),
                        'submitted_at' => $evaluation->submitted_at?->toISOString(),
                    ];
                })
                ->toArray();
        });
    }

    /**
     * Get cached evaluations for coordinator
     */
    public static function getCachedForCoordinator(int $coordinatorId, int $minutes = 5): array
    {
        return Cache::remember("performance_evaluations:coordinator:{$coordinatorId}", $minutes * 60, function () use ($coordinatorId) {
            return self::forCoordinator($coordinatorId)
                ->notDraft()
                ->with(['student', 'company'])
                ->orderBy('created_at', 'desc')
                ->get()
                ->map(function ($evaluation) {
                    return [
                        'id' => $evaluation->id,
                        'student_id' => $evaluation->student_id,
                        'student_name' => $evaluation->trainee_name,
                        'student_id_number' => $evaluation->student_id_number,
                        'course' => $evaluation->course,
                        'department' => $evaluation->department,
                        'cooperating_agency' => $evaluation->cooperating_agency,
                        'company_name' => $evaluation->company?->name ?? 'Unknown',
                        'training_period' => $evaluation->training_start_date?->format('M d, Y') . ' - ' . $evaluation->training_end_date?->format('M d, Y'),
                        'total_hours' => $evaluation->total_hours_rendered,
                        'overall_rating' => $evaluation->overall_rating,
                        'overall_percentage' => $evaluation->overall_percentage,
                        'performance_level' => $evaluation->performance_level,
                        'rating_color' => $evaluation->rating_color,
                        'status' => $evaluation->status,
                        'evaluated_by' => $evaluation->evaluated_by_name,
                        'evaluation_date' => $evaluation->evaluation_date?->format('M d, Y'),
                        'pdf_file_path' => $evaluation->pdf_file_path,
                        'created_at' => $evaluation->created_at->toISOString(),
                        'submitted_at' => $evaluation->submitted_at?->toISOString(),
                    ];
                })
                ->toArray();
        });
    }

    /**
     * Get status label
     */
    public function getStatusLabelAttribute(): string
    {
        return match($this->status) {
            'draft' => 'Draft',
            'submitted' => 'Submitted',
            'reviewed' => 'Reviewed',
            'approved' => 'Approved',
            default => 'Unknown',
        };
    }

    /**
     * Get status color
     */
    public function getStatusColorAttribute(): string
    {
        return match($this->status) {
            'draft' => '#6b7280', // Gray
            'submitted' => '#3b82f6', // Blue
            'reviewed' => '#f59e0b', // Yellow
            'approved' => '#22c55e', // Green
            default => '#6b7280',
        };
    }
}
