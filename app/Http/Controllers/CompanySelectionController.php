<?php

namespace App\Http\Controllers;

use App\Models\Company;
use App\Models\StudentCompanySelection;
use App\Models\Notification;
use App\Models\User;
use App\Models\Application;
use App\Models\CompanyIntern;
use App\Models\RfidRegistration;
use Database\Seeders\CompanySignupCreds;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

class CompanySelectionController extends Controller
{
    /**
     * Get all companies with department and skills filtering
     * Includes field_of_focus matching for recommendations
     */
    public function getCompanies(Request $request)
    {
        try {
            $user = Auth::user();
            $studentDepartment = $user->department ?? $request->session()->get('department');
            $studentSkills = $user->skills ?? [];
            $studentFieldOfFocus = $user->field_of_focus ?? null;
            $studentId = $user->id;

            // Normalize field_of_focus to array
            if (is_string($studentFieldOfFocus)) {
                $studentFieldOfFocus = [$studentFieldOfFocus];
            } elseif (!is_array($studentFieldOfFocus)) {
                $studentFieldOfFocus = [];
            }

            if (is_string($studentSkills)) {
                $studentSkills = json_decode($studentSkills, true) ?? [];
            }

            // Get student's existing selections to check already applied companies
            $appliedCompanyIds = StudentCompanySelection::where('student_id', $studentId)
                ->whereIn('status', ['pending', 'approved'])
                ->pluck('company_id')
                ->toArray();

            // Check if student has an accepted application (restricts further selections)
            $hasAcceptedApplication = Application::hasAcceptedApplication($studentId);

            // Get existing company IDs from database to avoid duplicates
            $existingCompanyCodes = Company::pluck('company_code')->toArray();
            $existingCompanyEmails = Company::pluck('email')->toArray();

            $query = Company::where('is_active', true)
                ->where('company_code', 'like', 'HTI-%'); // Only show HTI companies

            // Filter by department if student has one
            if ($studentDepartment) {
                $query->where(function($q) use ($studentDepartment) {
                    $q->whereNull('department')
                      ->orWhere('department', $studentDepartment)
                      ->orWhere('department', 'General')
                      ->orWhere('department', 'All');
                });
            }

            // Filter by industry if requested
            if ($request->has('industry')) {
                $query->where('industry', $request->industry);
            }

            $companies = $query->get()->map(function($company) use ($studentSkills, $studentFieldOfFocus, $appliedCompanyIds) {
                $companySkills = is_string($company->required_skills) 
                    ? json_decode($company->required_skills, true) 
                    : ($company->required_skills ?? []);

                // Calculate skill match percentage
                $matchPercentage = 0;
                if (!empty($studentSkills) && !empty($companySkills)) {
                    $matchingSkills = array_intersect($studentSkills, $companySkills);
                    $matchPercentage = count($matchingSkills) / count($companySkills) * 100;
                }

                // Check if company industry matches any of student's fields of focus
                $isRecommended = false;
                $recommendationReason = '';
                if (!empty($studentFieldOfFocus) && $company->industry) {
                    $industryLower = strtolower($company->industry);

                    foreach ($studentFieldOfFocus as $field) {
                        $fieldOfFocusLower = strtolower($field);

                        // Direct match or partial match
                        if (str_contains($industryLower, $fieldOfFocusLower) ||
                            str_contains($fieldOfFocusLower, $industryLower) ||
                            similar_text($fieldOfFocusLower, $industryLower) > 3) {
                            $isRecommended = true;
                            $recommendationReason = "Matches your field of focus: {$field}";
                            break; // Stop checking once a match is found
                        }
                    }
                }

                return [
                    'id' => $company->id,
                    'name' => $company->name,
                    'industry' => $company->industry ?? 'General',
                    'department' => $company->department ?? 'All Departments',
                    'required_skills' => $companySkills,
                    'location' => $company->address ?? 'Location not specified',
                    'contact_person' => $company->contact_person ?? 'Not specified',
                    'contact_email' => $company->contact_email ?? $company->email ?? 'Not specified',
                    'contact_phone' => $company->contact_phone ?? $company->phone ?? 'Not specified',
                    'total_slots' => $company->total_slots ?? 10,
                    'available_slots' => $company->available_slots ?? 5,
                    'description' => $company->description ?? 'No description available',
                    'rating' => $company->rating ?? 4.0,
                    'reviews' => $company->reviews ?? 0,
                    'benefits' => is_string($company->benefits)
                        ? json_decode($company->benefits, true)
                        : ($company->benefits ?? ['Internship opportunity', 'Certificate upon completion']),
                    'website' => $company->website,
                    'company_code' => $company->company_code,
                    'skill_match_percentage' => round($matchPercentage, 1),
                    'is_recommended' => $isRecommended,
                    'recommendation_reason' => $recommendationReason,
                    'source' => 'database',
                    'already_applied' => in_array($company->id, $appliedCompanyIds),
                ];
            });

            // Fetch verified credentials from CompanySignupCreds seeder
            $verifiedCredentials = CompanySignupCreds::getVerifiedCredentials();

            // Convert verified credentials to company format and filter out already existing ones
            $seederCompanies = collect($verifiedCredentials)
                ->filter(function($credential) use ($existingCompanyCodes, $existingCompanyEmails) {
                    // Only include credentials not already in the database
                    return !in_array($credential['company_code'] ?? '', $existingCompanyCodes) &&
                           !in_array($credential['email'] ?? '', $existingCompanyEmails);
                })
                ->map(function($credential) use ($studentSkills, $studentFieldOfFocus, $appliedCompanyIds) {
                    // Calculate skill match percentage for seeder companies
                    $matchPercentage = 0;
                    $companySkills = []; // Seeder companies don't have required_skills field

                    if (!empty($studentSkills) && !empty($companySkills)) {
                        $matchingSkills = array_intersect($studentSkills, $companySkills);
                        $matchPercentage = count($matchingSkills) / count($companySkills) * 100;
                    }

                    // Check if company industry matches any of student's fields of focus
                    $isRecommended = false;
                    $recommendationReason = '';
                    $industry = $credential['industry'] ?? 'General';

                    if (!empty($studentFieldOfFocus) && $industry) {
                        $industryLower = strtolower($industry);

                        foreach ($studentFieldOfFocus as $field) {
                            $fieldOfFocusLower = strtolower($field);

                            if (str_contains($industryLower, $fieldOfFocusLower) ||
                                str_contains($fieldOfFocusLower, $industryLower) ||
                                similar_text($fieldOfFocusLower, $industryLower) > 3) {
                                $isRecommended = true;
                                $recommendationReason = "Matches your field of focus: {$field}";
                                break;
                            }
                        }
                    }

                    return [
                        'id' => 'seeder_' . ($credential['id'] ?? uniqid()), // Temporary ID for seeder companies
                        'name' => $credential['company_name'] ?? 'Unknown Company',
                        'industry' => $industry,
                        'department' => 'All Departments',
                        'required_skills' => [],
                        'location' => $credential['address'] ?? 'Location not specified',
                        'contact_person' => $credential['contact_person'] ?? 'Not specified',
                        'contact_email' => $credential['email'] ?? 'Not specified',
                        'contact_phone' => $credential['contact_phone'] ?? 'Not specified',
                        'total_slots' => $credential['total_slots'] ?? 5,
                        'available_slots' => $credential['total_slots'] ?? 5,
                        'description' => $credential['description'] ?? 'No description available',
                        'rating' => 4.0,
                        'reviews' => 0,
                        'benefits' => ['Internship opportunity', 'Certificate upon completion'],
                        'website' => null,
                        'company_code' => $credential['company_code'] ?? 'HTI-UNKNOWN',
                        'skill_match_percentage' => round($matchPercentage, 1),
                        'is_recommended' => $isRecommended,
                        'recommendation_reason' => $recommendationReason,
                        'source' => 'seeder',
                        'verification_status' => $credential['verification_status'] ?? 'verified',
                        'verified_at' => $credential['verified_at'] ?? null,
                        'already_applied' => false, // Seeder companies are not in the database, so can't have real applications
                    ];
                });

            // Merge database companies with seeder companies
            $allCompanies = $companies->concat($seederCompanies);

            // Sort: recommended first, then by skill match percentage
            $allCompanies = $allCompanies->sort(function($a, $b) {
                // First sort by recommendation status
                if ($a['is_recommended'] && !$b['is_recommended']) return -1;
                if (!$a['is_recommended'] && $b['is_recommended']) return 1;

                // Then sort by skill match percentage
                return $b['skill_match_percentage'] <=> $a['skill_match_percentage'];
            })->values();

            // Get recommended companies count
            $recommendedCount = $allCompanies->where('is_recommended', true)->count();

            return response()->json([
                'success' => true,
                'companies' => $allCompanies,
                'student_department' => $studentDepartment,
                'student_skills' => $studentSkills,
                'student_field_of_focus' => $studentFieldOfFocus,
                'recommended_count' => $recommendedCount,
                'has_accepted_application' => $hasAcceptedApplication,
            ]);
        } catch (\Exception $e) {
            Log::error('Error fetching companies: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch companies',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Submit student company selections (up to 3 companies)
     */
    public function submitSelections(Request $request)
    {
        try {
            $validated = $request->validate([
                'selections' => 'required|array|min:1|max:3',
                'selections.*.company_id' => 'required|exists:companies,id',
                'selections.*.preference_order' => 'required|integer|between:1,3',
                'selections.*.notes' => 'nullable|string|max:500',
            ]);

            $user = Auth::user();
            $studentId = $user->student_id ?? $user->ojt_intern_id ?? 'N/A';

            // Validate that all companies are different
            $companyIds = array_column($validated['selections'], 'company_id');
            if (count($companyIds) !== count(array_unique($companyIds))) {
                return response()->json([
                    'success' => false,
                    'message' => 'You cannot select the same company multiple times.',
                ], 422);
            }

            // Delete existing selections for this student to avoid unique constraint violations
            // This allows students to re-submit their top 3 companies
            StudentCompanySelection::where('student_id', $user->id)->delete();

            // Also clean up old Application records that are not accepted
            // This prevents rejected students from accumulating orphan pending applications
            $actualStudentId = $user->student_id ?? $user->ojt_intern_id ?? $user->id;
            Application::where('student_id', $actualStudentId)
                ->where('status', '!=', 'accepted')
                ->delete();

            // Create selections and also create Application records for coordinator visibility
            $selections = [];
            foreach ($validated['selections'] as $selectionData) {
                // Create StudentCompanySelection record
                $selection = StudentCompanySelection::create([
                    'student_id' => $user->id,
                    'company_id' => $selectionData['company_id'],
                    'preference_order' => $selectionData['preference_order'],
                    'student_notes' => $selectionData['notes'] ?? null,
                    'status' => 'pending',
                    'submitted_at' => now(),
                ]);
                $selections[] = $selection->load('company');

                // Also create Application record for coordinator dashboard visibility
                $company = Company::find($selectionData['company_id']);

                // Use actual student_id from user model, fallback to ojt_intern_id or user id
                $actualStudentId = $user->student_id ?? $user->ojt_intern_id ?? $user->id;

                // Get position from user's field_of_focus (JSON array), or company industry, or fallback
                $fieldOfFocus = $user->field_of_focus;
                if (is_array($fieldOfFocus) && !empty($fieldOfFocus)) {
                    $position = $fieldOfFocus[0]; // Use first field of focus
                } elseif (is_string($fieldOfFocus) && !empty($fieldOfFocus)) {
                    $position = $fieldOfFocus;
                } else {
                    $position = $company?->industry ?? 'Internship Position';
                }

                Application::create([
                    'student_name' => $user->name,
                    'student_id' => $actualStudentId,
                    'student_email' => $user->email,
                    'company_name' => $company ? $company->name : 'Unknown Company',
                    'position' => $position,
                    'status' => 'pending',
                    'notes' => $selectionData['notes'] ?? null,
                ]);
            }

            // Create notification for coordinators
            $this->notifyCoordinatorsOfNewSelection($user, $selections);

            return response()->json([
                'success' => true,
                'message' => 'Company selections submitted successfully!',
                'selections' => $selections,
            ]);
        } catch (\Exception $e) {
            Log::error('Error submitting selections: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to submit selections',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Get student's company selections
     */
    public function getStudentSelections(Request $request)
    {
        try {
            $user = Auth::user();
            $studentId = $user->id;

            $selections = StudentCompanySelection::with(['company', 'reviewer'])
                ->where('student_id', $studentId)
                ->orderBy('preference_order')
                ->get()
                ->map(function($selection) {
                    return [
                        'id' => $selection->id,
                        'company' => [
                            'id' => $selection->company->id,
                            'name' => $selection->company->name,
                            'industry' => $selection->company->industry,
                            'address' => $selection->company->address,
                        ],
                        'preference_order' => $selection->preference_order,
                        'status' => $selection->status,
                        'student_notes' => $selection->student_notes,
                        'coordinator_notes' => $selection->coordinator_notes,
                        'rejection_reason' => $selection->rejection_reason,
                        'reviewed_by' => $selection->reviewer ? $selection->reviewer->name : null,
                        'submitted_at' => $selection->submitted_at,
                        'reviewed_at' => $selection->reviewed_at,
                    ];
                });

            return response()->json([
                'success' => true,
                'selections' => $selections,
            ]);
        } catch (\Exception $e) {
            Log::error('Error fetching student selections: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch selections',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Withdraw a selection (student can withdraw pending selections)
     */
    public function withdrawSelection(Request $request, $id)
    {
        try {
            $user = Auth::user();
            $selection = StudentCompanySelection::where('id', $id)
                ->where('student_id', $user->id)
                ->first();

            if (!$selection) {
                return response()->json([
                    'success' => false,
                    'message' => 'Selection not found.',
                ], 404);
            }

            if (!$selection->isPending()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Only pending selections can be withdrawn.',
                ], 422);
            }

            $selection->update(['status' => 'withdrawn']);

            return response()->json([
                'success' => true,
                'message' => 'Selection withdrawn successfully.',
            ]);
        } catch (\Exception $e) {
            Log::error('Error withdrawing selection: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to withdraw selection',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Get all pending selections for coordinator
     */
    public function getPendingSelections(Request $request)
    {
        try {
            $selections = StudentCompanySelection::with(['student', 'company'])
                ->where('status', 'pending')
                ->orderBy('submitted_at', 'asc')
                ->get()
                ->groupBy('student_id')
                ->map(function($studentSelections) {
                    $firstSelection = $studentSelections->first();
                    
                    // Skip if student relationship is missing
                    if (!$firstSelection || !$firstSelection->student) {
                        return null;
                    }
                    
                    return [
                        'student' => [
                            'id' => $firstSelection->student->id,
                            'name' => $firstSelection->student->name,
                            'student_id' => $firstSelection->student->student_id ?? $firstSelection->student->ojt_intern_id ?? 'N/A',
                            'email' => $firstSelection->student->email,
                            'department' => $firstSelection->student->department ?? 'Not specified',
                            'course' => $firstSelection->student->course ?? 'Not specified',
                        ],
                        'selections' => $studentSelections->map(function($selection) {
                            // Skip if company relationship is missing
                            if (!$selection->company) {
                                return null;
                            }
                            return [
                                'id' => $selection->id,
                                'company' => [
                                    'id' => $selection->company->id,
                                    'name' => $selection->company->name,
                                    'industry' => $selection->company->industry ?? 'General',
                                    'department' => $selection->company->department ?? 'Not specified',
                                    'address' => $selection->company->address ?? 'Not specified',
                                ],
                                'preference_order' => $selection->preference_order,
                                'student_notes' => $selection->student_notes,
                                'submitted_at' => $selection->submitted_at,
                            ];
                        })->filter()->values()->toArray(),
                        'total_selections' => $studentSelections->count(),
                        'submitted_at' => $firstSelection->submitted_at,
                    ];
                })
                ->filter()
                ->values();

            return response()->json([
                'success' => true,
                'selections' => $selections,
            ]);
        } catch (\Exception $e) {
            Log::error('Error fetching pending selections: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch pending selections',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Get all selections with filtering (for coordinator)
     */
    public function getAllSelections(Request $request)
    {
        try {
            $query = StudentCompanySelection::with(['student', 'company', 'reviewer']);

            if ($request->has('status')) {
                $query->where('status', $request->status);
            }

            if ($request->has('student_id')) {
                $query->where('student_id', $request->student_id);
            }

            $selections = $query->orderBy('submitted_at', 'desc')
                ->get()
                ->map(function($selection) {
                    // Skip if student or company relationship is missing
                    if (!$selection->student || !$selection->company) {
                        return null;
                    }
                    return [
                        'id' => $selection->id,
                        'student' => [
                            'id' => $selection->student->id,
                            'name' => $selection->student->name,
                            'student_id' => $selection->student->student_id ?? $selection->student->ojt_intern_id ?? 'N/A',
                            'email' => $selection->student->email,
                            'department' => $selection->student->department ?? 'Not specified',
                        ],
                        'company' => [
                            'id' => $selection->company->id,
                            'name' => $selection->company->name,
                            'industry' => $selection->company->industry ?? 'General',
                        ],
                        'preference_order' => $selection->preference_order,
                        'status' => $selection->status,
                        'student_notes' => $selection->student_notes,
                        'coordinator_notes' => $selection->coordinator_notes,
                        'rejection_reason' => $selection->rejection_reason,
                        'reviewed_by' => $selection->reviewer ? $selection->reviewer->name : null,
                        'submitted_at' => $selection->submitted_at,
                        'reviewed_at' => $selection->reviewed_at,
                    ];
                })
                ->filter()
                ->values();

            return response()->json([
                'success' => true,
                'selections' => $selections,
            ]);
        } catch (\Exception $e) {
            Log::error('Error fetching all selections: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch selections',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Approve a student's company selection
     */
    public function approveSelection(Request $request, $id)
    {
        try {
            $validated = $request->validate([
                'notes' => 'nullable|string|max:500',
            ]);

            $coordinator = Auth::user();
            $selection = StudentCompanySelection::with(['student', 'company'])->find($id);

            if (!$selection) {
                return response()->json([
                    'success' => false,
                    'message' => 'Selection not found.',
                ], 404);
            }

            if (!$selection->isPending()) {
                return response()->json([
                    'success' => false,
                    'message' => 'This selection has already been reviewed.',
                ], 422);
            }

            // Check if company has available slots
            $company = $selection->company;
            if ($company->available_slots <= 0) {
                return response()->json([
                    'success' => false,
                    'message' => 'This company has no available slots.',
                ], 422);
            }

            $selection->approve($coordinator->id, $validated['notes'] ?? null);

            // Also update the corresponding Application record to keep data in sync
            $student = $selection->student;
            $actualStudentId = $student->student_id ?? $student->ojt_intern_id ?? $student->id;
            Application::where('student_id', $actualStudentId)
                ->where('company_name', $company->name)
                ->where('status', 'pending')
                ->update([
                    'status' => 'accepted',
                    'notes' => ($validated['notes'] ?? '') . "\nApproved by coordinator on " . now()->format('Y-m-d H:i:s')
                ]);

            // Reduce available slots
            $company->decrement('available_slots');

            // Create CompanyIntern record for HTI dashboard visibility
            $student = $selection->student;
            $actualStudentId = $student->student_id ?? $student->ojt_intern_id ?? $student->id;

            // Get position from student's field_of_focus or company industry
            $position = $student->field_of_focus
                ?? $company->industry
                ?? 'Internship Position';

            CompanyIntern::create([
                'company_id' => $company->id,
                'user_id' => $selection->student_id,
                'student_name' => $student->name,
                'student_id' => $actualStudentId,
                'position' => $position,
                'department' => $student->department ?? 'Not specified',
                'status' => 'active',
                'approved_at' => now(),
                'start_date' => now(),
                'progress_percentage' => 0,
            ]);

            // Get the application ID from the CompanyIntern record we just created
            $companyIntern = CompanyIntern::where('company_id', $company->id)
                ->where('student_id', $actualStudentId)
                ->where('status', 'active')
                ->first();
            
            // Sync RFID registration with company when student is accepted
            $this->syncRfidWithCompany($selection->student, $company, $companyIntern?->application_id);

            // Notify student of approval
            $this->notifyStudentOfDecision($selection, 'approved');

            return response()->json([
                'success' => true,
                'message' => 'Selection approved successfully!',
                'selection' => $selection->fresh(),
            ]);
        } catch (\Exception $e) {
            Log::error('Error approving selection: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to approve selection',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Reject a student's company selection
     */
    public function rejectSelection(Request $request, $id)
    {
        try {
            $validated = $request->validate([
                'reason' => 'required|string|max:500',
                'notes' => 'nullable|string|max:500',
            ]);

            $coordinator = Auth::user();
            $selection = StudentCompanySelection::with(['student', 'company'])->find($id);

            if (!$selection) {
                return response()->json([
                    'success' => false,
                    'message' => 'Selection not found.',
                ], 404);
            }

            if (!$selection->isPending()) {
                return response()->json([
                    'success' => false,
                    'message' => 'This selection has already been reviewed.',
                ], 422);
            }

            $selection->reject($coordinator->id, $validated['reason'], $validated['notes'] ?? null);

            // Also update the corresponding Application record to keep data in sync
            $student = $selection->student;
            $actualStudentId = $student->student_id ?? $student->ojt_intern_id ?? $student->id;
            Application::where('student_id', $actualStudentId)
                ->where('company_name', $selection->company->name)
                ->where('status', 'pending')
                ->update([
                    'status' => 'rejected',
                    'notes' => ($validated['notes'] ?? '') . "\nRejected: " . $validated['reason']
                ]);

            // Notify student of rejection
            $this->notifyStudentOfDecision($selection, 'rejected', $validated['reason']);

            return response()->json([
                'success' => true,
                'message' => 'Selection rejected successfully.',
                'selection' => $selection->fresh(),
            ]);
        } catch (\Exception $e) {
            Log::error('Error rejecting selection: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to reject selection',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Bulk approve multiple selections for a student
     */
    public function bulkApproveForStudent(Request $request)
    {
        try {
            $validated = $request->validate([
                'student_id' => 'required|exists:users,id',
                'notes' => 'nullable|string|max:500',
            ]);

            $coordinator = Auth::user();
            $studentId = $validated['student_id'];

            $selections = StudentCompanySelection::where('student_id', $studentId)
                ->where('status', 'pending')
                ->get();

            if ($selections->isEmpty()) {
                return response()->json([
                    'success' => false,
                    'message' => 'No pending selections found for this student.',
                ], 404);
            }

            foreach ($selections as $selection) {
                $selection->approve($coordinator->id, $validated['notes'] ?? null);
            }

            // Notify student
            $student = User::find($studentId);
            $this->notifyStudentOfBulkDecision($student, $selections, 'approved');

            return response()->json([
                'success' => true,
                'message' => 'All selections approved successfully!',
                'approved_count' => $selections->count(),
            ]);
        } catch (\Exception $e) {
            Log::error('Error bulk approving selections: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to approve selections',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Notify coordinators of new student selection with full details
     */
    private function notifyCoordinatorsOfNewSelection($student, $selections)
    {
        try {
            $coordinators = User::where('role', 'coordinator')->get();
            
            // Convert to collection if it's an array
            $selectionsCollection = collect($selections);
            
            // Build detailed company list with preference order
            $companyDetails = $selectionsCollection->map(function($s) {
                return "#{$s->preference_order}. {$s->company->name} ({$s->company->industry}) - Slots: {$s->company->available_slots}/{$s->company->total_slots}";
            })->join("\n");

            foreach ($coordinators as $coordinator) {
                Notification::create([
                    'user_id' => $coordinator->id,
                    'title' => "New Application: {$student->name}",
                    'message' => "Student {$student->name} ({$student->student_id}) from {$student->department} has submitted {$selectionsCollection->count()} company choices:\n\n{$companyDetails}",
                    'type' => 'new_student_application',
                    'is_read' => false,
                    'notifiable_type' => StudentCompanySelection::class,
                    'notifiable_id' => $selections[0]->id,
                    'metadata' => [
                        'student_id' => $student->id,
                        'student_name' => $student->name,
                        'department' => $student->department,
                        'company_count' => $selectionsCollection->count(),
                        'selection_ids' => $selectionsCollection->pluck('id')->toArray(),
                    ],
                ]);
            }
        } catch (\Exception $e) {
            Log::error('Error notifying coordinators: ' . $e->getMessage());
        }
    }

    /**
     * Notify student of coordinator decision
     */
    private function notifyStudentOfDecision($selection, $status, $reason = null)
    {
        try {
            $title = $status === 'approved' 
                ? 'Company Selection Approved!' 
                : 'Company Selection Rejected';

            $message = $status === 'approved'
                ? "Your selection for {$selection->company->name} has been approved!"
                : "Your selection for {$selection->company->name} has been rejected.";

            if ($reason && $status === 'rejected') {
                $message .= " Reason: {$reason}";
            }

            Notification::create([
                'user_id' => $selection->student_id,
                'title' => $title,
                'message' => $message,
                'type' => 'company_selection_' . $status,
                'is_read' => false,
                'notifiable_type' => StudentCompanySelection::class,
                'notifiable_id' => $selection->id,
            ]);
        } catch (\Exception $e) {
            Log::error('Error notifying student: ' . $e->getMessage());
        }
    }

    /**
     * Notify student of bulk decision
     */
    private function notifyStudentOfBulkDecision($student, $selections, $status)
    {
        try {
            $companyCount = $selections->count();
            $companyNames = $selections->map(function($s) {
                return $s->company->name;
            })->join(', ');

            $title = $status === 'approved' 
                ? 'All Company Selections Approved!' 
                : 'Company Selections Status Updated';

            $message = "All {$companyCount} of your company selections ({$companyNames}) have been {$status}.";

            Notification::create([
                'user_id' => $student->id,
                'title' => $title,
                'message' => $message,
                'type' => 'company_selection_' . $status,
                'is_read' => false,
                'notifiable_type' => StudentCompanySelection::class,
                'notifiable_id' => $selections->first()->id,
            ]);
        } catch (\Exception $e) {
            Log::error('Error notifying student of bulk decision: ' . $e->getMessage());
        }
    }

    /**
     * Get statistics for coordinator dashboard
     */
    public function getStatistics(Request $request)
    {
        try {
            $totalSelections = StudentCompanySelection::count();
            $pendingCount = StudentCompanySelection::where('status', 'pending')->distinct('student_id')->count('student_id');
            $approvedCount = StudentCompanySelection::where('status', 'approved')->count();
            $rejectedCount = StudentCompanySelection::where('status', 'rejected')->count();

            // Students with no selections
            $studentsWithSelections = StudentCompanySelection::distinct('student_id')->pluck('student_id');
            $studentsWithoutSelections = User::where('role', 'student')
                ->whereNotIn('id', $studentsWithSelections)
                ->count();

            return response()->json([
                'success' => true,
                'statistics' => [
                    'total_selections' => $totalSelections,
                    'pending_students' => $pendingCount,
                    'approved_selections' => $approvedCount,
                    'rejected_selections' => $rejectedCount,
                    'students_without_selections' => $studentsWithoutSelections,
                ],
            ]);
        } catch (\Exception $e) {
            Log::error('Error fetching statistics: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch statistics',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Get pending requests for coordinator management view
     */
    public function getCoordinatorPendingRequests(Request $request)
    {
        try {
            $pendingSelections = StudentCompanySelection::with(['student', 'company'])
                ->where('status', 'pending')
                ->orderBy('preference_order')
                ->get()
                ->map(function($selection) {
                    return [
                        'id' => $selection->id,
                        'preference_order' => $selection->preference_order,
                        'student' => [
                            'id' => $selection->student->id,
                            'name' => $selection->student->name,
                            'student_id' => $selection->student->student_id,
                            'department' => $selection->student->department ?? 'Not specified',
                            'email' => $selection->student->email,
                        ],
                        'company' => [
                            'id' => $selection->company->id,
                            'name' => $selection->company->name,
                            'industry' => $selection->company->industry ?? 'General',
                        ],
                        'submitted_at' => $selection->created_at->format('Y-m-d H:i:s'),
                    ];
                });

            return response()->json([
                'success' => true,
                'requests' => $pendingSelections,
                'count' => $pendingSelections->count(),
            ]);
        } catch (\Exception $e) {
            Log::error('Error fetching coordinator pending requests: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch pending requests',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Get coordinator requests (combines pending requests and assigned interns)
     */
    public function getCoordinatorRequests(Request $request)
    {
        try {
            // Get pending requests
            $pendingSelections = StudentCompanySelection::with(['student', 'company'])
                ->where('status', 'pending')
                ->orderBy('preference_order')
                ->get()
                ->map(function($selection) {
                    return [
                        'id' => $selection->id,
                        'preference_order' => $selection->preference_order,
                        'status' => 'pending',
                        'student' => [
                            'id' => $selection->student->id,
                            'name' => $selection->student->name,
                            'student_id' => $selection->student->student_id,
                            'department' => $selection->student->department ?? 'Not specified',
                            'email' => $selection->student->email,
                        ],
                        'company' => [
                            'id' => $selection->company->id,
                            'name' => $selection->company->name,
                            'industry' => $selection->company->industry ?? 'General',
                        ],
                        'submitted_at' => $selection->created_at->format('Y-m-d H:i:s'),
                    ];
                });

            // Get assigned interns
            $approvedSelections = StudentCompanySelection::with(['student', 'company'])
                ->where('status', 'approved')
                ->orderBy('updated_at', 'desc')
                ->get()
                ->map(function($selection) {
                    return [
                        'id' => $selection->id,
                        'student' => [
                            'id' => $selection->student->id,
                            'name' => $selection->student->name,
                            'student_id' => $selection->student->student_id,
                            'email' => $selection->student->email,
                            'department' => $selection->student->department ?? 'Not specified',
                        ],
                        'company' => [
                            'id' => $selection->company->id,
                            'name' => $selection->company->name,
                            'industry' => $selection->company->industry ?? 'General',
                        ],
                        'start_date' => $selection->approved_at ?? $selection->updated_at,
                        'approved_at' => $selection->approved_at?->format('Y-m-d H:i:s'),
                    ];
                });

            // Calculate slot info
            $totalSlots = Company::sum('total_slots') ?? 100;
            $filledSlots = $approvedSelections->count();

            return response()->json([
                'success' => true,
                'requests' => $pendingSelections,
                'assigned' => $approvedSelections,
                'total_slots' => $totalSlots,
                'available_slots' => max(0, $totalSlots - $filledSlots),
                'filled_slots' => $filledSlots,
            ]);
        } catch (\Exception $e) {
            Log::error('Error fetching coordinator requests: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch coordinator requests',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Get assigned interns for coordinator management view
     */
    public function getCoordinatorAssignedInterns(Request $request)
    {
        try {
            $approvedSelections = StudentCompanySelection::with(['student', 'company'])
                ->where('status', 'approved')
                ->orderBy('updated_at', 'desc')
                ->get()
                ->map(function($selection) {
                    return [
                        'id' => $selection->id,
                        'student' => [
                            'id' => $selection->student->id,
                            'name' => $selection->student->name,
                            'student_id' => $selection->student->student_id,
                            'email' => $selection->student->email,
                            'department' => $selection->student->department ?? 'Not specified',
                        ],
                        'company' => [
                            'id' => $selection->company->id,
                            'name' => $selection->company->name,
                            'industry' => $selection->company->industry ?? 'General',
                        ],
                        'start_date' => $selection->approved_at ?? $selection->updated_at,
                        'approved_at' => $selection->approved_at?->format('Y-m-d H:i:s'),
                    ];
                });

            // Calculate total slots from all companies
            $totalSlots = Company::sum('total_slots') ?? 100;
            $filledSlots = $approvedSelections->count();

            return response()->json([
                'success' => true,
                'interns' => $approvedSelections,
                'total_slots' => $totalSlots,
                'available_slots' => max(0, $totalSlots - $filledSlots),
                'filled_slots' => $filledSlots,
            ]);
        } catch (\Exception $e) {
            Log::error('Error fetching coordinator assigned interns: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch assigned interns',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Accept a pending request from coordinator view
     */
    public function acceptCoordinatorRequest(Request $request, $id)
    {
        try {
            $coordinator = Auth::user();
            Log::info('Accepting coordinator request', ['id' => $id, 'coordinator_id' => $coordinator?->id]);
            
            $selection = StudentCompanySelection::with(['student', 'company'])->find($id);

            if (!$selection) {
                Log::error('Selection not found', ['id' => $id]);
                return response()->json([
                    'success' => false,
                    'message' => 'Request not found.',
                ], 404);
            }

            if (!$selection->isPending()) {
                Log::error('Selection not pending', ['id' => $id, 'status' => $selection->status]);
                return response()->json([
                    'success' => false,
                    'message' => 'This request has already been processed.',
                ], 422);
            }

            // Check if company has available slots
            $company = $selection->company;
            if (!$company) {
                Log::error('Company not found for selection', ['id' => $id, 'company_id' => $selection->company_id]);
                return response()->json([
                    'success' => false,
                    'message' => 'Company not found.',
                ], 422);
            }
            
            if ($company->available_slots <= 0) {
                Log::error('No available slots', ['company_id' => $company->id, 'available' => $company->available_slots]);
                return response()->json([
                    'success' => false,
                    'message' => 'This company has no available slots.',
                ], 422);
            }

            Log::info('Approving selection', ['selection_id' => $selection->id]);
            $selection->approve($coordinator->id, 'Approved via Coordinator Management');

            // Reduce available slots
            $company->decrement('available_slots');
            Log::info('Reduced company slots', ['company_id' => $company->id]);

            // Create CompanyIntern record for HTI dashboard visibility
            // First, find or create the related application
            $application = Application::where('student_email', $selection->student->email)
                ->where('company_name', $company->name)
                ->first();
            
            if (!$application) {
                Log::info('Creating new application record');
                // Create application record if it doesn't exist
                $application = Application::create([
                    'student_name' => $selection->student->name,
                    'student_id' => $selection->student->student_id ?? $selection->student->ojt_intern_id ?? 'N/A',
                    'student_email' => $selection->student->email,
                    'company_name' => $company->name,
                    'position' => 'Internship Position (Preference #' . $selection->preference_order . ')',
                    'status' => 'accepted',
                    'approved_at' => now(),
                ]);
            } else {
                // Update existing application to accepted
                $application->status = 'accepted';
                $application->save();
            }
            
            Log::info('Creating CompanyIntern record', [
                'company_id' => $company->id,
                'student_id' => $selection->student_id,
                'application_id' => $application->id
            ]);
            
            // Check if CompanyIntern already exists for this student/company
            $existingIntern = CompanyIntern::where('company_id', $company->id)
                ->where('student_id', $selection->student->student_id ?? $selection->student->ojt_intern_id ?? 'N/A')
                ->where('status', 'active')
                ->first();
            
            if ($existingIntern) {
                Log::info('CompanyIntern already exists, updating instead', ['intern_id' => $existingIntern->id]);
                $existingIntern->update([
                    'application_id' => $application->id,
                    'approved_by' => $coordinator->id,
                    'approved_at' => now(),
                ]);
            } else {
                CompanyIntern::create([
                    'company_id' => $company->id,
                    'user_id' => $selection->student_id,
                    'student_name' => $selection->student->name,
                    'student_id' => $selection->student->student_id ?? $selection->student->ojt_intern_id ?? 'N/A',
                    'student_email' => $selection->student->email,
                    'position' => 'Internship Position (Preference #' . $selection->preference_order . ')',
                    'department' => $selection->student->department ?? 'Not specified',
                    'status' => 'active',
                    'application_id' => $application->id,
                    'approved_by' => $coordinator->id,
                    'approved_at' => now(),
                    'start_date' => now(),
                    'progress_percentage' => 0,
                ]);
                Log::info('CompanyIntern created successfully');
            }

            // Sync RFID registration with company when student is accepted
            $this->syncRfidWithCompany($selection->student, $company, $application->id);

            // Notify student
            $this->notifyStudentOfDecision($selection, 'approved');

            return response()->json([
                'success' => true,
                'message' => 'Request accepted successfully!',
                'selection' => $selection->fresh(),
            ]);
        } catch (\Exception $e) {
            Log::error('Error accepting coordinator request: ' . $e->getMessage(), [
                'id' => $id,
                'trace' => $e->getTraceAsString()
            ]);
            return response()->json([
                'success' => false,
                'message' => 'Failed to accept request: ' . $e->getMessage(),
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Decline a pending request from coordinator view
     */
    public function declineCoordinatorRequest(Request $request, $id)
    {
        try {
            $validated = $request->validate([
                'reason' => 'nullable|string|max:500',
            ]);

            $coordinator = Auth::user();
            $selection = StudentCompanySelection::with(['student', 'company'])->find($id);

            if (!$selection) {
                return response()->json([
                    'success' => false,
                    'message' => 'Request not found.',
                ], 404);
            }

            if (!$selection->isPending()) {
                return response()->json([
                    'success' => false,
                    'message' => 'This request has already been processed.',
                ], 422);
            }

            $reason = $validated['reason'] ?? 'Not specified';
            $selection->reject($coordinator->id, $reason, 'Declined via Coordinator Management');

            // Notify student
            $this->notifyStudentOfDecision($selection, 'rejected', $reason);

            return response()->json([
                'success' => true,
                'message' => 'Request declined successfully.',
                'selection' => $selection->fresh(),
            ]);
        } catch (\Exception $e) {
            Log::error('Error declining coordinator request: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to decline request',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Remove an assigned intern from coordinator view
     */
    public function removeCoordinatorIntern(Request $request, $id)
    {
        try {
            $coordinator = Auth::user();
            $selection = StudentCompanySelection::with(['student', 'company'])->find($id);

            if (!$selection) {
                return response()->json([
                    'success' => false,
                    'message' => 'Intern record not found.',
                ], 404);
            }

            if (!$selection->isApproved()) {
                return response()->json([
                    'success' => false,
                    'message' => 'This record is not in approved status.',
                ], 422);
            }

            $student = $selection->student;
            $companyName = $selection->company->name;

            // Change status to withdrawn/rejected
            $selection->status = 'withdrawn';
            $selection->rejected_by = $coordinator->id;
            $selection->rejected_at = now();
            $selection->rejection_reason = 'Removed by coordinator';
            $selection->save();

            // Restore available slot
            $company = $selection->company;
            if ($company && $company->available_slots < $company->total_slots) {
                $company->increment('available_slots');
            }

            // Notify student
            Notification::create([
                'user_id' => $student->id,
                'title' => 'Internship Placement Removed',
                'message' => "You have been removed from {$companyName} internship placement.",
                'type' => 'internship_removed',
                'is_read' => false,
                'notifiable_type' => StudentCompanySelection::class,
                'notifiable_id' => $selection->id,
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Intern removed successfully.',
            ]);
        } catch (\Exception $e) {
            Log::error('Error removing coordinator intern: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to remove intern',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Sync RFID registration with company when student is accepted
     * This automatically links the student's RFID to the company they're assigned to
     * ALWAYS creates a RfidRegistration record, even if student doesn't have RFID tag yet
     */
    private function syncRfidWithCompany(User $student, Company $company, ?int $applicationId = null): void
    {
        try {
            $studentId = $student->student_id ?? $student->ojt_intern_id ?? $student->id;
            
            // Find ANY active RFID registration for this student
            $rfidRegistration = RfidRegistration::where('student_id', $studentId)
                ->where('status', '!=', 'inactive')
                ->first();

            // If RFID registration already exists, just update it
            if ($rfidRegistration) {
                Log::info("Found RFID registration for student", [
                    'student_id' => $studentId,
                    'rfid_tag' => $rfidRegistration->rfid_tag,
                    'current_status' => $rfidRegistration->status,
                    'current_company_id' => $rfidRegistration->company_id,
                    'target_company_id' => $company->id,
                    'target_company_name' => $company->name,
                ]);

                // Check if already linked to this company
                if ($rfidRegistration->company_id === $company->id) {
                    Log::info("RFID already linked to company {$company->name} for student {$studentId}");
                    return;
                }

                // Link RFID to company (use validated application ID)
                $rfidRegistration->linkToCompany($company->id, $company->name, $validatedAppId);

                // Also update the CompanyIntern record with RFID if not set
                $companyIntern = CompanyIntern::where('student_id', $studentId)
                    ->where('company_id', $company->id)
                    ->where('status', 'active')
                    ->first();

                if ($companyIntern && empty($companyIntern->rfid_tag) && $rfidRegistration->rfid_tag) {
                    $companyIntern->registerRfid($rfidRegistration->rfid_tag);
                    Log::info("RFID {$rfidRegistration->rfid_tag} synced to CompanyIntern record for student {$studentId}");
                }

                Log::info("RFID {$rfidRegistration->rfid_tag} linked to company {$company->name} for student {$studentId}");
                return;
            }

            // No RFID registration exists - CREATE ONE
            // Try to find existing RFID tag from CompanyIntern or User
            $rfidTag = null;
            $rfidRegisteredAt = null;
            
            // Check CompanyIntern for existing RFID
            $companyIntern = CompanyIntern::where('student_id', $studentId)
                ->where('company_id', $company->id)
                ->where('status', 'active')
                ->first();
            
            if ($companyIntern && !empty($companyIntern->rfid_tag)) {
                $rfidTag = $companyIntern->rfid_tag;
                $rfidRegisteredAt = $companyIntern->rfid_registered_at;
            }
            // Also check user's rfid_tag if available
            elseif (!empty($student->rfid_tag)) {
                $rfidTag = $student->rfid_tag;
                $rfidRegisteredAt = now();
            }
            
            // ALWAYS create RfidRegistration record for approved student
            // If no RFID tag yet, it will be updated later when tag is assigned
            Log::info("Creating RfidRegistration for approved student {$studentId}", [
                'rfid_tag' => $rfidTag ?? 'PENDING',
                'source' => $companyIntern ? 'CompanyIntern' : ($student->rfid_tag ? 'User' : 'Pending'),
            ]);
            
            // Validate application_id exists before using it
            $validatedAppId = null;
            if ($applicationId) {
                $appExists = CompanyApplication::where('id', $applicationId)->exists();
                if ($appExists) {
                    $validatedAppId = $applicationId;
                } else {
                    Log::warning("Application ID {$applicationId} not found, setting to null");
                }
            }
            
            $rfidRegistration = RfidRegistration::create([
                'user_id' => $student->id,
                'student_id' => $studentId,
                'student_name' => $student->name,
                'rfid_tag' => $rfidTag, // Can be null - will be updated later
                'rfid_registered_at' => $rfidRegisteredAt ?? ($rfidTag ? now() : null),
                'company_id' => $company->id,
                'company_name' => $company->name,
                'application_id' => $validatedAppId,
                'status' => 'linked_to_company', // Always linked since approved
                'metadata' => [
                    'created_during_approval' => true,
                    'created_at' => now()->toDateTimeString(),
                    'linked_at' => now()->toDateTimeString(),
                    'rfid_pending' => empty($rfidTag),
                    'source' => $companyIntern ? 'CompanyIntern' : ($student->rfid_tag ? 'User' : 'Pending'),
                ],
                'registered_by' => auth()->id(),
            ]);
            
            Log::info("Created RfidRegistration for student {$studentId} linked to company {$company->name}");

            // Also update the CompanyIntern record with RFID if not set
            $companyIntern = CompanyIntern::where('student_id', $studentId)
                ->where('company_id', $company->id)
                ->where('status', 'active')
                ->first();

            if ($companyIntern && empty($companyIntern->rfid_tag)) {
                $companyIntern->registerRfid($rfidRegistration->rfid_tag);
                Log::info("RFID {$rfidRegistration->rfid_tag} synced to CompanyIntern record for student {$studentId}");
            }
        } catch (\Exception $e) {
            Log::error("Error syncing RFID with company: " . $e->getMessage(), [
                'student_id' => $student->id,
                'company_id' => $company->id,
                'trace' => $e->getTraceAsString(),
            ]);
        }
    }

    /**
     * Get detailed information for a single company
     * Includes signup credential data synced from CompanySignupCreds
     */
    public function getCompanyDetails($id)
    {
        try {
            $user = Auth::user();
            $studentSkills = $user->skills ?? [];
            $studentFieldOfFocus = $user->field_of_focus ?? null;

            // Normalize field_of_focus to array
            if (is_string($studentFieldOfFocus)) {
                $studentFieldOfFocus = [$studentFieldOfFocus];
            } elseif (!is_array($studentFieldOfFocus)) {
                $studentFieldOfFocus = [];
            }

            if (is_string($studentSkills)) {
                $studentSkills = json_decode($studentSkills, true) ?? [];
            }

            // Try to find company in database first
            $company = Company::where('id', $id)
                ->where('is_active', true)
                ->first();

            // If not found in database, check seeder credentials
            if (!$company) {
                $verifiedCredentials = CompanySignupCreds::getVerifiedCredentials();
                $seederCompany = collect($verifiedCredentials)->firstWhere('id', $id);
                
                if ($seederCompany) {
                    // Return seeder company format
                    return response()->json([
                        'success' => true,
                        'company' => [
                            'id' => 'seeder_' . ($seederCompany['id'] ?? uniqid()),
                            'name' => $seederCompany['company_name'] ?? 'Unknown Company',
                            'company_code' => $seederCompany['company_code'] ?? 'HTI-UNKNOWN',
                            'industry' => $seederCompany['industry'] ?? 'General',
                            'location' => $seederCompany['address'] ?? 'Location not specified',
                            'address' => $seederCompany['address'] ?? 'Location not specified',
                            'description' => $seederCompany['description'] ?? 'No description available',
                            'contact_person' => $seederCompany['contact_person'] ?? 'Not specified',
                            'contact_position' => $seederCompany['contact_position'] ?? 'Not specified',
                            'contact_phone' => $seederCompany['contact_phone'] ?? 'Not specified',
                            'contact_email' => $seederCompany['email'] ?? 'Not specified',
                            'email' => $seederCompany['email'] ?? 'Not specified',
                            'total_slots' => $seederCompany['total_slots'] ?? 5,
                            'available_slots' => $seederCompany['total_slots'] ?? 5,
                            'website' => null,
                            'required_skills' => [],
                            'benefits' => ['Internship opportunity', 'Certificate upon completion'],
                            'rating' => 4.0,
                            'reviews' => 0,
                            'verification_status' => $seederCompany['verification_status'] ?? 'verified',
                            'source' => 'seeder',
                            'skill_match_percentage' => 0,
                            'is_recommended' => false,
                            'recommendation_reason' => '',
                        ],
                    ]);
                }

                return response()->json([
                    'success' => false,
                    'message' => 'Company not found',
                ], 404);
            }

            // Calculate skill match percentage
            $companySkills = is_string($company->required_skills) 
                ? json_decode($company->required_skills, true) 
                : ($company->required_skills ?? []);

            $matchPercentage = 0;
            if (!empty($studentSkills) && !empty($companySkills)) {
                $matchingSkills = array_intersect($studentSkills, $companySkills);
                $matchPercentage = count($companySkills) > 0 
                    ? round((count($matchingSkills) / count($companySkills)) * 100, 1) 
                    : 0;
            }

            // Check if company industry matches student's field of focus
            $isRecommended = false;
            $recommendationReason = '';
            if (!empty($studentFieldOfFocus) && $company->industry) {
                $industryLower = strtolower($company->industry);
                foreach ($studentFieldOfFocus as $field) {
                    $fieldOfFocusLower = strtolower($field);
                    if (str_contains($industryLower, $fieldOfFocusLower) ||
                        str_contains($fieldOfFocusLower, $industryLower) ||
                        similar_text($fieldOfFocusLower, $industryLower) > 3) {
                        $isRecommended = true;
                        $recommendationReason = "Matches your field of focus: {$field}";
                        break;
                    }
                }
            }

            // Prepare benefits array
            $benefits = is_string($company->benefits)
                ? json_decode($company->benefits, true)
                : ($company->benefits ?? ['Internship opportunity', 'Certificate upon completion']);

            return response()->json([
                'success' => true,
                'company' => [
                    'id' => $company->id,
                    'name' => $company->name,
                    'company_code' => $company->company_code,
                    'industry' => $company->industry ?? 'General',
                    'department' => $company->department ?? 'All Departments',
                    'location' => $company->address ?? 'Location not specified',
                    'address' => $company->address ?? 'Location not specified',
                    'description' => $company->description ?? 'No description available',
                    'contact_person' => $company->contact_person ?? 'Not specified',
                    'contact_position' => $company->contact_position ?? 'Not specified',
                    'contact_phone' => $company->contact_phone ?? $company->phone ?? 'Not specified',
                    'contact_email' => $company->contact_email ?? $company->email ?? 'Not specified',
                    'email' => $company->email ?? 'Not specified',
                    'phone' => $company->phone ?? 'Not specified',
                    'total_slots' => $company->total_slots ?? 10,
                    'available_slots' => $company->available_slots ?? 5,
                    'website' => $company->website,
                    'required_skills' => $companySkills,
                    'benefits' => $benefits,
                    'rating' => $company->rating ?? 4.0,
                    'reviews' => $company->reviews ?? 0,
                    'is_active' => $company->is_active,
                    'is_verified' => $company->is_verified ?? true,
                    'verification_status' => 'verified',
                    'skill_match_percentage' => $matchPercentage,
                    'is_recommended' => $isRecommended,
                    'recommendation_reason' => $recommendationReason,
                    'source' => 'database',
                ],
            ]);
        } catch (\Exception $e) {
            Log::error('Error fetching company details: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch company details',
                'error' => $e->getMessage(),
            ], 500);
        }
    }
}
