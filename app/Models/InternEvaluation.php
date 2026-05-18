<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

class InternEvaluation extends Model
{
    use HasFactory;

    protected $table = 'intern_evaluations';

    protected $fillable = [
        'company_intern_id',
        'student_id',
        'company_id',
        'evaluated_by',
        'evaluation_type', // 'monthly', 'final', 'milestone', 'ad_hoc'
        'evaluation_period_start',
        'evaluation_period_end',
        
        // Performance Ratings (1-5 scale)
        'technical_skills_rating',
        'communication_rating',
        'teamwork_rating',
        'punctuality_rating',
        'initiative_rating',
        'problem_solving_rating',
        'adaptability_rating',
        'professionalism_rating',
        
        // Overall
        'overall_rating',
        'overall_percentage',
        'recommendation_status', // 'highly_recommended', 'recommended', 'conditional', 'not_recommended'
        
        // Detailed Feedback
        'strengths',
        'areas_for_improvement',
        'general_feedback',
        'goals_set',
        'goals_achieved',
        
        // Progress Tracking
        'tasks_completed',
        'tasks_total',
        'hours_logged',
        'attendance_percentage',
        'documents_submitted',
        'documents_verified',
        
        // Status
        'is_draft',
        'is_shared_with_student',
        'is_shared_with_coordinator',
        'submitted_at',
    ];

    protected $casts = [
        'evaluation_period_start' => 'date',
        'evaluation_period_end' => 'date',
        'technical_skills_rating' => 'integer',
        'communication_rating' => 'integer',
        'teamwork_rating' => 'integer',
        'punctuality_rating' => 'integer',
        'initiative_rating' => 'integer',
        'problem_solving_rating' => 'integer',
        'adaptability_rating' => 'integer',
        'professionalism_rating' => 'integer',
        'overall_rating' => 'float',
        'overall_percentage' => 'float',
        'tasks_completed' => 'integer',
        'tasks_total' => 'integer',
        'hours_logged' => 'float',
        'attendance_percentage' => 'float',
        'documents_submitted' => 'integer',
        'documents_verified' => 'integer',
        'is_draft' => 'boolean',
        'is_shared_with_student' => 'boolean',
        'is_shared_with_coordinator' => 'boolean',
        'submitted_at' => 'datetime',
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
        Cache::forget('evaluations:company');
        Cache::forget('evaluations:student');
        
        // Only flush tags if the cache driver supports tagging (Redis, Memcached)
        try {
            Cache::tags(['evaluations'])->flush();
        } catch (\Exception $e) {
            // Cache driver doesn't support tags (file, database), skip tag flush
        }
    }

    /**
     * Relationship: Evaluation belongs to company intern
     */
    public function companyIntern()
    {
        return $this->belongsTo(CompanyIntern::class, 'company_intern_id');
    }

    /**
     * Relationship: Evaluation belongs to student
     */
    public function student()
    {
        return $this->belongsTo(User::class, 'student_id');
    }

    /**
     * Relationship: Evaluation belongs to company
     */
    public function company()
    {
        return $this->belongsTo(Company::class, 'company_id');
    }

    /**
     * Relationship: Evaluator
     */
    public function evaluator()
    {
        return $this->belongsTo(User::class, 'evaluated_by');
    }

    /**
     * Scope: For specific company
     */
    public function scopeForCompany($query, int $companyId)
    {
        return $query->where('company_id', $companyId);
    }

    /**
     * Scope: For specific student
     */
    public function scopeForStudent($query, int $studentId)
    {
        return $query->where('student_id', $studentId);
    }

    /**
     * Scope: For specific company intern
     */
    public function scopeForCompanyIntern($query, int $companyInternId)
    {
        return $query->where('company_intern_id', $companyInternId);
    }

    /**
     * Scope: By evaluation type
     */
    public function scopeByType($query, string $type)
    {
        return $query->where('evaluation_type', $type);
    }

    /**
     * Scope: Non-draft (submitted)
     */
    public function scopeSubmitted($query)
    {
        return $query->where('is_draft', false);
    }

    /**
     * Scope: Shared with coordinator
     */
    public function scopeSharedWithCoordinator($query)
    {
        return $query->where('is_shared_with_coordinator', true)
                     ->where('is_draft', false);
    }

    /**
     * Scope: Recent evaluations
     */
    public function scopeRecent($query, int $days = 30)
    {
        return $query->where('created_at', '>=', now()->subDays($days));
    }

    /**
     * Get rating label
     */
    public function getRatingLabelAttribute(): string
    {
        return match((int) $this->overall_rating) {
            5 => 'Outstanding - Exceptional Performance',
            4 => 'Very Good - Exceeds Expectations',
            3 => 'Good - Meets Expectations',
            2 => 'Fair - Needs Improvement',
            1 => 'Poor - Unsatisfactory',
            default => 'Not Rated',
        };
    }

    /**
     * Get recommendation label
     */
    public function getRecommendationLabelAttribute(): string
    {
        return match($this->recommendation_status) {
            'highly_recommended' => 'Highly Recommended',
            'recommended' => 'Recommended',
            'conditional' => 'Recommended with Conditions',
            'not_recommended' => 'Not Recommended',
            default => 'Pending',
        };
    }

