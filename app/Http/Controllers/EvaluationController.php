<?php

namespace App\Http\Controllers;

use App\Models\InternEvaluation;
use App\Models\CompanyIntern;
use App\Models\Company;
use App\Models\HTIToCoordinatorFile;
use App\Models\User;
use App\Models\Section;
use App\Models\StudentEnrollment;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class EvaluationController extends Controller
{
    /**
     * Get all interns for evaluation (with existing evaluations)
     */
    public function getInternsForEvaluation(Request $request)
    {
        $companyId = $this->getCompanyId($request);
        
        if (!$companyId) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized',
            ], 401);
        }

        try {
            $interns = CompanyIntern::forCompany($companyId)
                ->with(['user.section.department', 'progress', 'documents', 'evaluations' => function($q) {
                    $q->orderBy('created_at', 'desc');
                }, 'company'])
                ->get();

            $data = $interns->map(function ($intern) {
                $latestEvaluation = $intern->evaluations->first();
                $student = $intern->user;
                
                // Get enrollment data as fallback
                $enrollment = null;
                if ($student) {
                    $enrollment = StudentEnrollment::where('user_id', $student->id)
                        ->with(['section', 'section.department'])
                        ->first();
                }
                
                // Get course from user, section, or enrollment
                $course = $student?->course;
                if (empty($course) && $student?->section?->name) {
                    $course = $student->section->name;
                }
                if (empty($course) && $enrollment?->section?->name) {
                    $course = $enrollment->section->name;
                }
                
                // Get department from user, section, or enrollment
                $department = $student?->department;
                if (empty($department) && $student?->section?->department) {
                    $department = $student->section->department->name;
                }
                if (empty($department) && $enrollment?->section?->department) {
                    $department = $enrollment->section->department->name;
                }
                $department = $department ?: 'Information Technology';
                
                return [
                    'id' => $intern->id,
                    'user_id' => $intern->user?->id,
                    'student_id' => $intern->student_id,
                    'student_id_number' => $intern->student_id ?? '',  // Mapped for frontend
                    'student_name' => $student?->name ?? $intern->student_name ?? 'Unknown',
                    'student_email' => $student?->email ?? $intern->student_email ?? '',
                    'student_phone' => $intern->student_phone,
                    'course' => $course ?? '',
                    'department' => $department,
                    'position' => $intern->position,
                    'department_assignment' => $intern->department,
                    'status' => $intern->status,
                    'start_date' => $intern->start_date?->format('Y-m-d'),
                    'end_date' => $intern->end_date?->format('Y-m-d'),
                    'company_name' => $intern->company?->name ?? '',
                    'company_address' => $intern->company?->address ?? '',
                    'total_hours' => $intern->progress?->total_hours_worked ?? 0,
                    
                    // Progress summary
                    'progress' => [
                        'hours_worked' => $intern->progress?->total_hours_worked ?? 0,
                        'hours_required' => $intern->progress?->hours_required ?? 486,
                        'completion_percentage' => $intern->progress?->completion_percentage ?? 0,
                        'days_present' => $intern->progress?->days_present ?? 0,
                    ],
                    
                    // Documents summary
                    'documents' => [
                        'total' => $intern->documents->count(),
                        'verified' => $intern->documents->where('status', 'verified')->count(),
                        'pending' => $intern->documents->where('status', 'pending')->count(),
                    ],
                    
                    // Evaluation summary
                    'evaluation_count' => $intern->evaluations->count(),
                    'latest_evaluation' => $latestEvaluation ? [
                        'id' => $latestEvaluation->id,
                        'type' => $latestEvaluation->evaluation_type,
                        'overall_rating' => $latestEvaluation->overall_rating,
                        'rating_label' => $latestEvaluation->rating_label,
                        'rating_color' => $latestEvaluation->rating_color,
                        'is_draft' => $latestEvaluation->is_draft,
                        'created_at' => $latestEvaluation->created_at->toISOString(),
                    ] : null,
                    
                    // Average rating across all evaluations
                    'average_rating' => $intern->evaluations->where('is_draft', false)->avg('overall_rating') ?? 0,
                ];
            });

            return response()->json([
                'success' => true,
                'data' => $data,
                'total_count' => $data->count(),
            ]);

        } catch (\Exception $e) {
            \Log::error('Failed to fetch interns for evaluation', [
                'error' => $e->getMessage(),
                'company_id' => $companyId,
            ]);
            
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch interns',
            ], 500);
        }
    }

    /**
     * Get all evaluations for the company
     */
    public function getEvaluations(Request $request)
    {
        $companyId = $this->getCompanyId($request);
        
        if (!$companyId) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized',
            ], 401);
        }

        $type = $request->query('type');
        $studentId = $request->query('student_id');
        $limit = min($request->query('limit', 50), 100);

        try {
            $query = InternEvaluation::forCompany($companyId)
                ->with(['student', 'companyIntern']);

            if ($type) {
                $query->byType($type);
            }

            if ($studentId) {
                $query->forStudent($studentId);
            }

            $evaluations = $query->orderBy('created_at', 'desc')
                ->limit($limit)
                ->get();

            $data = $evaluations->map(function ($evaluation) {
                return [
                    'id' => $evaluation->id,
                    'student_id' => $evaluation->student_id,
                    'student_name' => $evaluation->student?->name ?? 'Unknown',
                    'student_email' => $evaluation->student?->email ?? '',
                    'company_intern_id' => $evaluation->company_intern_id,
                    'evaluation_type' => $evaluation->evaluation_type,
                    'evaluation_type_label' => $evaluation->evaluation_type_label,
                    'period' => $evaluation->formatted_period,
                    'overall_rating' => $evaluation->overall_rating,
                    'overall_percentage' => $evaluation->overall_percentage,
                    'rating_label' => $evaluation->rating_label,
                    'rating_color' => $evaluation->rating_color,
                    'recommendation' => $evaluation->recommendation_label,
                    'is_draft' => $evaluation->is_draft,
                    'is_shared_with_student' => $evaluation->is_shared_with_student,
                    'is_shared_with_coordinator' => $evaluation->is_shared_with_coordinator,
                    'submitted_at' => $evaluation->submitted_at?->toISOString(),
                    'created_at' => $evaluation->created_at->toISOString(),
                    'individual_ratings' => $evaluation->individual_ratings,
                    'summary' => [
                        'tasks_completed' => $evaluation->tasks_completed,
                        'tasks_total' => $evaluation->tasks_total,
                        'hours_logged' => $evaluation->hours_logged,
                        'attendance_percentage' => $evaluation->attendance_percentage,
                    ],
                ];
            });

            return response()->json([
                'success' => true,
                'data' => $data,
                'total_count' => $data->count(),
            ]);

        } catch (\Exception $e) {
            \Log::error('Failed to fetch evaluations', [
                'error' => $e->getMessage(),
                'company_id' => $companyId,
            ]);
            
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch evaluations',
            ], 500);
        }
    }

    /**
     * Get single evaluation details
     */
    public function getEvaluation(Request $request, $id)
    {
        $companyId = $this->getCompanyId($request);
        
        if (!$companyId) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized',
            ], 401);
        }

        try {
            $evaluation = InternEvaluation::forCompany($companyId)
                ->with(['student', 'companyIntern', 'evaluator'])
                ->findOrFail($id);

            return response()->json([
                'success' => true,
                'data' => [
                    'id' => $evaluation->id,
                    'student' => [
                        'id' => $evaluation->student_id,
                        'name' => $evaluation->student?->name ?? 'Unknown',
                        'email' => $evaluation->student?->email ?? '',
                        'course' => $evaluation->student?->course ?? '',
                        'year_level' => $evaluation->student?->year_level ?? '',
                    ],
                    'company_intern_id' => $evaluation->company_intern_id,
                    'evaluation_type' => $evaluation->evaluation_type,
                    'evaluation_type_label' => $evaluation->evaluation_type_label,
                    'period' => [
                        'start' => $evaluation->evaluation_period_start?->format('Y-m-d'),
                        'end' => $evaluation->evaluation_period_end?->format('Y-m-d'),
                        'formatted' => $evaluation->formatted_period,
                    ],
                    'individual_ratings' => $evaluation->individual_ratings,
                    'overall_rating' => $evaluation->overall_rating,
                    'overall_percentage' => $evaluation->overall_percentage,
                    'rating_label' => $evaluation->rating_label,
                    'rating_color' => $evaluation->rating_color,
                    'recommendation_status' => $evaluation->recommendation_status,
                    'recommendation_label' => $evaluation->recommendation_label,
                    'feedback' => [
                        'strengths' => $evaluation->strengths,
                        'areas_for_improvement' => $evaluation->areas_for_improvement,
                        'general_feedback' => $evaluation->general_feedback,
                        'goals_set' => $evaluation->goals_set,
                        'goals_achieved' => $evaluation->goals_achieved,
                    ],
                    'progress' => [
                        'tasks_completed' => $evaluation->tasks_completed,
                        'tasks_total' => $evaluation->tasks_total,
                        'completion_percentage' => $evaluation->completion_percentage,
                        'hours_logged' => $evaluation->hours_logged,
                        'attendance_percentage' => $evaluation->attendance_percentage,
                        'documents_submitted' => $evaluation->documents_submitted,
                        'documents_verified' => $evaluation->documents_verified,
                    ],
                    'is_draft' => $evaluation->is_draft,
                    'is_shared_with_student' => $evaluation->is_shared_with_student,
                    'is_shared_with_coordinator' => $evaluation->is_shared_with_coordinator,
                    'submitted_at' => $evaluation->submitted_at?->toISOString(),
                    'created_at' => $evaluation->created_at->toISOString(),
                    'updated_at' => $evaluation->updated_at->toISOString(),
                    'evaluator' => [
                        'id' => $evaluation->evaluator_id,
                        'name' => $evaluation->evaluator?->name ?? 'Unknown',
                    ],
                ],
            ]);

        } catch (\Exception $e) {
            \Log::error('Failed to fetch evaluation', [
                'error' => $e->getMessage(),
                'evaluation_id' => $id,
            ]);
            
            return response()->json([
                'success' => false,
                'message' => 'Evaluation not found',
            ], 404);
        }
    }

    /**
     * Create new evaluation
     */
    public function createEvaluation(Request $request)
    {
        $companyId = $this->getCompanyId($request);
        $userId = $this->getCurrentUserId($request);
        
        if (!$companyId || !$userId) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized',
            ], 401);
        }

        $validated = $request->validate([
            'company_intern_id' => 'required|integer|exists:company_interns,id',
            'student_id' => 'required|integer|exists:users,id',
            'evaluation_type' => 'required|string|in:monthly,final,milestone,ad_hoc',
            'evaluation_period_start' => 'nullable|date',
            'evaluation_period_end' => 'nullable|date|after_or_equal:evaluation_period_start',
            
            // Ratings (1-5 scale)
            'technical_skills_rating' => 'nullable|integer|min:1|max:5',
            'communication_rating' => 'nullable|integer|min:1|max:5',
            'teamwork_rating' => 'nullable|integer|min:1|max:5',
            'punctuality_rating' => 'nullable|integer|min:1|max:5',
            'initiative_rating' => 'nullable|integer|min:1|max:5',
            'problem_solving_rating' => 'nullable|integer|min:1|max:5',
            'adaptability_rating' => 'nullable|integer|min:1|max:5',
            'professionalism_rating' => 'nullable|integer|min:1|max:5',
            
            // Recommendation
            'recommendation_status' => 'nullable|string|in:highly_recommended,recommended,conditional,not_recommended',
            
            // Feedback
            'strengths' => 'nullable|string|max:5000',
            'areas_for_improvement' => 'nullable|string|max:5000',
            'general_feedback' => 'nullable|string|max:10000',
            'goals_set' => 'nullable|string|max:5000',
            'goals_achieved' => 'nullable|string|max:5000',
            
            // Progress
            'tasks_completed' => 'nullable|integer|min:0',
            'tasks_total' => 'nullable|integer|min:0',
            'hours_logged' => 'nullable|numeric|min:0',
            'attendance_percentage' => 'nullable|numeric|min:0|max:100',
            'documents_submitted' => 'nullable|integer|min:0',
            'documents_verified' => 'nullable|integer|min:0',
            
            // Status
            'is_draft' => 'boolean',
            'is_shared_with_student' => 'boolean',
            'is_shared_with_coordinator' => 'boolean',
        ]);

        try {
            // Verify the intern belongs to this company
            $companyIntern = CompanyIntern::where('id', $validated['company_intern_id'])
                ->where('company_id', $companyId)
                ->first();

            if (!$companyIntern) {
                return response()->json([
                    'success' => false,
                    'message' => 'Invalid intern selection',
                ], 403);
            }

            // Calculate overall rating
            $ratings = [
                $validated['technical_skills_rating'] ?? null,
                $validated['communication_rating'] ?? null,
                $validated['teamwork_rating'] ?? null,
                $validated['punctuality_rating'] ?? null,
                $validated['initiative_rating'] ?? null,
                $validated['problem_solving_rating'] ?? null,
                $validated['adaptability_rating'] ?? null,
                $validated['professionalism_rating'] ?? null,
            ];
            
            $validRatings = array_filter($ratings, fn($r) => $r !== null && $r > 0);
            $overallRating = !empty($validRatings) ? round(array_sum($validRatings) / count($validRatings), 2) : null;
            $overallPercentage = $overallRating ? round(($overallRating / 5) * 100, 2) : null;

            // Determine if this is a draft
            $isDraft = $validated['is_draft'] ?? false;
            
            // Create evaluation - share with coordinator when not a draft
            $evaluation = new InternEvaluation([
                'company_intern_id' => $validated['company_intern_id'],
                'student_id' => $validated['student_id'],
                'company_id' => $companyId,
                'evaluated_by' => $userId,
                'evaluation_type' => $validated['evaluation_type'],
                'evaluation_period_start' => $validated['evaluation_period_start'] ?? null,
                'evaluation_period_end' => $validated['evaluation_period_end'] ?? null,
                
                'technical_skills_rating' => $validated['technical_skills_rating'] ?? null,
                'communication_rating' => $validated['communication_rating'] ?? null,
                'teamwork_rating' => $validated['teamwork_rating'] ?? null,
                'punctuality_rating' => $validated['punctuality_rating'] ?? null,
                'initiative_rating' => $validated['initiative_rating'] ?? null,
                'problem_solving_rating' => $validated['problem_solving_rating'] ?? null,
                'adaptability_rating' => $validated['adaptability_rating'] ?? null,
                'professionalism_rating' => $validated['professionalism_rating'] ?? null,
                
                'overall_rating' => $overallRating,
                'overall_percentage' => $overallPercentage,
                'recommendation_status' => $validated['recommendation_status'] ?? null,
                
                'strengths' => $validated['strengths'] ?? null,
                'areas_for_improvement' => $validated['areas_for_improvement'] ?? null,
                'general_feedback' => $validated['general_feedback'] ?? null,
                'goals_set' => $validated['goals_set'] ?? null,
                'goals_achieved' => $validated['goals_achieved'] ?? null,
                
                'tasks_completed' => $validated['tasks_completed'] ?? 0,
                'tasks_total' => $validated['tasks_total'] ?? 0,
                'hours_logged' => $validated['hours_logged'] ?? 0,
                'attendance_percentage' => $validated['attendance_percentage'] ?? 0,
                'documents_submitted' => $validated['documents_submitted'] ?? 0,
                'documents_verified' => $validated['documents_verified'] ?? 0,
                
                'is_draft' => $isDraft,
                'is_shared_with_student' => $validated['is_shared_with_student'] ?? false,
                'is_shared_with_coordinator' => $isDraft ? false : true,  // Auto-share when submitted (not draft)
                'submitted_at' => $isDraft ? null : now(),
            ]);

            $evaluation->save();

            // Clear cache
            InternEvaluation::clearCache();

            \Log::info('Evaluation created', [
                'evaluation_id' => $evaluation->id,
                'company_id' => $companyId,
                'student_id' => $validated['student_id'],
                'type' => $evaluation->evaluation_type,
                'is_draft' => $evaluation->is_draft,
            ]);

            return response()->json([
                'success' => true,
                'message' => $evaluation->is_draft ? 'Draft saved successfully' : 'Evaluation submitted successfully',
                'data' => [
                    'id' => $evaluation->id,
                    'overall_rating' => $evaluation->overall_rating,
                    'rating_label' => $evaluation->rating_label,
                    'is_draft' => $evaluation->is_draft,
                ],
            ]);

        } catch (\Exception $e) {
            \Log::error('Failed to create evaluation', [
                'error' => $e->getMessage(),
                'company_id' => $companyId,
            ]);
            
            return response()->json([
                'success' => false,
                'message' => 'Failed to create evaluation: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Update existing evaluation
     */
    public function updateEvaluation(Request $request, $id)
    {
        $companyId = $this->getCompanyId($request);
        
        if (!$companyId) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized',
            ], 401);
        }

        $evaluation = InternEvaluation::forCompany($companyId)->findOrFail($id);

        // Don't allow editing submitted evaluations unless it's a draft
        if (!$evaluation->is_draft) {
            return response()->json([
                'success' => false,
                'message' => 'Cannot edit submitted evaluations',
            ], 403);
        }

        $validated = $request->validate([
            'evaluation_type' => 'sometimes|string|in:monthly,final,milestone,ad_hoc',
            'evaluation_period_start' => 'nullable|date',
            'evaluation_period_end' => 'nullable|date|after_or_equal:evaluation_period_start',
            
            'technical_skills_rating' => 'nullable|integer|min:1|max:5',
            'communication_rating' => 'nullable|integer|min:1|max:5',
            'teamwork_rating' => 'nullable|integer|min:1|max:5',
            'punctuality_rating' => 'nullable|integer|min:1|max:5',
            'initiative_rating' => 'nullable|integer|min:1|max:5',
            'problem_solving_rating' => 'nullable|integer|min:1|max:5',
            'adaptability_rating' => 'nullable|integer|min:1|max:5',
            'professionalism_rating' => 'nullable|integer|min:1|max:5',
            
            'recommendation_status' => 'nullable|string|in:highly_recommended,recommended,conditional,not_recommended',
            
            'strengths' => 'nullable|string|max:5000',
            'areas_for_improvement' => 'nullable|string|max:5000',
            'general_feedback' => 'nullable|string|max:10000',
            'goals_set' => 'nullable|string|max:5000',
            'goals_achieved' => 'nullable|string|max:5000',
            
            'tasks_completed' => 'nullable|integer|min:0',
            'tasks_total' => 'nullable|integer|min:0',
            'hours_logged' => 'nullable|numeric|min:0',
            'attendance_percentage' => 'nullable|numeric|min:0|max:100',
            
            'is_draft' => 'boolean',
            'is_shared_with_student' => 'boolean',
            'is_shared_with_coordinator' => 'boolean',
        ]);

        try {
            // Calculate overall rating
            $ratings = [
                $validated['technical_skills_rating'] ?? $evaluation->technical_skills_rating,
                $validated['communication_rating'] ?? $evaluation->communication_rating,
                $validated['teamwork_rating'] ?? $evaluation->teamwork_rating,
                $validated['punctuality_rating'] ?? $evaluation->punctuality_rating,
                $validated['initiative_rating'] ?? $evaluation->initiative_rating,
                $validated['problem_solving_rating'] ?? $evaluation->problem_solving_rating,
                $validated['adaptability_rating'] ?? $evaluation->adaptability_rating,
                $validated['professionalism_rating'] ?? $evaluation->professionalism_rating,
            ];
            
            $validRatings = array_filter($ratings, fn($r) => $r !== null && $r > 0);
            $overallRating = !empty($validRatings) ? round(array_sum($validRatings) / count($validRatings), 2) : null;
            $overallPercentage = $overallRating ? round(($overallRating / 5) * 100, 2) : null;

            $evaluation->update([
                'evaluation_type' => $validated['evaluation_type'] ?? $evaluation->evaluation_type,
                'evaluation_period_start' => $validated['evaluation_period_start'] ?? $evaluation->evaluation_period_start,
                'evaluation_period_end' => $validated['evaluation_period_end'] ?? $evaluation->evaluation_period_end,
                
                'technical_skills_rating' => $validated['technical_skills_rating'] ?? $evaluation->technical_skills_rating,
                'communication_rating' => $validated['communication_rating'] ?? $evaluation->communication_rating,
                'teamwork_rating' => $validated['teamwork_rating'] ?? $evaluation->teamwork_rating,
                'punctuality_rating' => $validated['punctuality_rating'] ?? $evaluation->punctuality_rating,
                'initiative_rating' => $validated['initiative_rating'] ?? $evaluation->initiative_rating,
                'problem_solving_rating' => $validated['problem_solving_rating'] ?? $evaluation->problem_solving_rating,
                'adaptability_rating' => $validated['adaptability_rating'] ?? $evaluation->adaptability_rating,
                'professionalism_rating' => $validated['professionalism_rating'] ?? $evaluation->professionalism_rating,
                
                'overall_rating' => $overallRating,
                'overall_percentage' => $overallPercentage,
                'recommendation_status' => $validated['recommendation_status'] ?? $evaluation->recommendation_status,
                
                'strengths' => $validated['strengths'] ?? $evaluation->strengths,
                'areas_for_improvement' => $validated['areas_for_improvement'] ?? $evaluation->areas_for_improvement,
                'general_feedback' => $validated['general_feedback'] ?? $evaluation->general_feedback,
                'goals_set' => $validated['goals_set'] ?? $evaluation->goals_set,
                'goals_achieved' => $validated['goals_achieved'] ?? $evaluation->goals_achieved,
                
                'tasks_completed' => $validated['tasks_completed'] ?? $evaluation->tasks_completed,
                'tasks_total' => $validated['tasks_total'] ?? $evaluation->tasks_total,
                'hours_logged' => $validated['hours_logged'] ?? $evaluation->hours_logged,
                'attendance_percentage' => $validated['attendance_percentage'] ?? $evaluation->attendance_percentage,
                
                'is_draft' => $validated['is_draft'] ?? $evaluation->is_draft,
                'is_shared_with_student' => $validated['is_shared_with_student'] ?? $evaluation->is_shared_with_student,
                'is_shared_with_coordinator' => $validated['is_shared_with_coordinator'] ?? $evaluation->is_shared_with_coordinator,
                'submitted_at' => ($validated['is_draft'] ?? $evaluation->is_draft) ? $evaluation->submitted_at : now(),
            ]);

            InternEvaluation::clearCache();

            return response()->json([
                'success' => true,
                'message' => $evaluation->is_draft ? 'Draft updated successfully' : 'Evaluation submitted successfully',
                'data' => [
                    'id' => $evaluation->id,
                    'overall_rating' => $evaluation->overall_rating,
                    'rating_label' => $evaluation->rating_label,
                    'is_draft' => $evaluation->is_draft,
                ],
            ]);

        } catch (\Exception $e) {
            \Log::error('Failed to update evaluation', [
                'error' => $e->getMessage(),
                'evaluation_id' => $id,
            ]);
            
            return response()->json([
                'success' => false,
                'message' => 'Failed to update evaluation',
            ], 500);
        }
    }

    /**
     * Delete evaluation
     */
    public function deleteEvaluation(Request $request, $id)
    {
        $companyId = $this->getCompanyId($request);
        
        if (!$companyId) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized',
            ], 401);
        }

        try {
            $evaluation = InternEvaluation::forCompany($companyId)->findOrFail($id);
            
            // Don't allow deleting submitted evaluations
            if (!$evaluation->is_draft) {
                return response()->json([
                    'success' => false,
                    'message' => 'Cannot delete submitted evaluations',
                ], 403);
            }

            $evaluation->delete();
            InternEvaluation::clearCache();

            return response()->json([
                'success' => true,
                'message' => 'Draft evaluation deleted successfully',
            ]);

        } catch (\Exception $e) {
            \Log::error('Failed to delete evaluation', [
                'error' => $e->getMessage(),
                'evaluation_id' => $id,
            ]);
            
            return response()->json([
                'success' => false,
                'message' => 'Failed to delete evaluation',
            ], 500);
        }
    }

    /**
     * Get evaluation statistics for company
     */
    public function getEvaluationStats(Request $request)
    {
        $companyId = $this->getCompanyId($request);
        
        if (!$companyId) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized',
            ], 401);
        }

        try {
            $stats = Cache::remember("evaluations:stats:{$companyId}", 300, function () use ($companyId) {
                $evaluations = InternEvaluation::forCompany($companyId)
                    ->where('is_draft', false)
                    ->get();

                return [
                    'total_evaluations' => $evaluations->count(),
                    'average_rating' => round($evaluations->avg('overall_rating') ?? 0, 2),
                    'rating_distribution' => [
                        'outstanding' => $evaluations->where('overall_rating', '>=', 4.5)->count(),
                        'very_good' => $evaluations->whereBetween('overall_rating', [3.5, 4.49])->count(),
                        'good' => $evaluations->whereBetween('overall_rating', [2.5, 3.49])->count(),
                        'fair' => $evaluations->whereBetween('overall_rating', [1.5, 2.49])->count(),
                        'poor' => $evaluations->where('overall_rating', '<', 1.5)->count(),
                    ],
                    'recommendation_distribution' => [
                        'highly_recommended' => $evaluations->where('recommendation_status', 'highly_recommended')->count(),
                        'recommended' => $evaluations->where('recommendation_status', 'recommended')->count(),
                        'conditional' => $evaluations->where('recommendation_status', 'conditional')->count(),
                        'not_recommended' => $evaluations->where('recommendation_status', 'not_recommended')->count(),
                    ],
                    'evaluations_by_type' => [
                        'monthly' => $evaluations->where('evaluation_type', 'monthly')->count(),
                        'final' => $evaluations->where('evaluation_type', 'final')->count(),
                        'milestone' => $evaluations->where('evaluation_type', 'milestone')->count(),
                        'ad_hoc' => $evaluations->where('evaluation_type', 'ad_hoc')->count(),
                    ],
                ];
            });

            return response()->json([
                'success' => true,
                'data' => $stats,
            ]);

        } catch (\Exception $e) {
            \Log::error('Failed to fetch evaluation stats', [
                'error' => $e->getMessage(),
                'company_id' => $companyId,
            ]);
            
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch statistics',
            ], 500);
        }
    }

    /**
     * Get evaluations for coordinator's students
     */
    public function getCoordinatorEvaluations(Request $request)
    {
        $coordinatorId = $this->getCoordinatorId($request);

        if (!$coordinatorId) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized',
            ], 401);
        }

        try {
            // Get all submitted evaluations that are shared with coordinators
            // The is_shared_with_coordinator flag controls visibility
            $evaluations = InternEvaluation::with(['student', 'companyIntern.company'])
                ->where('is_draft', false)
                ->where('is_shared_with_coordinator', true)
                ->orderBy('created_at', 'desc')
                ->get();

            \Log::info('Coordinator fetching evaluations', [
                'coordinator_id' => $coordinatorId,
                'evaluations_count' => $evaluations->count(),
                'evaluation_ids' => $evaluations->pluck('id')->toArray()
            ]);

            $data = $evaluations->map(function ($evaluation) {
                return [
                    'id' => $evaluation->id,
                    'student_id' => $evaluation->student_id,
                    'student_name' => $evaluation->student?->name ?? 'Unknown',
                    'student_course' => $evaluation->student?->course ?? '',
                    'student_section' => $evaluation->student?->section_code ?? '',
                    'company_id' => $evaluation->companyIntern?->company?->id,
                    'company_name' => $evaluation->companyIntern?->company?->name ?? 'Unknown',
                    'evaluation_type' => $evaluation->evaluation_type,
                    'evaluation_type_label' => $evaluation->evaluation_type_label,
                    'period' => $evaluation->formatted_period,
                    'overall_rating' => $evaluation->overall_rating,
                    'overall_percentage' => $evaluation->overall_percentage,
                    'rating_label' => $evaluation->rating_label,
                    'recommendation_status' => $evaluation->recommendation_status,
                    'recommendation_label' => $evaluation->recommendation_label,
                    'is_draft' => $evaluation->is_draft,
                    'created_at' => $evaluation->created_at?->format('Y-m-d H:i:s'),
                    'can_generate_report' => !$evaluation->is_draft && $evaluation->overall_rating !== null,
                    // Include nested data for detailed view
                    'student' => [
                        'id' => $evaluation->student_id,
                        'name' => $evaluation->student?->name ?? 'Unknown',
                        'course' => $evaluation->student?->course ?? '',
                        'section' => $evaluation->student?->section_code ?? '',
                    ],
                    'company' => [
                        'id' => $evaluation->companyIntern?->company?->id,
                        'name' => $evaluation->companyIntern?->company?->name ?? 'Unknown',
                    ],
                ];
            });

            return response()->json([
                'success' => true,
                'data' => $data,
            ]);

        } catch (\Exception $e) {
            \Log::error('Failed to fetch coordinator evaluations', [
                'error' => $e->getMessage(),
                'coordinator_id' => $coordinatorId,
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch evaluations',
            ], 500);
        }
    }

    /**
     * Get evaluation statistics for coordinator
     */
    public function getCoordinatorEvaluationStats(Request $request)
    {
        $coordinatorId = $this->getCoordinatorId($request);

        if (!$coordinatorId) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized',
            ], 401);
        }

        try {
            // Get all submitted evaluations that are shared with coordinators
            $evaluations = InternEvaluation::where('is_draft', false)
                ->where('is_shared_with_coordinator', true)
                ->get();

            $stats = [
                'total_evaluations' => $evaluations->count(),
                'students_with_evaluations' => $evaluations->pluck('student_id')->unique()->count(),
                'average_rating' => round($evaluations->avg('overall_rating') ?? 0, 2),
                'rating_distribution' => [
                    'outstanding' => $evaluations->where('overall_rating', '>=', 4.5)->count(),
                    'very_good' => $evaluations->whereBetween('overall_rating', [3.5, 4.49])->count(),
                    'good' => $evaluations->whereBetween('overall_rating', [2.5, 3.49])->count(),
                    'fair' => $evaluations->whereBetween('overall_rating', [1.5, 2.49])->count(),
                    'poor' => $evaluations->where('overall_rating', '<', 1.5)->count(),
                ],
                'recommendation_distribution' => [
                    'highly_recommended' => $evaluations->where('recommendation_status', 'highly_recommended')->count(),
                    'recommended' => $evaluations->where('recommendation_status', 'recommended')->count(),
                    'conditional' => $evaluations->where('recommendation_status', 'conditional')->count(),
                    'not_recommended' => $evaluations->where('recommendation_status', 'not_recommended')->count(),
                ],
            ];

            return response()->json([
                'success' => true,
                'data' => $stats,
            ]);

        } catch (\Exception $e) {
            \Log::error('Failed to fetch coordinator evaluation stats', [
                'error' => $e->getMessage(),
                'coordinator_id' => $coordinatorId,
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch statistics',
            ], 500);
        }
    }

    /**
     * Get single evaluation for coordinator
     */
    public function getCoordinatorEvaluation(Request $request, $id)
    {
        $coordinatorId = $this->getCoordinatorId($request);

        if (!$coordinatorId) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized',
            ], 401);
        }

        try {
            // Get evaluation that is shared with coordinators
            $evaluation = InternEvaluation::with(['student', 'companyIntern.company', 'evaluator'])
                ->where('is_shared_with_coordinator', true)
                ->findOrFail($id);

            return response()->json([
                'success' => true,
                'data' => [
                    'id' => $evaluation->id,
                    'student' => [
                        'id' => $evaluation->student_id,
                        'name' => $evaluation->student?->name ?? 'Unknown',
                        'email' => $evaluation->student?->email ?? '',
                        'course' => $evaluation->student?->course ?? '',
                        'section' => $evaluation->student?->section_code ?? '',
                    ],
                    'company' => [
                        'id' => $evaluation->companyIntern?->company?->id,
                        'name' => $evaluation->companyIntern?->company?->name ?? 'Unknown',
                        'code' => $evaluation->companyIntern?->company?->company_code ?? '',
                    ],
                    'evaluation_type' => $evaluation->evaluation_type,
                    'evaluation_type_label' => $evaluation->evaluation_type_label,
                    'period' => [
                        'start' => $evaluation->evaluation_period_start?->format('Y-m-d'),
                        'end' => $evaluation->evaluation_period_end?->format('Y-m-d'),
                        'formatted' => $evaluation->formatted_period,
                    ],
                    'individual_ratings' => $evaluation->individual_ratings,
                    'overall_rating' => $evaluation->overall_rating,
                    'overall_percentage' => $evaluation->overall_percentage,
                    'rating_label' => $evaluation->rating_label,
                    'recommendation_status' => $evaluation->recommendation_status,
                    'recommendation_label' => $evaluation->recommendation_label,
                    'feedback' => [
                        'strengths' => $evaluation->strengths,
                        'areas_for_improvement' => $evaluation->areas_for_improvement,
                        'general_feedback' => $evaluation->general_feedback,
                        'goals_set' => $evaluation->goals_set,
                        'goals_achieved' => $evaluation->goals_achieved,
                    ],
                    'progress' => [
                        'tasks_completed' => $evaluation->tasks_completed,
                        'tasks_total' => $evaluation->tasks_total,
                        'completion_percentage' => $evaluation->completion_percentage,
                        'hours_logged' => $evaluation->hours_logged,
                        'attendance_percentage' => $evaluation->attendance_percentage,
                    ],
                    'is_draft' => $evaluation->is_draft,
                    'is_shared_with_coordinator' => $evaluation->is_shared_with_coordinator,
                    'created_at' => $evaluation->created_at?->format('Y-m-d H:i:s'),
                    'updated_at' => $evaluation->updated_at?->format('Y-m-d H:i:s'),
                ],
            ]);

        } catch (\Exception $e) {
            \Log::error('Failed to fetch coordinator evaluation', [
                'error' => $e->getMessage(),
                'evaluation_id' => $id,
                'coordinator_id' => $coordinatorId,
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch evaluation',
            ], 500);
        }
    }

    /**
     * Helper: Get company ID from request
     */
    protected function getCompanyId(Request $request): ?int
    {
        return $request->session()->get('hti_company_id') ??
               $request->session()->get('hti_id') ??
               null;
    }

    /**
     * Helper: Get coordinator ID from request
     */
    protected function getCoordinatorId(Request $request): ?int
    {
        return $request->session()->get('coordinator_id') ??
               auth()->id() ??
               null;
    }

    /**
     * Helper: Get current user ID
     */
    protected function getCurrentUserId(Request $request): ?int
    {
        return auth()->id() ??
               $request->session()->get('hti_user_id') ??
               $request->session()->get('hti_id') ??
               null;
    }

    /**
     * HTI: Upload evaluation file to student's coordinator
     */
    public function uploadEvaluationFile(Request $request)
    {
        $companyId = $this->getCompanyId($request);
        $htiUserId = $this->getCurrentUserId($request);

        if (!$companyId || !$htiUserId) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized',
            ], 401);
        }

        try {
            $validated = $request->validate([
                'student_id' => 'required|string',
                'company_intern_id' => 'required|integer',
                'evaluation_type' => 'required|string|in:monthly,final,milestone,ad_hoc',
                'period_start' => 'nullable|date',
                'period_end' => 'nullable|date|after_or_equal:period_start',
                'description' => 'nullable|string|max:1000',
                'file' => 'required|file|max:10240|mimes:pdf,doc,docx,xls,xlsx,ppt,pptx,jpg,jpeg,png,gif,zip,rar,txt',
            ]);

            // Get the student and their coordinator
            $student = User::where('student_id', $validated['student_id'])
                ->orWhere('id', $validated['student_id'])
                ->first();

            if (!$student) {
                return response()->json([
                    'success' => false,
                    'message' => 'Student not found',
                ], 404);
            }

            // Get student's coordinator
            $coordinatorId = $student->coordinator_id;
            if (!$coordinatorId) {
                return response()->json([
                    'success' => false,
                    'message' => 'Student does not have an assigned coordinator',
                ], 400);
            }

            $file = $request->file('file');
            $originalName = $file->getClientOriginalName();
            $extension = $file->getClientOriginalExtension();
            $fileName = 'hti_eval_' . time() . '_' . uniqid() . '.' . $extension;
            $filePath = 'hti_to_coordinator/' . $companyId . '/' . $fileName;

            // Store file
            Storage::disk('public')->put($filePath, file_get_contents($file));

            // Create database record
            $htiFile = HTIToCoordinatorFile::create([
                'hti_user_id' => $htiUserId,
                'coordinator_id' => $coordinatorId,
                'student_id' => $validated['student_id'],
                'company_id' => $companyId,
                'file_name' => $fileName,
                'original_name' => $originalName,
                'file_path' => $filePath,
                'file_type' => strtolower($extension),
                'file_size' => $file->getSize(),
                'description' => $validated['description'] ?? null,
                'evaluation_type' => $validated['evaluation_type'],
                'period_start' => $validated['period_start'] ?? null,
                'period_end' => $validated['period_end'] ?? null,
                'status' => 'active',
                'is_read' => false,
            ]);

            // Create notification for coordinator
            $company = Company::find($companyId);
            $companyName = $company?->name ?? 'HTI Company';

            \App\Models\Notification::create([
                'student_id' => $coordinatorId,
                'type' => 'hti_evaluation_file',
                'title' => 'New Evaluation Document',
                'message' => $companyName . ' has submitted an evaluation document for ' . $student->name,
                'data' => [
                    'file_id' => $htiFile->id,
                    'student_id' => $validated['student_id'],
                    'student_name' => $student->name,
                    'company_id' => $companyId,
                    'company_name' => $companyName,
                    'evaluation_type' => $htiFile->evaluation_type_display,
                    'file_name' => $originalName,
                ],
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Evaluation file uploaded and sent to coordinator successfully',
                'file' => [
                    'id' => $htiFile->id,
                    'original_name' => $originalName,
                    'file_type' => strtolower($extension),
                    'file_size' => $htiFile->readable_size,
                    'description' => $validated['description'] ?? null,
                    'evaluation_type' => $htiFile->evaluation_type,
                    'evaluation_type_display' => $htiFile->evaluation_type_display,
                    'student_id' => $validated['student_id'],
                    'student_name' => $student->name,
                    'coordinator_id' => $coordinatorId,
                    'created_at' => $htiFile->created_at->format('M d, Y h:i A'),
                ],
            ]);

        } catch (\Exception $e) {
            \Log::error('Failed to upload evaluation file', [
                'error' => $e->getMessage(),
                'company_id' => $companyId,
                'hti_user_id' => $htiUserId,
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to upload file: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * HTI: Get uploaded evaluation files
     */
    public function getHTIEvaluationFiles(Request $request)
    {
        $companyId = $this->getCompanyId($request);
        $htiUserId = $this->getCurrentUserId($request);

        if (!$companyId || !$htiUserId) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized',
            ], 401);
        }

        try {
            $files = HTIToCoordinatorFile::where('hti_user_id', $htiUserId)
                ->where('company_id', $companyId)
                ->active()
                ->with(['student' => function ($query) {
                    $query->select('student_id', 'name', 'course', 'section_code');
                }, 'coordinator' => function ($query) {
                    $query->select('id', 'name');
                }])
                ->orderBy('created_at', 'desc')
                ->get();

            return response()->json([
                'success' => true,
                'files' => $files->map(function ($file) {
                    return [
                        'id' => $file->id,
                        'original_name' => $file->original_name,
                        'file_type' => $file->file_type,
                        'file_icon' => $file->file_icon,
                        'file_size' => $file->readable_size,
                        'description' => $file->description,
                        'evaluation_type' => $file->evaluation_type,
                        'evaluation_type_display' => $file->evaluation_type_display,
                        'period_start' => $file->period_start?->format('Y-m-d'),
                        'period_end' => $file->period_end?->format('Y-m-d'),
                        'student_id' => $file->student_id,
                        'student_name' => $file->student?->name ?? 'Unknown',
                        'student_course' => $file->student?->course ?? '',
                        'coordinator_id' => $file->coordinator_id,
                        'coordinator_name' => $file->coordinator?->name ?? 'Unknown',
                        'is_read' => $file->is_read,
                        'created_at' => $file->created_at->format('M d, Y h:i A'),
                    ];
                }),
            ]);

        } catch (\Exception $e) {
            \Log::error('Failed to fetch HTI evaluation files', [
                'error' => $e->getMessage(),
                'company_id' => $companyId,
                'hti_user_id' => $htiUserId,
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch files',
            ], 500);
        }
    }

    /**
     * HTI: Delete uploaded evaluation file
     */
    public function deleteEvaluationFile(Request $request, $id)
    {
        $companyId = $this->getCompanyId($request);
        $htiUserId = $this->getCurrentUserId($request);

        if (!$companyId || !$htiUserId) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized',
            ], 401);
        }

        try {
            $file = HTIToCoordinatorFile::where('id', $id)
                ->where('hti_user_id', $htiUserId)
                ->where('company_id', $companyId)
                ->first();

            if (!$file) {
                return response()->json([
                    'success' => false,
                    'message' => 'File not found',
                ], 404);
            }

            // Delete from storage
            Storage::disk('public')->delete($file->file_path);

            // Soft delete by updating status
            $file->status = 'deleted';
            $file->save();

            return response()->json([
                'success' => true,
                'message' => 'File deleted successfully',
            ]);

        } catch (\Exception $e) {
            \Log::error('Failed to delete evaluation file', [
                'error' => $e->getMessage(),
                'file_id' => $id,
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to delete file',
            ], 500);
        }
    }

    /**
     * Coordinator: Get evaluation files from HTI
     */
    public function getCoordinatorEvaluationFiles(Request $request)
    {
        $coordinatorId = $this->getCoordinatorId($request);

        if (!$coordinatorId) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized',
            ], 401);
        }

        try {
            $files = HTIToCoordinatorFile::where('coordinator_id', $coordinatorId)
                ->active()
                ->with(['student' => function ($query) {
                    $query->select('student_id', 'name', 'course', 'section_code');
                }, 'htiUser' => function ($query) {
                    $query->select('id', 'name');
                }, 'company' => function ($query) {
                    $query->select('id', 'name');
                }])
                ->orderBy('created_at', 'desc')
                ->get();

            return response()->json([
                'success' => true,
                'files' => $files->map(function ($file) {
                    return [
                        'id' => $file->id,
                        'original_name' => $file->original_name,
                        'file_type' => $file->file_type,
                        'file_icon' => $file->file_icon,
                        'file_size' => $file->readable_size,
                        'description' => $file->description,
                        'evaluation_type' => $file->evaluation_type,
                        'evaluation_type_display' => $file->evaluation_type_display,
                        'period_start' => $file->period_start?->format('Y-m-d'),
                        'period_end' => $file->period_end?->format('Y-m-d'),
                        'student_id' => $file->student_id,
                        'student_name' => $file->student?->name ?? 'Unknown',
                        'student_course' => $file->student?->course ?? '',
                        'student_section' => $file->student?->section_code ?? '',
                        'company_name' => $file->company?->name ?? 'Unknown Company',
                        'hti_name' => $file->htiUser?->name ?? 'Unknown',
                        'is_read' => $file->is_read,
                        'read_at' => $file->read_at?->format('M d, Y h:i A'),
                        'created_at' => $file->created_at->format('M d, Y h:i A'),
                    ];
                }),
            ]);

        } catch (\Exception $e) {
            \Log::error('Failed to fetch coordinator evaluation files', [
                'error' => $e->getMessage(),
                'coordinator_id' => $coordinatorId,
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch files',
            ], 500);
        }
    }

    /**
     * Coordinator: Mark evaluation file as read
     */
    public function markEvaluationFileAsRead(Request $request, $id)
    {
        $coordinatorId = $this->getCoordinatorId($request);

        if (!$coordinatorId) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized',
            ], 401);
        }

        try {
            $file = HTIToCoordinatorFile::where('id', $id)
                ->where('coordinator_id', $coordinatorId)
                ->first();

            if (!$file) {
                return response()->json([
                    'success' => false,
                    'message' => 'File not found',
                ], 404);
            }

            $file->markAsRead();

            return response()->json([
                'success' => true,
                'message' => 'File marked as read',
            ]);

        } catch (\Exception $e) {
            \Log::error('Failed to mark evaluation file as read', [
                'error' => $e->getMessage(),
                'file_id' => $id,
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to mark file as read',
            ], 500);
        }
    }

    /**
     * Coordinator: Download evaluation file
     */
    public function downloadEvaluationFile(Request $request, $id)
    {
        $coordinatorId = $this->getCoordinatorId($request);
        $htiUserId = $this->getCurrentUserId($request);

        try {
            $query = HTIToCoordinatorFile::where('id', $id)->active();

            // Coordinator can download files sent to them
            if ($coordinatorId) {
                $query->where('coordinator_id', $coordinatorId);
            }
            // HTI user can download their own files
            elseif ($htiUserId) {
                $query->where('hti_user_id', $htiUserId);
            }
            else {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized',
                ], 401);
            }

            $file = $query->first();

            if (!$file) {
                return response()->json([
                    'success' => false,
                    'message' => 'File not found',
                ], 404);
            }

            $filePath = storage_path('app/public/' . $file->file_path);

            if (!file_exists($filePath)) {
                return response()->json([
                    'success' => false,
                    'message' => 'File not found on disk',
                ], 404);
            }

            // Mark as read if downloaded by coordinator
            if ($coordinatorId && !$file->is_read) {
                $file->markAsRead();
            }

            return response()->download($filePath, $file->original_name);

        } catch (\Exception $e) {
            \Log::error('Failed to download evaluation file', [
                'error' => $e->getMessage(),
                'file_id' => $id,
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to download file',
            ], 500);
        }
    }

    /**
     * Coordinator/HTI: Preview evaluation file (inline for iframe)
     */
    public function previewEvaluationFile(Request $request, $id)
    {
        $coordinatorId = $this->getCoordinatorId($request);
        $htiUserId = $this->getCurrentUserId($request);

        try {
            $query = HTIToCoordinatorFile::where('id', $id)->active();

            // Coordinator can preview files sent to them
            if ($coordinatorId) {
                $query->where('coordinator_id', $coordinatorId);
            }
            // HTI user can preview their own files
            elseif ($htiUserId) {
                $query->where('hti_user_id', $htiUserId);
            }
            else {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized',
                ], 401);
            }

            $file = $query->first();

            if (!$file) {
                return response()->json([
                    'success' => false,
                    'message' => 'File not found',
                ], 404);
            }

            $filePath = storage_path('app/public/' . $file->file_path);

            if (!file_exists($filePath)) {
                return response()->json([
                    'success' => false,
                    'message' => 'File not found on disk',
                ], 404);
            }

            // Mark as read if previewed by coordinator
            if ($coordinatorId && !$file->is_read) {
                $file->markAsRead();
            }

            // Serve file inline for preview (not download)
            return response()->file($filePath);

        } catch (\Exception $e) {
            \Log::error('Failed to preview evaluation file', [
                'error' => $e->getMessage(),
                'file_id' => $id,
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to preview file',
            ], 500);
        }
    }

    /**
     * Coordinator: Delete evaluation file
     */
    public function deleteCoordinatorEvaluationFile(Request $request, $id)
    {
        $coordinatorId = $this->getCoordinatorId($request);

        if (!$coordinatorId) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized',
            ], 401);
        }

        try {
            $file = HTIToCoordinatorFile::where('id', $id)
                ->where('coordinator_id', $coordinatorId)
                ->first();

            if (!$file) {
                return response()->json([
                    'success' => false,
                    'message' => 'File not found',
                ], 404);
            }

            // Delete from storage
            Storage::disk('public')->delete($file->file_path);

            // Soft delete by updating status
            $file->status = 'deleted';
            $file->save();

            return response()->json([
                'success' => true,
                'message' => 'File deleted successfully',
            ]);

        } catch (\Exception $e) {
            \Log::error('Failed to delete evaluation file', [
                'error' => $e->getMessage(),
                'file_id' => $id,
                'coordinator_id' => $coordinatorId,
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to delete file: ' . $e->getMessage(),
            ], 500);
        }
    }
}
