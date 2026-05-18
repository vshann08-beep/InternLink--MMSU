<?php

namespace App\Http\Controllers;

use App\Models\CompanyRecommendation;
use App\Models\Company;
use App\Models\Notification;
use App\Models\User;
use App\Models\Application;
use App\Models\CompanyIntern;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class RecommendationController extends Controller
{
    /**
     * Get all recommendations made by the authenticated coordinator
     */
    public function getCoordinatorRecommendations(Request $request)
    {
        $coordinatorId = $request->session()->get('coordinator_id') ?? auth()->id();
        
        if (!$coordinatorId) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        try {
            $recommendations = CompanyRecommendation::with(['student', 'company'])
                ->fromCoordinator($coordinatorId)
                ->orderBy('created_at', 'desc')
                ->get()
                ->map(function ($rec) {
                    return [
                        'id' => $rec->id,
                        'student' => [
                            'id' => $rec->student?->id,
                            'name' => $rec->student?->name ?? 'Unknown',
                            'student_id' => $rec->student_id,
                            'email' => $rec->student?->email,
                        ],
                        'company' => [
                            'id' => $rec->company?->id,
                            'name' => $rec->company?->name ?? 'Unknown',
                            'industry' => $rec->company?->industry,
                            'address' => $rec->company?->address,
                        ],
                        'position' => $rec->position,
                        'message' => $rec->message,
                        'status' => $rec->status,
                        'rejection_reason' => $rec->rejection_reason,
                        'created_at' => $rec->created_at->toISOString(),
                        'responded_at' => $rec->responded_at?->toISOString(),
                        'formatted_date' => $rec->formatted_date,
                        'formatted_response_date' => $rec->formatted_response_date,
                    ];
                });

            return response()->json([
                'success' => true,
                'recommendations' => $recommendations,
            ]);
        } catch (\Exception $e) {
            \Log::error('Error fetching coordinator recommendations: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch recommendations',
                'recommendations' => [],
            ], 500);
        }
    }

    /**
     * Get all recommendations for the authenticated student
     */
    public function getStudentRecommendations(Request $request)
    {
        $studentId = $request->session()->get('student_id');
        
        if (!$studentId) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        try {
            $cacheKey = "student_recommendations_{$studentId}";
            $recommendations = Cache::remember($cacheKey, 300, function () use ($studentId) {
                return CompanyRecommendation::with(['coordinator', 'company'])
                    ->forStudent($studentId)
                    ->orderBy('created_at', 'desc')
                    ->get()
                    ->map(function ($rec) {
                        return [
                            'id' => $rec->id,
                            'coordinator' => [
                                'id' => $rec->coordinator?->id,
                                'name' => $rec->coordinator?->name ?? 'Unknown',
                                'email' => $rec->coordinator?->email,
                            ],
                            'company' => [
                                'id' => $rec->company?->id,
                                'name' => $rec->company?->name ?? 'Unknown',
                                'industry' => $rec->company?->industry,
                                'address' => $rec->company?->address,
                                'description' => $rec->company?->description,
                                'website' => $rec->company?->website,
                                'phone' => $rec->company?->phone,
                                'available_slots' => $rec->company?->available_slots,
                                'total_slots' => $rec->company?->total_slots,
                            ],
                            'position' => $rec->position,
                            'message' => $rec->message,
                            'status' => $rec->status,
                            'rejection_reason' => $rec->rejection_reason,
                            'created_at' => $rec->created_at->toISOString(),
                            'responded_at' => $rec->responded_at?->toISOString(),
                            'formatted_date' => $rec->formatted_date,
                            'formatted_response_date' => $rec->formatted_response_date,
                        ];
                    });
            });

            $pendingCount = $recommendations->where('status', 'pending')->count();

            return response()->json([
                'success' => true,
                'recommendations' => $recommendations,
                'pending_count' => $pendingCount,
            ]);
        } catch (\Exception $e) {
            \Log::error('Error fetching student recommendations: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch recommendations',
                'recommendations' => [],
                'pending_count' => 0,
            ], 500);
        }
    }

    /**
     * Create a new company recommendation
     */
    public function store(Request $request)
    {
        $coordinatorId = $request->session()->get('coordinator_id') ?? auth()->id();
        
        if (!$coordinatorId) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        $validated = $request->validate([
            'student_id' => 'required|string|exists:users,student_id',
            'company_id' => 'required|integer|exists:companies,id',
            'position' => 'nullable|string|max:255',
            'message' => 'nullable|string|max:1000',
        ]);

        try {
            // Check if company has available slots
            $company = Company::find($validated['company_id']);
            if ($company && $company->available_slots <= 0) {
                return response()->json([
                    'success' => false,
                    'message' => 'This company has no available slots.',
                ], 400);
            }

            // Check for existing pending recommendation for same company/student
            $existing = CompanyRecommendation::where('student_id', $validated['student_id'])
                ->where('company_id', $validated['company_id'])
                ->where('status', 'pending')
                ->first();

            if ($existing) {
                // Check if notification exists for this recommendation
                $existingNotification = Notification::where('notifiable_type', CompanyRecommendation::class)
                    ->where('notifiable_id', $existing->id)
                    ->first();

                if (!$existingNotification) {
                    // Create missing notification
                    try {
                        $coordinator = User::find($coordinatorId);
                        $notification = Notification::create([
                            'student_id' => $validated['student_id'],
                            'title' => 'New Company Recommendation',
                            'message' => "{$coordinator?->name} has recommended {$company?->name}" . ($validated['position'] ? " for a {$validated['position']} position" : "") . ". Click to view details.",
                            'type' => 'company_recommendation',
                            'notifiable_type' => CompanyRecommendation::class,
                            'notifiable_id' => $existing->id,
                        ]);

                        // Clear cache
                        Cache::forget("notifications_{$validated['student_id']}");
                        Cache::forget("unread_count_{$validated['student_id']}");

                        return response()->json([
                            'success' => true,
                            'message' => 'Recommendation notification sent successfully!',
                        ]);
                    } catch (\Exception $e) {
                        \Log::error('Failed to create notification for existing recommendation: ' . $e->getMessage());
                        return response()->json([
                            'success' => false,
                            'message' => 'Failed to create notification: ' . $e->getMessage(),
                        ], 500);
                    }
                }

                return response()->json([
                    'success' => false,
                    'message' => 'A pending recommendation already exists for this student and company.',
                ], 409);
            }

            $recommendation = CompanyRecommendation::create([
                'coordinator_id' => $coordinatorId,
                'student_id' => $validated['student_id'],
                'company_id' => $validated['company_id'],
                'position' => $validated['position'] ?? null,
                'message' => $validated['message'] ?? null,
                'status' => 'pending',
            ]);

            // Get coordinator info for notification
            $coordinator = User::find($coordinatorId);

            // Create notification for student
            try {
                $notification = Notification::create([
                    'student_id' => $validated['student_id'],
                    'title' => 'New Company Recommendation',
                    'message' => "{$coordinator?->name} has recommended {$company?->name}" . ($validated['position'] ? " for a {$validated['position']} position" : "") . ". Click to view details.",
                    'type' => 'company_recommendation',
                    'notifiable_type' => CompanyRecommendation::class,
                    'notifiable_id' => $recommendation->id,
                ]);

                \Log::info('Notification created successfully', [
                    'notification_id' => $notification->id,
                    'student_id' => $validated['student_id'],
                ]);
            } catch (\Exception $e) {
                \Log::error('Failed to create notification: ' . $e->getMessage(), [
                    'student_id' => $validated['student_id'],
                    'error' => $e->getTraceAsString(),
                ]);
            }

            // Clear cache
            Cache::forget("student_recommendations_{$validated['student_id']}");
            Cache::forget("notifications_{$validated['student_id']}");
            Cache::forget("unread_count_{$validated['student_id']}");

            return response()->json([
                'success' => true,
                'message' => 'Recommendation sent successfully!',
                'recommendation' => [
                    'id' => $recommendation->id,
                    'student_id' => $recommendation->student_id,
                    'company_id' => $recommendation->company_id,
                    'position' => $recommendation->position,
                    'status' => $recommendation->status,
                    'created_at' => $recommendation->created_at->toISOString(),
                ],
            ]);
        } catch (\Exception $e) {
            \Log::error('Error creating recommendation: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to create recommendation',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Accept a recommendation
     * OPTIMIZED: Now creates CompanyIntern and Application records for HTI visibility
     */
    public function accept(Request $request, $id)
    {
        $studentId = $request->session()->get('student_id');
        
        if (!$studentId) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        try {
            $recommendation = CompanyRecommendation::with(['company', 'coordinator', 'student'])
                ->where('id', $id)
                ->where('student_id', $studentId)
                ->first();

            if (!$recommendation) {
                return response()->json([
                    'success' => false,
                    'message' => 'Recommendation not found',
                ], 404);
            }

            if ($recommendation->status !== 'pending') {
                return response()->json([
                    'success' => false,
                    'message' => 'This recommendation has already been responded to.',
                ], 400);
            }

            // Check if company has available slots
            $company = $recommendation->company;
            if ($company && $company->available_slots <= 0) {
                return response()->json([
                    'success' => false,
                    'message' => 'This company no longer has available slots.',
                ], 400);
            }

            $student = $recommendation->student;
            $coordinator = $recommendation->coordinator;

            // Accept the recommendation
            $recommendation->accept();

            // Create Application record for tracking (for HTI sync compatibility)
            $application = \App\Models\Application::create([
                'student_name' => $student?->name ?? 'Unknown',
                'student_id' => $studentId,
                'student_email' => $student?->email ?? '',
                'company_name' => $company?->name ?? 'Unknown',
                'position' => $recommendation->position ?? 'Intern',
                'status' => 'accepted',
                'notes' => "Accepted via coordinator recommendation on " . now()->format('F d, Y') . ". Recommended by: " . ($coordinator?->name ?? 'Coordinator'),
            ]);

            // Check if CompanyIntern already exists
            $existingIntern = \App\Models\CompanyIntern::where('student_id', $studentId)
                ->where('company_id', $company->id)
                ->where('status', 'active')
                ->first();

            if (!$existingIntern) {
                // Create CompanyIntern record for HTI visibility
                $companyIntern = \App\Models\CompanyIntern::create([
                    'company_id' => $company->id,
                    'student_id' => $studentId,
                    'user_id' => $student?->id,
                    'application_id' => $application->id,
                    'approved_by' => $coordinator?->id ?? 1,
                    'position' => $recommendation->position ?? 'Intern',
                    'department' => $student?->department ?? 'General',
                    'student_email' => $student?->email,
                    'student_phone' => $student?->phone,
                    'student_name' => $student?->name ?? 'Unknown',
                    'status' => 'active',
                    'approved_at' => now(),
                    'start_date' => $student?->start_date ?? now(),
                    'end_date' => $student?->end_date,
                    'credentials_snapshot' => [
                        'name' => $student?->name,
                        'email' => $student?->email,
                        'student_id' => $studentId,
                        'department' => $student?->department,
                        'course' => $student?->course,
                        'gender' => $student?->gender,
                        'phone' => $student?->phone,
                    ],
                ]);

                // Decrement company available slots
                $company->decrement('available_slots');
                $company->increment('filled_slots');

                // Create notification for HTI company
                try {
                    // Find HTI user associated with this company
                    $htiUser = \App\Models\User::where('company_id', $company->id)
                        ->where('role', 'hti')
                        ->first();

                    if ($htiUser) {
                        Notification::create([
                            'student_id' => $htiUser->student_id ?? $htiUser->id,
                            'title' => 'New Intern Assigned',
                            'message' => "{$student?->name} has been assigned to your company via coordinator recommendation.",
                            'type' => 'intern_assigned',
                            'notifiable_type' => \App\Models\CompanyIntern::class,
                            'notifiable_id' => $companyIntern->id,
                            'data' => [
                                'student_name' => $student?->name,
                                'student_id' => $studentId,
                                'position' => $recommendation->position ?? 'Intern',
                                'company_name' => $company->name,
                                'assigned_via' => 'coordinator_recommendation',
                                'coordinator_name' => $coordinator?->name,
                            ],
                        ]);
                    }
                } catch (\Exception $e) {
                    \Log::warning('Failed to notify HTI about new intern: ' . $e->getMessage());
                }

                \Log::info('CompanyIntern created from recommendation acceptance', [
                    'recommendation_id' => $id,
                    'company_intern_id' => $companyIntern->id,
                    'student_id' => $studentId,
                    'company_id' => $company->id,
                    'company_name' => $company->name,
                ]);
            }

            // Clear all relevant caches
            Cache::forget("student_recommendations_{$studentId}");
            Cache::forget("hti_company_interns:{$company->id}:all");
            Cache::forget("hti_company_interns:{$company->id}:active");

            return response()->json([
                'success' => true,
                'message' => 'Recommendation accepted successfully! You are now assigned to ' . $company->name,
                'recommendation' => [
                    'id' => $recommendation->id,
                    'status' => 'accepted',
                    'responded_at' => $recommendation->responded_at->toISOString(),
                ],
                'company_intern_created' => !$existingIntern,
                'company_name' => $company->name,
            ]);
        } catch (\Exception $e) {
            \Log::error('Error accepting recommendation: ' . $e->getMessage(), [
                'recommendation_id' => $id,
                'student_id' => $studentId,
                'trace' => $e->getTraceAsString(),
            ]);
            return response()->json([
                'success' => false,
                'message' => 'Failed to accept recommendation: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Reject a recommendation
     */
    public function reject(Request $request, $id)
    {
        $studentId = $request->session()->get('student_id');
        
        if (!$studentId) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        $validated = $request->validate([
            'reason' => 'nullable|string|max:500',
        ]);

        try {
            $recommendation = CompanyRecommendation::with(['company', 'coordinator'])
                ->where('id', $id)
                ->where('student_id', $studentId)
                ->first();

            if (!$recommendation) {
                return response()->json([
                    'success' => false,
                    'message' => 'Recommendation not found',
                ], 404);
            }

            if ($recommendation->status !== 'pending') {
                return response()->json([
                    'success' => false,
                    'message' => 'This recommendation has already been responded to.',
                ], 400);
            }

            $recommendation->reject($validated['reason'] ?? null);

            // Clear cache
            Cache::forget("student_recommendations_{$studentId}");

            return response()->json([
                'success' => true,
                'message' => 'Recommendation rejected successfully',
                'recommendation' => [
                    'id' => $recommendation->id,
                    'status' => 'rejected',
                    'rejection_reason' => $recommendation->rejection_reason,
                    'responded_at' => $recommendation->responded_at->toISOString(),
                ],
            ]);
        } catch (\Exception $e) {
            \Log::error('Error rejecting recommendation: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to reject recommendation',
            ], 500);
        }
    }

    /**
     * Get available companies for recommendations
     */
    public function getAvailableCompanies(Request $request)
    {
        try {
            $companies = Company::where('is_active', true)
                ->where('available_slots', '>', 0)
                ->orderBy('name')
                ->get(['id', 'name', 'industry', 'address', 'available_slots', 'total_slots']);

            return response()->json([
                'success' => true,
                'companies' => $companies,
            ]);
        } catch (\Exception $e) {
            \Log::error('Error fetching available companies: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch companies',
                'companies' => [],
            ], 500);
        }
    }

    /**
     * Get a single recommendation with full details
     */
    public function show(Request $request, $id)
    {
        $studentId = $request->session()->get('student_id');
        $coordinatorId = $request->session()->get('coordinator_id') ?? auth()->id();
        
        if (!$studentId && !$coordinatorId) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        try {
            $query = CompanyRecommendation::with(['company', 'coordinator', 'student']);
            
            if ($studentId) {
                $query->where('student_id', $studentId);
            } else {
                $query->where('coordinator_id', $coordinatorId);
            }
            
            $recommendation = $query->find($id);

            if (!$recommendation) {
                return response()->json([
                    'success' => false,
                    'message' => 'Recommendation not found',
                ], 404);
            }

            return response()->json([
                'success' => true,
                'recommendation' => [
                    'id' => $recommendation->id,
                    'coordinator' => [
                        'id' => $recommendation->coordinator?->id,
                        'name' => $recommendation->coordinator?->name,
                        'email' => $recommendation->coordinator?->email,
                    ],
                    'student' => [
                        'id' => $recommendation->student?->id,
                        'name' => $recommendation->student?->name,
                        'student_id' => $recommendation->student_id,
                    ],
                    'company' => [
                        'id' => $recommendation->company?->id,
                        'name' => $recommendation->company?->name,
                        'industry' => $recommendation->company?->industry,
                        'address' => $recommendation->company?->address,
                        'description' => $recommendation->company?->description,
                        'website' => $recommendation->company?->website,
                        'phone' => $recommendation->company?->phone,
                        'available_slots' => $recommendation->company?->available_slots,
                        'total_slots' => $recommendation->company?->total_slots,
                    ],
                    'position' => $recommendation->position,
                    'message' => $recommendation->message,
                    'status' => $recommendation->status,
                    'rejection_reason' => $recommendation->rejection_reason,
                    'created_at' => $recommendation->created_at->toISOString(),
                    'responded_at' => $recommendation->responded_at?->toISOString(),
                ],
            ]);
        } catch (\Exception $e) {
            \Log::error('Error fetching recommendation: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch recommendation',
            ], 500);
        }
    }

    /**
     * Delete a recommendation
     */
    public function destroy(Request $request, $id)
    {
        $coordinatorId = $request->session()->get('coordinator_id') ?? auth()->id();
        
        if (!$coordinatorId) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        try {
            $recommendation = CompanyRecommendation::fromCoordinator($coordinatorId)
                ->find($id);

            if (!$recommendation) {
                return response()->json([
                    'success' => false,
                    'message' => 'Recommendation not found',
                ], 404);
            }

            // Clear cache
            Cache::forget("student_recommendations_{$recommendation->student_id}");

            $recommendation->delete();

            return response()->json([
                'success' => true,
                'message' => 'Recommendation deleted successfully',
            ]);
        } catch (\Exception $e) {
            \Log::error('Error deleting recommendation: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to delete recommendation',
            ], 500);
        }
    }
}
