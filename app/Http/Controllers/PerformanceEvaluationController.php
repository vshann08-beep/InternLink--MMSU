<?php

namespace App\Http\Controllers;

use App\Models\PerformanceEvaluation;
use App\Models\CompanyIntern;
use App\Models\Company;
use App\Models\User;
use App\Models\StudentEnrollment;
use App\Models\Section;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Log;
// use Barryvdh\DomPDF\Facade\Pdf; // Commented out - package not installed

class PerformanceEvaluationController extends Controller
{
    /**
     * Get all performance evaluations for the HTI company
     */
    public function getHTIEvaluations(Request $request)
    {
        $companyId = $this->getCompanyId($request);
        
        if (!$companyId) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized - No company access',
            ], 401);
        }

        try {
            $status = $request->query('status');
            $limit = min($request->query('limit', 50), 100);

            $query = PerformanceEvaluation::forCompany($companyId)
                ->with(['student', 'coordinator']);

            if ($status) {
                $query->byStatus($status);
            }

            $evaluations = $query->orderBy('created_at', 'desc')
                ->limit($limit)
                ->get();

            return response()->json([
                'success' => true,
                'data' => $evaluations->map(function ($evaluation) {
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
                        'status_label' => $evaluation->status_label,
                        'status_color' => $evaluation->status_color,
                        'evaluated_by' => $evaluation->evaluated_by_name,
                        'evaluation_date' => $evaluation->evaluation_date?->format('M d, Y'),
                        'coordinator_name' => $evaluation->coordinator?->name ?? 'Not Assigned',
                        'pdf_file_path' => $evaluation->pdf_file_path,
                        'created_at' => $evaluation->created_at->toISOString(),
                        'submitted_at' => $evaluation->submitted_at?->toISOString(),
                    ];
                }),
                'total_count' => $evaluations->count(),
            ]);

        } catch (\Exception $e) {
            Log::error('Failed to fetch HTI performance evaluations', [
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
     * Get performance evaluations for coordinator (routed to them)
     */
    public function getCoordinatorEvaluations(Request $request)
    {
        $coordinatorId = $request->session()->get('coordinator_id') ?? auth()->id();
        $department = $request->session()->get('coordinator_department') ?? null;
        
        if (!$coordinatorId) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized',
            ], 401);
        }

        try {
            $status = $request->query('status');
            $limit = min($request->query('limit', 50), 100);

            $query = PerformanceEvaluation::where(function ($q) use ($coordinatorId, $department) {
                $q->where('coordinator_id', $coordinatorId);
                if ($department) {
                    $q->orWhere('department', $department);
                }
            })
            ->notDraft()
            ->with(['student', 'company']);

            if ($status) {
                $query->byStatus($status);
            }

            $evaluations = $query->orderBy('created_at', 'desc')
                ->limit($limit)
                ->get();

            return response()->json([
                'success' => true,
                'data' => $evaluations->map(function ($evaluation) {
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
                        'status_label' => $evaluation->status_label,
                        'status_color' => $evaluation->status_color,
                        'evaluated_by' => $evaluation->evaluated_by_name,
                        'evaluated_by_position' => $evaluation->evaluated_by_position,
                        'evaluation_date' => $evaluation->evaluation_date?->format('M d, Y'),
                        'comments_remarks' => $evaluation->comments_remarks,
                        'pdf_file_path' => $evaluation->pdf_file_path,
                        'pdf_file_url' => $evaluation->pdf_file_path ? Storage::url($evaluation->pdf_file_path) : null,
                        'criteria' => $evaluation->criteria_with_weights,
                        'created_at' => $evaluation->created_at->toISOString(),
                        'submitted_at' => $evaluation->submitted_at?->toISOString(),
                        'reviewed_at' => $evaluation->reviewed_at?->toISOString(),
                    ];
                }),
                'total_count' => $evaluations->count(),
            ]);

        } catch (\Exception $e) {
            Log::error('Failed to fetch coordinator performance evaluations', [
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
     * Get interns available for performance evaluation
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
                ->active()
                ->with(['user.section.department', 'progress', 'company'])
                ->get();

            $data = $interns->map(function ($intern) {
                $student = $intern->user;
                $existingEvaluation = PerformanceEvaluation::where('company_intern_id', $intern->id)
                    ->whereIn('status', ['draft', 'submitted'])
                    ->first();

                // Get enrollment data as fallback
                $enrollment = null;
                if ($student) {
                    $enrollment = StudentEnrollment::where('user_id', $student->id)
                        ->with(['section', 'section.department'])
                        ->first();
                }

                // Debug logging
                Log::debug('Student data check', [
                    'student_name' => $student?->name,
                    'user_student_id' => $student?->student_id,
                    'user_course' => $student?->course,
                    'intern_student_id' => $intern->student_id,
                    'has_section' => !is_null($student?->section),
                    'section_name' => $student?->section?->name,
                    'has_enrollment' => !is_null($enrollment),
                    'enrollment_section_name' => $enrollment?->section?->name,
                ]);

                // Get department from user, section, or enrollment
                $department = $student?->department;
                if (empty($department) && $student?->section?->department) {
                    $department = $student->section->department->name;
                }
                if (empty($department) && $enrollment?->section?->department) {
                    $department = $enrollment->section->department->name;
                }
                $department = $department ?: 'Information Technology';

                // Get course from user, section name, or enrollment
                $course = $student?->course;
                if (empty($course) && $student?->section?->name) {
                    $course = $student->section->name;
                }
                if (empty($course) && $enrollment?->section?->name) {
                    $course = $enrollment->section->name;
                }

                // Get student ID number - try multiple sources
                $studentIdNumber = $student?->student_id;
                if (empty($studentIdNumber)) {
                    $studentIdNumber = $intern->student_id;
                }
                if (empty($studentIdNumber) && $student?->email) {
                    // Extract from email (e.g., 2023-12345@mmsu.edu.ph)
                    preg_match('/(\d{4}-\d{5})/', $student->email, $matches);
                    $studentIdNumber = $matches[1] ?? '';
                }

                // Check if student profile is complete
                $hasCompleteProfile = !empty($studentIdNumber) && 
                                     !empty($course) && 
                                     !empty($department);

                return [
                    'id' => $intern->id,
                    'student_id' => $student?->id,
                    'student_id_number' => $studentIdNumber ?: '',
                    'student_name' => $student?->name ?? $intern->student_name ?? 'Unknown',
                    'email' => $student?->email ?? $intern->student_email ?? '',
                    'course' => $course ?: '',
                    'department' => $department,
                    'section_code' => $student?->section?->code ?? $student?->section_code ?? 'N/A',
                    'position' => $intern->position,
                    'department_assignment' => $intern->department,
                    'start_date' => $intern->start_date?->format('Y-m-d'),
                    'end_date' => $intern->end_date?->format('Y-m-d'),
                    'coordinator_id' => $student?->coordinator_id,
                    'coordinator_name' => $student?->coordinator?->name ?? 'Not Assigned',
                    'total_hours' => $intern->progress?->total_hours_worked ?? 0,
                    'company_name' => $intern->company?->name ?? '',
                    'company_address' => $intern->company?->address ?? '',
                    'has_existing_evaluation' => !is_null($existingEvaluation),
                    'existing_evaluation_id' => $existingEvaluation?->id,
                    'existing_evaluation_status' => $existingEvaluation?->status,
                    'has_complete_profile' => $hasCompleteProfile,
                    'profile_missing_fields' => $hasCompleteProfile ? [] : array_filter([
                        empty($studentIdNumber) ? 'Student ID' : null,
                        empty($course) ? 'Course/Program' : null,
                        empty($department) ? 'Department' : null,
                    ]),
                ];
            });

            return response()->json([
                'success' => true,
                'data' => $data,
                'total_count' => $data->count(),
            ]);

        } catch (\Exception $e) {
            Log::error('Failed to fetch interns for evaluation', [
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
     * Create a new performance evaluation (draft)
     */
    public function create(Request $request)
    {
        $companyId = $this->getCompanyId($request);
        $evaluatorId = $this->getCurrentUserId($request);

        if (!$companyId || !$evaluatorId) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized',
            ], 401);
        }

        try {
            $validated = $request->validate([
                'company_intern_id' => 'required|exists:company_interns,id',
                'trainee_name' => 'required|string|max:255',
                'student_id_number' => 'required|string|max:50',
                'course' => 'required|string|max:255',
                'department' => 'required|string|max:255',
                'cooperating_agency' => 'required|string|max:255',
                'agency_address' => 'nullable|string|max:500',
                'division_assigned' => 'nullable|string|max:255',
                'field_of_training' => 'nullable|string|max:255',
                'training_start_date' => 'required|date',
                'training_end_date' => 'required|date|after_or_equal:training_start_date',
                'total_hours_rendered' => 'required|integer|min:0',
                'quality_of_work_rating' => 'required|integer|min:0|max:20',
                'quantity_of_work_rating' => 'required|integer|min:0|max:20',
                'dependability_rating' => 'required|integer|min:0|max:10',
                'judgment_rating' => 'required|integer|min:0|max:10',
                'cooperation_rating' => 'required|integer|min:0|max:10',
                'attendance_rating' => 'required|integer|min:0|max:10',
                'courtesy_rating' => 'required|integer|min:0|max:10',
                'safety_rating' => 'required|integer|min:0|max:10',
                'comments_remarks' => 'nullable|string|max:2000',
                'evaluated_by_name' => 'required|string|max:255',
                'evaluated_by_position' => 'nullable|string|max:255',
                'evaluation_date' => 'required|date',
                'save_as_draft' => 'boolean',
            ]);

            // Get company intern and student
            $companyIntern = CompanyIntern::with('user')->find($validated['company_intern_id']);
            if (!$companyIntern || $companyIntern->company_id != $companyId) {
                return response()->json([
                    'success' => false,
                    'message' => 'Invalid company intern',
                ], 400);
            }

            $student = $companyIntern->user;
            $studentId = $student?->id;
            $coordinatorId = $student?->coordinator_id;

            // Check if student already has a non-draft evaluation from this company
            $existingEvaluation = PerformanceEvaluation::forCompany($companyId)
                ->where('student_id', $studentId)
                ->where('status', '!=', 'draft')
                ->first();

            if ($existingEvaluation) {
                return response()->json([
                    'success' => false,
                    'message' => 'This student has already been evaluated. You cannot create multiple evaluations for the same student.',
                    'existing_evaluation_id' => $existingEvaluation->id,
                    'existing_evaluation_status' => $existingEvaluation->status,
                ], 409);
            }

            // Calculate overall rating
            $overallRating = (
                ($validated['quality_of_work_rating'] * 0.20) +
                ($validated['quantity_of_work_rating'] * 0.20) +
                ($validated['dependability_rating'] * 0.10) +
                ($validated['judgment_rating'] * 0.10) +
                ($validated['cooperation_rating'] * 0.10) +
                ($validated['attendance_rating'] * 0.10) +
                ($validated['courtesy_rating'] * 0.10) +
                ($validated['safety_rating'] * 0.10)
            );

            $evaluation = PerformanceEvaluation::create([
                'student_id' => $student?->id,
                'company_intern_id' => $validated['company_intern_id'],
                'company_id' => $companyId,
                'evaluator_id' => $evaluatorId,
                'coordinator_id' => $coordinatorId,
                'trainee_name' => $validated['trainee_name'],
                'student_id_number' => $validated['student_id_number'],
                'course' => $validated['course'],
                'department' => $validated['department'],
                'cooperating_agency' => $validated['cooperating_agency'],
                'agency_address' => $validated['agency_address'] ?? null,
                'division_assigned' => $validated['division_assigned'] ?? null,
                'field_of_training' => $validated['field_of_training'] ?? null,
                'training_start_date' => $validated['training_start_date'],
                'training_end_date' => $validated['training_end_date'],
                'total_hours_rendered' => $validated['total_hours_rendered'],
                'quality_of_work_rating' => $validated['quality_of_work_rating'],
                'quantity_of_work_rating' => $validated['quantity_of_work_rating'],
                'dependability_rating' => $validated['dependability_rating'],
                'judgment_rating' => $validated['judgment_rating'],
                'cooperation_rating' => $validated['cooperation_rating'],
                'attendance_rating' => $validated['attendance_rating'],
                'courtesy_rating' => $validated['courtesy_rating'],
                'safety_rating' => $validated['safety_rating'],
                'overall_rating' => round($overallRating, 2),
                'overall_percentage' => round($overallRating, 2),
                'comments_remarks' => $validated['comments_remarks'] ?? null,
                'evaluated_by_name' => $validated['evaluated_by_name'],
                'evaluated_by_position' => $validated['evaluated_by_position'] ?? null,
                'evaluation_date' => $validated['evaluation_date'],
                'status' => ($validated['save_as_draft'] ?? false) ? 'draft' : 'submitted',
                'submitted_at' => ($validated['save_as_draft'] ?? false) ? null : now(),
            ]);

            // Generate PDF if not draft (optional - may fail if DomPDF not installed)
            if (!($validated['save_as_draft'] ?? false)) {
                try {
                    if (class_exists('Barryvdh\DomPDF\Facade\Pdf')) {
                        $this->generateAndSavePDF($evaluation);
                    }
                } catch (\Exception $e) {
                    Log::warning('PDF generation skipped', [
                        'evaluation_id' => $evaluation->id,
                        'error' => $e->getMessage(),
                    ]);
                }
                $this->notifyCoordinator($evaluation);
            }

            Log::info('Performance evaluation created', [
                'evaluation_id' => $evaluation->id,
                'company_id' => $companyId,
                'student_id' => $student?->id,
                'is_draft' => $validated['save_as_draft'] ?? false,
            ]);

            return response()->json([
                'success' => true,
                'message' => ($validated['save_as_draft'] ?? false) ? 'Draft saved successfully' : 'Evaluation submitted successfully',
                'data' => [
                    'id' => $evaluation->id,
                    'status' => $evaluation->status,
                    'overall_rating' => $evaluation->overall_rating,
                    'performance_level' => $evaluation->performance_level,
                ],
            ]);

        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Validation failed',
                'errors' => $e->errors(),
            ], 422);
        } catch (\Exception $e) {
            Log::error('Failed to create performance evaluation', [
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
     * Update a performance evaluation
     */
    public function update(Request $request, $id)
    {
        $companyId = $this->getCompanyId($request);
        
        if (!$companyId) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized',
            ], 401);
        }

        try {
            $evaluation = PerformanceEvaluation::forCompany($companyId)
                ->where('id', $id)
                ->first();

            if (!$evaluation) {
                return response()->json([
                    'success' => false,
                    'message' => 'Evaluation not found',
                ], 404);
            }

            // Allow editing if:
            // 1. It's a draft, OR
            // 2. It's submitted/reviewed/approved and the company owns it
            $canEdit = ($evaluation->status === 'draft') || 
                       (in_array($evaluation->status, ['submitted', 'reviewed', 'approved']) && 
                        $evaluation->company_id == $companyId);

            if (!$canEdit) {
                return response()->json([
                    'success' => false,
                    'message' => 'You do not have permission to edit this evaluation',
                ], 403);
            }

            $validated = $request->validate([
                'trainee_name' => 'sometimes|string|max:255',
                'student_id_number' => 'sometimes|string|max:50',
                'course' => 'sometimes|string|max:255',
                'department' => 'sometimes|string|max:255',
                'cooperating_agency' => 'sometimes|string|max:255',
                'agency_address' => 'nullable|string|max:500',
                'division_assigned' => 'nullable|string|max:255',
                'field_of_training' => 'nullable|string|max:255',
                'training_start_date' => 'sometimes|date',
                'training_end_date' => 'sometimes|date|after_or_equal:training_start_date',
                'total_hours_rendered' => 'sometimes|integer|min:0',
                'quality_of_work_rating' => 'sometimes|integer|min:0|max:20',
                'quantity_of_work_rating' => 'sometimes|integer|min:0|max:20',
                'dependability_rating' => 'sometimes|integer|min:0|max:10',
                'judgment_rating' => 'sometimes|integer|min:0|max:10',
                'cooperation_rating' => 'sometimes|integer|min:0|max:10',
                'attendance_rating' => 'sometimes|integer|min:0|max:10',
                'courtesy_rating' => 'sometimes|integer|min:0|max:10',
                'safety_rating' => 'sometimes|integer|min:0|max:10',
                'comments_remarks' => 'nullable|string|max:2000',
                'evaluated_by_name' => 'sometimes|string|max:255',
                'evaluated_by_position' => 'nullable|string|max:255',
                'evaluation_date' => 'sometimes|date',
                'submit_now' => 'boolean',
            ]);

            // Recalculate overall rating if ratings are updated
            if (isset($validated['quality_of_work_rating']) || 
                isset($validated['quantity_of_work_rating']) ||
                isset($validated['dependability_rating']) ||
                isset($validated['judgment_rating']) ||
                isset($validated['cooperation_rating']) ||
                isset($validated['attendance_rating']) ||
                isset($validated['courtesy_rating']) ||
                isset($validated['safety_rating'])) {
                
                $overallRating = (
                    (($validated['quality_of_work_rating'] ?? $evaluation->quality_of_work_rating) * 0.20) +
                    (($validated['quantity_of_work_rating'] ?? $evaluation->quantity_of_work_rating) * 0.20) +
                    (($validated['dependability_rating'] ?? $evaluation->dependability_rating) * 0.10) +
                    (($validated['judgment_rating'] ?? $evaluation->judgment_rating) * 0.10) +
                    (($validated['cooperation_rating'] ?? $evaluation->cooperation_rating) * 0.10) +
                    (($validated['attendance_rating'] ?? $evaluation->attendance_rating) * 0.10) +
                    (($validated['courtesy_rating'] ?? $evaluation->courtesy_rating) * 0.10) +
                    (($validated['safety_rating'] ?? $evaluation->safety_rating) * 0.10)
                );
                
                $validated['overall_rating'] = round($overallRating, 2);
                $validated['overall_percentage'] = round($overallRating, 2);
            }

            $evaluation->update($validated);

            // Submit if requested (PDF generation optional if DomPDF not installed)
            if (($validated['submit_now'] ?? false)) {
                $evaluation->submit();
                try {
                    if (class_exists('Barryvdh\DomPDF\Facade\Pdf')) {
                        $this->generateAndSavePDF($evaluation);
                    }
                } catch (\Exception $e) {
                    Log::warning('PDF generation skipped', [
                        'evaluation_id' => $evaluation->id,
                        'error' => $e->getMessage(),
                    ]);
                }
                $this->notifyCoordinator($evaluation);
            }

            return response()->json([
                'success' => true,
                'message' => ($validated['submit_now'] ?? false) ? 'Evaluation submitted successfully' : 'Evaluation updated successfully',
                'data' => [
                    'id' => $evaluation->id,
                    'status' => $evaluation->status,
                    'overall_rating' => $evaluation->overall_rating,
                    'performance_level' => $evaluation->performance_level,
                ],
            ]);

        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Validation failed',
                'errors' => $e->errors(),
            ], 422);
        } catch (\Exception $e) {
            Log::error('Failed to update performance evaluation', [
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
     * Get single evaluation details
     */
    public function show(Request $request, $id)
    {
        $companyId = $this->getCompanyId($request);
        $user = $request->user();
        $isCoordinator = $user?->role === 'coordinator';
        
        // For HTI users, check company ID; coordinators can access without company ID
        if (!$companyId && !$isCoordinator) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized',
            ], 401);
        }

        try {
            // Build query based on user type
            $query = PerformanceEvaluation::query()->with(['student', 'company', 'coordinator']);
            
            // If HTI user, filter by company
            if ($companyId) {
                $query->forCompany($companyId);
            }
            
            // If coordinator, filter by their department
            if ($isCoordinator) {
                $query->whereHas('student', function ($q) use ($user) {
                    $q->where('department', $user->department);
                });
            }
            
            $evaluation = $query->where('id', $id)->first();

            if (!$evaluation) {
                return response()->json([
                    'success' => false,
                    'message' => 'Evaluation not found',
                ], 404);
            }

            return response()->json([
                'success' => true,
                'data' => [
                    'id' => $evaluation->id,
                    'trainee_name' => $evaluation->trainee_name,
                    'student_id_number' => $evaluation->student_id_number,
                    'course' => $evaluation->course,
                    'department' => $evaluation->department,
                    'cooperating_agency' => $evaluation->cooperating_agency,
                    'agency_address' => $evaluation->agency_address,
                    'division_assigned' => $evaluation->division_assigned,
                    'field_of_training' => $evaluation->field_of_training,
                    'training_start_date' => $evaluation->training_start_date?->format('Y-m-d'),
                    'training_end_date' => $evaluation->training_end_date?->format('Y-m-d'),
                    'total_hours_rendered' => $evaluation->total_hours_rendered,
                    'criteria' => $evaluation->criteria_with_weights,
                    'criteria_ratings' => [
                        'quality_of_work' => (int) $evaluation->quality_work,
                        'quantity_of_work' => (int) $evaluation->quantity_work,
                        'dependability' => (int) $evaluation->dependability,
                        'attendance' => (int) $evaluation->attendance,
                        'cooperation' => (int) $evaluation->cooperation,
                        'judgment' => (int) $evaluation->judgment,
                        'initiative' => (int) $evaluation->initiative,
                        'personality' => (int) $evaluation->personality,
                        'safety' => (int) $evaluation->safety,
                    ],
                    'overall_rating' => (float) $evaluation->overall_rating,
                    'overall_percentage' => (float) $evaluation->overall_percentage,
                    'performance_level' => $evaluation->performance_level,
                    'rating_color' => $evaluation->rating_color,
                    'comments_remarks' => $evaluation->comments_remarks,
                    'evaluated_by_name' => $evaluation->evaluated_by_name,
                    'evaluated_by_position' => $evaluation->evaluated_by_position,
                    'evaluation_date' => $evaluation->evaluation_date?->format('Y-m-d'),
                    'status' => $evaluation->status,
                    'pdf_file_path' => $evaluation->pdf_file_path,
                    'pdf_file_url' => $evaluation->pdf_file_path ? Storage::url($evaluation->pdf_file_path) : null,
                    'coordinator' => $evaluation->coordinator ? [
                        'id' => $evaluation->coordinator->id,
                        'name' => $evaluation->coordinator->name,
                        'email' => $evaluation->coordinator->email,
                    ] : null,
                    'created_at' => $evaluation->created_at->toISOString(),
                    'submitted_at' => $evaluation->submitted_at?->toISOString(),
                ],
            ]);

        } catch (\Exception $e) {
            Log::error('Failed to fetch evaluation details', [
                'error' => $e->getMessage(),
                'evaluation_id' => $id,
            ]);
            
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch evaluation',
            ], 500);
        }
    }

    /**
     * Delete a performance evaluation
     */
    public function delete(Request $request, $id)
    {
        $companyId = $this->getCompanyId($request);
        
        if (!$companyId) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized',
            ], 401);
        }

        try {
            $evaluation = PerformanceEvaluation::forCompany($companyId)
                ->where('id', $id)
                ->first();

            if (!$evaluation) {
                return response()->json([
                    'success' => false,
                    'message' => 'Evaluation not found',
                ], 404);
            }

            // Only allow deletion of drafts
            if ($evaluation->status !== 'draft') {
                return response()->json([
                    'success' => false,
                    'message' => 'Cannot delete submitted evaluation',
                ], 403);
            }

            // Delete PDF file if exists
            if ($evaluation->pdf_file_path && Storage::exists($evaluation->pdf_file_path)) {
                Storage::delete($evaluation->pdf_file_path);
            }

            $evaluation->delete();

            return response()->json([
                'success' => true,
                'message' => 'Evaluation deleted successfully',
            ]);

        } catch (\Exception $e) {
            Log::error('Failed to delete performance evaluation', [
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
     * Generate and save PDF for evaluation
     */
    protected function generateAndSavePDF(PerformanceEvaluation $evaluation): void
    {
        try {
            // Check if DomPDF is installed
            if (!class_exists('Barryvdh\\DomPDF\\Facade\\Pdf')) {
                Log::info('DomPDF not installed - skipping PDF generation', [
                    'evaluation_id' => $evaluation->id,
                ]);
                return;
            }
            
            $company = Company::find($evaluation->company_id);
            
            $data = [
                'evaluation' => $evaluation,
                'company' => $company,
                'criteria' => $evaluation->criteria_with_weights,
                'formatted_date' => now()->format('F d, Y'),
            ];

            $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('pdfs.performance-evaluation', $data);
            $pdf->setPaper('legal', 'portrait');

            $fileName = "performance_evaluation_{$evaluation->id}_" . time() . '.pdf';
            $filePath = "performance_evaluations/{$evaluation->company_id}/{$fileName}";

            Storage::makeDirectory("performance_evaluations/{$evaluation->company_id}");
            Storage::put($filePath, $pdf->output());

            $evaluation->pdf_file_path = $filePath;
            $evaluation->save();

            Log::info('Performance evaluation PDF generated', [
                'evaluation_id' => $evaluation->id,
                'file_path' => $filePath,
            ]);

        } catch (\Exception $e) {
            Log::error('Failed to generate PDF', [
                'error' => $e->getMessage(),
                'evaluation_id' => $evaluation->id,
            ]);
        }
    }

    /**
     * Notify coordinator about new evaluation
     */
    protected function notifyCoordinator(PerformanceEvaluation $evaluation): void
    {
        try {
            if (!$evaluation->coordinator_id) {
                return;
            }

            $company = Company::find($evaluation->company_id);

            \App\Models\Notification::create([
                'student_id' => $evaluation->coordinator_id,
                'type' => 'performance_evaluation_submitted',
                'title' => 'New Performance Evaluation',
                'message' => "{$company?->name} has submitted a performance evaluation for {$evaluation->trainee_name}",
                'data' => [
                    'evaluation_id' => $evaluation->id,
                    'student_id' => $evaluation->student_id,
                    'student_name' => $evaluation->trainee_name,
                    'company_id' => $evaluation->company_id,
                    'company_name' => $company?->name ?? 'Unknown Company',
                    'overall_rating' => $evaluation->overall_rating,
                    'performance_level' => $evaluation->performance_level,
                ],
            ]);

            Log::info('Coordinator notified about performance evaluation', [
                'evaluation_id' => $evaluation->id,
                'coordinator_id' => $evaluation->coordinator_id,
            ]);

        } catch (\Exception $e) {
            Log::error('Failed to notify coordinator', [
                'error' => $e->getMessage(),
                'evaluation_id' => $evaluation->id,
            ]);
        }
    }

    /**
     * Download evaluation PDF
     */
    public function downloadPDF(Request $request, $id)
    {
        $companyId = $this->getCompanyId($request);
        $coordinatorId = $request->session()->get('coordinator_id') ?? auth()->id();
        
        try {
            $query = PerformanceEvaluation::where('id', $id);
            
            if ($companyId) {
                $query->forCompany($companyId);
            } elseif ($coordinatorId) {
                $query->forCoordinator($coordinatorId);
            } else {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized',
                ], 401);
            }

            $evaluation = $query->first();

            if (!$evaluation) {
                return response()->json([
                    'success' => false,
                    'message' => 'Evaluation not found',
                ], 404);
            }

            if (!$evaluation->pdf_file_path || !Storage::exists($evaluation->pdf_file_path)) {
                // Generate PDF on the fly (if DomPDF is available)
                if (class_exists('Barryvdh\\DomPDF\\Facade\\Pdf')) {
                    $this->generateAndSavePDF($evaluation);
                    $evaluation->refresh();
                } else {
                    return response()->json([
                        'success' => false,
                        'message' => 'PDF not available. PDF generation requires barryvdh/laravel-dompdf package.',
                    ], 503);
                }
            }

            if ($evaluation->pdf_file_path && Storage::exists($evaluation->pdf_file_path)) {
                return Storage::download($evaluation->pdf_file_path, "Performance_Evaluation_{$evaluation->trainee_name}.pdf");
            }

            return response()->json([
                'success' => false,
                'message' => 'PDF not available',
            ], 404);

        } catch (\Exception $e) {
            Log::error('Failed to download PDF', [
                'error' => $e->getMessage(),
                'evaluation_id' => $id,
            ]);
            
            return response()->json([
                'success' => false,
                'message' => 'Failed to download PDF',
            ], 500);
        }
    }

    /**
     * Download blank evaluation template
     */
    public function downloadBlankTemplate(Request $request)
    {
        try {
            $blankEvaluation = new PerformanceEvaluation([
                'trainee_name' => '_______________________',
                'student_id_number' => '_______________',
                'course' => '_______________',
                'department' => 'DEPARTMENT OF INFORMATION TECHNOLOGY',
                'cooperating_agency' => '_______________________',
                'agency_address' => '_______________________',
                'division_assigned' => '_______________',
                'field_of_training' => '_______________',
                'training_start_date' => null,
                'training_end_date' => null,
                'total_hours_rendered' => '_______',
                'quality_of_work_rating' => '___',
                'quantity_of_work_rating' => '___',
                'dependability_rating' => '___',
                'judgment_rating' => '___',
                'cooperation_rating' => '___',
                'attendance_rating' => '___',
                'courtesy_rating' => '___',
                'safety_rating' => '___',
                'overall_percentage' => '_______',
                'comments_remarks' => '',
                'evaluated_by_name' => '_______________________',
                'evaluated_by_position' => '_______________',
                'evaluation_date' => now(),
                'status' => 'blank_template',
            ]);

            // Check if DomPDF is installed
            if (!class_exists('Barryvdh\\DomPDF\\Facade\\Pdf')) {
                return response()->json([
                    'success' => false,
                    'message' => 'PDF generation not available. Please install barryvdh/laravel-dompdf package.',
                ], 503);
            }
            
            $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('pdfs.performance-evaluation', [
                'evaluation' => $blankEvaluation,
                'isBlankTemplate' => true,
            ]);

            $pdf->setPaper('legal', 'portrait');

            return $pdf->download('MMSU_Performance_Evaluation_Sheet_Blank.pdf');

        } catch (\Exception $e) {
            Log::error('Failed to generate blank template', [
                'error' => $e->getMessage(),
            ]);
            
            return response()->json([
                'success' => false,
                'message' => 'Failed to generate blank template',
            ], 500);
        }
    }

    /**
     * Get evaluation statistics for HTI
     */
    public function getStats(Request $request)
    {
        $companyId = $this->getCompanyId($request);
        
        if (!$companyId) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized',
            ], 401);
        }

        try {
            $stats = [
                'total_evaluations' => PerformanceEvaluation::forCompany($companyId)->count(),
                'draft_count' => PerformanceEvaluation::forCompany($companyId)->draft()->count(),
                'submitted_count' => PerformanceEvaluation::forCompany($companyId)->submitted()->count(),
                'reviewed_count' => PerformanceEvaluation::forCompany($companyId)->reviewed()->count(),
                'approved_count' => PerformanceEvaluation::forCompany($companyId)->approved()->count(),
                'average_rating' => PerformanceEvaluation::forCompany($companyId)->notDraft()->avg('overall_rating') ?? 0,
                'performance_distribution' => [
                    'outstanding' => PerformanceEvaluation::forCompany($companyId)->notDraft()->where('overall_rating', '>=', 90)->count(),
                    'very_satisfactory' => PerformanceEvaluation::forCompany($companyId)->notDraft()->whereBetween('overall_rating', [80, 89.99])->count(),
                    'satisfactory' => PerformanceEvaluation::forCompany($companyId)->notDraft()->whereBetween('overall_rating', [70, 79.99])->count(),
                    'fair' => PerformanceEvaluation::forCompany($companyId)->notDraft()->whereBetween('overall_rating', [60, 69.99])->count(),
                    'needs_improvement' => PerformanceEvaluation::forCompany($companyId)->notDraft()->where('overall_rating', '<', 60)->count(),
                ],
            ];

            return response()->json([
                'success' => true,
                'data' => $stats,
            ]);

        } catch (\Exception $e) {
            Log::error('Failed to fetch evaluation stats', [
                'error' => $e->getMessage(),
                'company_id' => $companyId,
            ]);
            
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch stats',
            ], 500);
        }
    }

    /**
     * Mark evaluation as reviewed (coordinator action)
     */
    public function markAsReviewed(Request $request, $id)
    {
        $coordinatorId = $request->session()->get('coordinator_id') ?? auth()->id();
        
        if (!$coordinatorId) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized',
            ], 401);
        }

        try {
            $evaluation = PerformanceEvaluation::where('id', $id)
                ->where(function ($q) use ($coordinatorId) {
                    $q->where('coordinator_id', $coordinatorId);
                })
                ->first();

            if (!$evaluation) {
                return response()->json([
                    'success' => false,
                    'message' => 'Evaluation not found',
                ], 404);
            }

            $evaluation->markAsReviewed();

            return response()->json([
                'success' => true,
                'message' => 'Evaluation marked as reviewed',
            ]);

        } catch (\Exception $e) {
            Log::error('Failed to mark evaluation as reviewed', [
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
     * Mark evaluation as approved (coordinator action)
     */
    public function markAsApproved(Request $request, $id)
    {
        $coordinatorId = $request->session()->get('coordinator_id') ?? auth()->id();
        
        if (!$coordinatorId) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized',
            ], 401);
        }

        try {
            $evaluation = PerformanceEvaluation::where('id', $id)
                ->where(function ($q) use ($coordinatorId) {
                    $q->where('coordinator_id', $coordinatorId);
                })
                ->first();

            if (!$evaluation) {
                return response()->json([
                    'success' => false,
                    'message' => 'Evaluation not found',
                ], 404);
            }

            $evaluation->markAsApproved();

            return response()->json([
                'success' => true,
                'message' => 'Evaluation approved',
            ]);

        } catch (\Exception $e) {
            Log::error('Failed to approve evaluation', [
                'error' => $e->getMessage(),
                'evaluation_id' => $id,
            ]);
            
            return response()->json([
                'success' => false,
                'message' => 'Failed to approve evaluation',
            ], 500);
        }
    }

    /**
     * Helper: Get company ID from request
     */
    protected function getCompanyId(Request $request): ?int
    {
        return $request->session()->get('hti_company_id') ??
               $request->session()->get('company_id') ??
               auth()->user()?->company_id ??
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
}