    /**
     * Get rating color
     */
    public function getRatingColorAttribute(): string
    {
        return match((int) $this->overall_rating) {
            5 => '#28a745', // Green
            4 => '#6f42c1', // Purple
            3 => '#f4b41a', // Yellow/Gold
            2 => '#fd7e14', // Orange
            1 => '#dc3545', // Red
            default => '#6c757d', // Gray
        };
    }

    /**
     * Calculate overall rating from individual ratings
     */
    public function calculateOverallRating(): float
    {
        $ratings = [
            $this->technical_skills_rating,
            $this->communication_rating,
            $this->teamwork_rating,
            $this->punctuality_rating,
            $this->initiative_rating,
            $this->problem_solving_rating,
            $this->adaptability_rating,
            $this->professionalism_rating,
        ];

        $validRatings = array_filter($ratings, fn($r) => $r !== null && $r > 0);
        
        if (empty($validRatings)) {
            return 0;
        }

        return round(array_sum($validRatings) / count($validRatings), 2);
    }

    /**
     * Get individual ratings as array
     */
    public function getIndividualRatingsAttribute(): array
    {
        return [
            'technical_skills' => [
                'rating' => $this->technical_skills_rating,
                'label' => 'Technical Skills',
                'description' => 'Ability to apply technical knowledge and skills',
            ],
            'communication' => [
                'rating' => $this->communication_rating,
                'label' => 'Communication',
                'description' => 'Verbal and written communication effectiveness',
            ],
            'teamwork' => [
                'rating' => $this->teamwork_rating,
                'label' => 'Teamwork',
                'description' => 'Collaboration and cooperation with team members',
            ],
            'punctuality' => [
                'rating' => $this->punctuality_rating,
                'label' => 'Punctuality & Attendance',
                'description' => 'Timeliness and regularity of attendance',
            ],
            'initiative' => [
                'rating' => $this->initiative_rating,
                'label' => 'Initiative',
                'description' => 'Proactive approach to tasks and responsibilities',
            ],
            'problem_solving' => [
                'rating' => $this->problem_solving_rating,
                'label' => 'Problem Solving',
                'description' => 'Analytical thinking and solution finding',
            ],
            'adaptability' => [
                'rating' => $this->adaptability_rating,
                'label' => 'Adaptability',
                'description' => 'Flexibility and adjustment to new situations',
            ],
            'professionalism' => [
                'rating' => $this->professionalism_rating,
                'label' => 'Professionalism',
                'description' => 'Work ethic, attitude, and professional conduct',
            ],
        ];
    }

    /**
     * Get completion percentage
     */
    public function getCompletionPercentageAttribute(): float
    {
        if ($this->tasks_total > 0) {
            return round(($this->tasks_completed / $this->tasks_total) * 100, 2);
        }
        return 0;
    }

    /**
     * Get formatted evaluation period
     */
    public function getFormattedPeriodAttribute(): string
    {
        if ($this->evaluation_period_start && $this->evaluation_period_end) {
            return $this->evaluation_period_start->format('M d, Y') . ' - ' . $this->evaluation_period_end->format('M d, Y');
        }
        return 'Period not set';
    }

    /**
     * Get cached evaluations for company
     */
    public static function getCachedForCompany(int $companyId, int $minutes = 5): array
    {
        return Cache::remember("evaluations:company:{$companyId}", $minutes * 60, function () use ($companyId) {
            return self::forCompany($companyId)
                ->with(['student', 'companyIntern'])
                ->orderBy('created_at', 'desc')
                ->get()
                ->map(function ($evaluation) {
                    return [
                        'id' => $evaluation->id,
                        'student_id' => $evaluation->student_id,
                        'student_name' => $evaluation->student?->name ?? 'Unknown',
                        'evaluation_type' => $evaluation->evaluation_type,
                        'evaluation_type_label' => self::getEvaluationTypeLabel($evaluation->evaluation_type),
                        'period' => $evaluation->formatted_period,
                        'overall_rating' => $evaluation->overall_rating,
                        'overall_percentage' => $evaluation->overall_percentage,
                        'rating_label' => $evaluation->rating_label,
                        'rating_color' => $evaluation->rating_color,
                        'recommendation' => $evaluation->recommendation_label,
                        'is_draft' => $evaluation->is_draft,
                        'is_shared' => $evaluation->is_shared_with_coordinator,
                        'created_at' => $evaluation->created_at->toISOString(),
                        'individual_ratings' => $evaluation->individual_ratings,
                    ];
                })
                ->toArray();
        });
    }

    /**
     * Get evaluation type label
     */
    public static function getEvaluationTypeLabel(string $type): string
    {
        return match($type) {
            'monthly' => 'Monthly Evaluation',
            'final' => 'Final Evaluation',
            'milestone' => 'Milestone Review',
            'ad_hoc' => 'Ad-hoc Assessment',
            default => 'Evaluation',
        };
    }

    /**
     * Submit evaluation (mark as non-draft)
     */
    public function submit(): void
    {
        $this->overall_rating = $this->calculateOverallRating();
        $this->overall_percentage = ($this->overall_rating / 5) * 100;
        $this->is_draft = false;
        $this->submitted_at = now();
        $this->save();
        
        self::clearCache();
    }
}
