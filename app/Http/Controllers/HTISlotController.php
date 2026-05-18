<?php

namespace App\Http\Controllers;

use App\Models\Company;
use App\Models\StudentCompanySelection;
use App\Models\CompanyIntern;
use App\Models\Notification;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class HTISlotController extends Controller
{
    /**
     * Get HTI company slot information
     */
    public function getSlotInfo(Request $request)
    {
        try {
            $company = $this->getAuthenticatedCompany();
            
            if (!$company) {
                return response()->json(['success' => false, 'message' => 'Company not found'], 404);
            }

            $filledSlots = CompanyIntern::where('company_id', $company->id)
                ->where('status', 'active')
                ->count();

            return response()->json([
                'success' => true,
                'total_slots' => $company->total_slots ?? 10,
                'available_slots' => $company->available_slots ?? 5,
                'filled_slots' => $filledSlots,
                'is_accepting' => $company->is_accepting ?? true,
            ]);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    /**
     * Update company slot configuration
     */
    public function updateSlots(Request $request)
    {
        try {
            $company = $this->getAuthenticatedCompany();
            
            if (!$company) {
                return response()->json(['success' => false, 'message' => 'Company not found'], 404);
            }

            $validated = $request->validate([
                'total_slots' => 'required|integer|min:1|max:100',
            ]);

            $filledSlots = CompanyIntern::where('company_id', $company->id)
                ->where('status', 'active')
                ->count();

            $totalSlots = $validated['total_slots'];
            $availableSlots = max(0, $totalSlots - $filledSlots);

            $company->update([
                'total_slots' => $totalSlots,
                'available_slots' => $availableSlots,
            ]);

            return response()->json([
                'success' => true,
                'total_slots' => $totalSlots,
                'available_slots' => $availableSlots,
                'filled_slots' => $filledSlots,
                'message' => 'Slot configuration updated successfully',
            ]);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    /**
     * Toggle accepting applications status
     */
    public function toggleAccepting(Request $request)
    {
        try {
            $company = $this->getAuthenticatedCompany();
            
            if (!$company) {
                return response()->json(['success' => false, 'message' => 'Company not found'], 404);
            }

            $validated = $request->validate([
                'is_accepting' => 'required|boolean',
            ]);

            $company->update([
                'is_accepting' => $validated['is_accepting'],
            ]);

            return response()->json([
                'success' => true,
                'is_accepting' => $validated['is_accepting'],
                'message' => $validated['is_accepting'] ? 'Now accepting applications' : 'No longer accepting applications',
            ]);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    /**
     * Get assigned interns
     */
    public function getAssignedInterns(Request $request)
    {
        try {
            $company = $this->getAuthenticatedCompany();
            
            if (!$company) {
                return response()->json(['success' => false, 'message' => 'Company not found'], 404);
            }

            $interns = CompanyIntern::where('company_id', $company->id)
                ->with('user:id,name,student_id,department,course')
                ->get()
                ->map(function ($intern) {
                    return [
                        'id' => $intern->id,
                        'name' => $intern->user->name ?? 'Unknown',
                        'student_id' => $intern->user->student_id ?? 'N/A',
                        'department' => $intern->user->department ?? 'N/A',
                        'course' => $intern->user->course ?? 'N/A',
                        'start_date' => $intern->start_date,
                        'end_date' => $intern->end_date,
                        'status' => $intern->status,
                    ];
                });

            return response()->json([
                'success' => true,
                'interns' => $interns,
            ]);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    /**
     * Get pending student requests
     */
    public function getPendingRequests(Request $request)
    {
        try {
            $company = $this->getAuthenticatedCompany();
            
            if (!$company) {
                return response()->json(['success' => false, 'message' => 'Company not found'], 404);
            }

            $requests = StudentCompanySelection::where('company_id', $company->id)
                ->where('status', 'pending')
                ->with('student:id,name,student_id,department,course')
                ->orderBy('preference_order')
                ->get()
                ->map(function ($selection) {
                    return [
                        'id' => $selection->id,
                        'preference_order' => $selection->preference_order,
                        'submitted_at' => $selection->submitted_at,
                        'student' => [
                            'name' => $selection->student->name ?? 'Unknown',
                            'student_id' => $selection->student->student_id ?? 'N/A',
                            'department' => $selection->student->department ?? 'N/A',
                            'course' => $selection->student->course ?? 'N/A',
                        ],
                    ];
                });

            return response()->json([
                'success' => true,
                'requests' => $requests,
            ]);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    /**
     * Accept a student request
     */
    public function acceptRequest($requestId)
    {
        try {
            $company = $this->getAuthenticatedCompany();
            
            if (!$company) {
                return response()->json(['success' => false, 'message' => 'Company not found'], 404);
            }

            // Check available slots
            if ($company->available_slots <= 0) {
                return response()->json(['success' => false, 'message' => 'No available slots'], 400);
            }

            $selection = StudentCompanySelection::where('id', $requestId)
                ->where('company_id', $company->id)
                ->where('status', 'pending')
                ->first();

            if (!$selection) {
                return response()->json(['success' => false, 'message' => 'Request not found'], 404);
            }

            // Update selection status
            $selection->update([
                'status' => 'approved',
                'reviewed_at' => now(),
            ]);

            // Create company intern record
            CompanyIntern::create([
                'company_id' => $company->id,
                'user_id' => $selection->student_id,
                'student_id' => $selection->user->student_id ?? 'N/A',
                'application_id' => $selection->id,
                'start_date' => now(),
                'end_date' => now()->addMonths(3),
                'status' => 'active',
                'rfid_registered' => false,
            ]);

            // Update company slots
            $company->decrement('available_slots');

            // Notify student
            Notification::create([
                'user_id' => $selection->student_id,
                'student_id' => $selection->user->student_id ?? 'N/A',
                'title' => 'Company Selection Approved',
                'message' => "Congratulations! Your selection for {$company->name} has been approved.",
                'type' => 'success',
                'is_read' => false,
            ]);

            // Reject other pending selections from this student
            StudentCompanySelection::where('student_id', $selection->student_id)
                ->where('id', '!=', $requestId)
                ->where('status', 'pending')
                ->update([
                    'status' => 'rejected',
                    'reviewed_at' => now(),
                    'rejection_reason' => 'Another selection was approved',
                ]);

            return response()->json([
                'success' => true,
                'message' => 'Student accepted successfully',
            ]);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    /**
     * Decline a student request
     */
    public function declineRequest($requestId)
    {
        try {
            $company = $this->getAuthenticatedCompany();
            
            if (!$company) {
                return response()->json(['success' => false, 'message' => 'Company not found'], 404);
            }

            $selection = StudentCompanySelection::where('id', $requestId)
                ->where('company_id', $company->id)
                ->where('status', 'pending')
                ->first();

            if (!$selection) {
                return response()->json(['success' => false, 'message' => 'Request not found'], 404);
            }

            $selection->update([
                'status' => 'rejected',
                'reviewed_at' => now(),
                'rejection_reason' => 'Company capacity reached or requirements not met',
            ]);

            // Notify student
            Notification::create([
                'user_id' => $selection->student_id,
                'student_id' => $selection->user->student_id ?? 'N/A',
                'title' => 'Company Selection Declined',
                'message' => "Your selection for {$company->name} was not approved. Please select another company.",
                'type' => 'warning',
                'is_read' => false,
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Request declined successfully',
            ]);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    /**
     * Remove an intern
     */
    public function removeIntern($internId)
    {
        try {
            $company = $this->getAuthenticatedCompany();
            
            if (!$company) {
                return response()->json(['success' => false, 'message' => 'Company not found'], 404);
            }

            $intern = CompanyIntern::where('id', $internId)
                ->where('company_id', $company->id)
                ->first();

            if (!$intern) {
                return response()->json(['success' => false, 'message' => 'Intern not found'], 404);
            }

            $intern->update([
                'status' => 'completed',
                'end_date' => now(),
            ]);

            // Free up slot
            $company->increment('available_slots');

            // Notify student
            Notification::create([
                'user_id' => $intern->user_id,
                'student_id' => $intern->student_id ?? 'N/A',
                'title' => 'Internship Completed',
                'message' => "Your internship at {$company->name} has been marked as completed.",
                'type' => 'info',
                'is_read' => false,
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Intern removed successfully',
            ]);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    /**
     * Get authenticated company
     */
    private function getAuthenticatedCompany()
    {
        // Check if a Company is authenticated via Laravel's auth
        if (auth()->check()) {
            $user = auth()->user();
            // If the authenticated user is a Company model
            if ($user instanceof Company) {
                return $user;
            }
        }
        
        // Fallback: check session variables (legacy support)
        $companyId = session('hti_company_id') ?? session('hti_id');
        if ($companyId) {
            return Company::find($companyId);
        }
        
        // Last resort: return first active company with warning
        \Log::warning('HTISlotController: No authenticated company found, returning first active company');
        return Company::where('is_active', true)->first();
    }

    /**
     * Get all companies with slot information (Admin view)
     */
    public function getAllCompaniesSlots(Request $request)
    {
        try {
            $companies = Company::withCount([
                'applications as total_applications',
                'applications as pending_applications' => function ($query) {
                    $query->where('status', 'pending');
                },
                'applications as accepted_applications' => function ($query) {
                    $query->where('status', 'accepted');
                }
            ])
            ->with(['users' => function($query) {
                $query->where('is_active', true);
            }])
            ->orderBy('name')
            ->get()
            ->map(function ($company) {
                $filledSlots = CompanyIntern::where('company_id', $company->id)
                    ->where('status', 'active')
                    ->count();

                return [
                    'id' => $company->id,
                    'name' => $company->name,
                    'company_code' => $company->company_code,
                    'industry' => $company->industry,
                    'is_active' => $company->is_active,
                    'is_verified' => $company->is_verified,
                    'total_slots' => $company->total_slots ?? 0,
                    'available_slots' => max(0, ($company->total_slots ?? 0) - $filledSlots),
                    'filled_slots' => $filledSlots,
                    'is_accepting' => $company->is_accepting ?? true,
                    'total_applications' => $company->total_applications ?? 0,
                    'pending_applications' => $company->pending_applications ?? 0,
                    'accepted_applications' => $company->accepted_applications ?? 0,
                    'contact_person' => $company->contact_person,
                    'contact_email' => $company->contact_email,
                    'active_users_count' => $company->users->count(),
                ];
            });

            // Calculate totals
            $totals = [
                'total_companies' => $companies->count(),
                'active_companies' => $companies->where('is_active', true)->count(),
                'total_slots' => $companies->sum('total_slots'),
                'total_filled' => $companies->sum('filled_slots'),
                'total_available' => $companies->sum('available_slots'),
                'total_pending_requests' => $companies->sum('pending_applications'),
            ];

            return response()->json([
                'success' => true,
                'companies' => $companies,
                'totals' => $totals,
            ]);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    /**
     * Update specific company slots (Admin function)
     */
    public function updateCompanySlots(Request $request, $companyId)
    {
        try {
            $validated = $request->validate([
                'total_slots' => 'required|integer|min:0|max:500',
                'is_accepting' => 'boolean',
            ]);

            $company = Company::find($companyId);
            
            if (!$company) {
                return response()->json(['success' => false, 'message' => 'Company not found'], 404);
            }

            $filledSlots = CompanyIntern::where('company_id', $company->id)
                ->where('status', 'active')
                ->count();

            $totalSlots = $validated['total_slots'];
            
            // Prevent reducing slots below filled count
            if ($totalSlots < $filledSlots) {
                return response()->json([
                    'success' => false, 
                    'message' => "Cannot reduce slots below filled count ({$filledSlots})"
                ], 400);
            }

            $availableSlots = $totalSlots - $filledSlots;

            $updateData = [
                'total_slots' => $totalSlots,
                'available_slots' => $availableSlots,
            ];

            if (isset($validated['is_accepting'])) {
                $updateData['is_accepting'] = $validated['is_accepting'];
            }

            $company->update($updateData);

            return response()->json([
                'success' => true,
                'company' => [
                    'id' => $company->id,
                    'name' => $company->name,
                    'total_slots' => $totalSlots,
                    'available_slots' => $availableSlots,
                    'filled_slots' => $filledSlots,
                    'is_accepting' => $company->is_accepting ?? true,
                ],
                'message' => 'Company slots updated successfully',
            ]);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    /**
     * Toggle company accepting status (Admin function)
     */
    public function toggleCompanyAccepting(Request $request, $companyId)
    {
        try {
            $validated = $request->validate([
                'is_accepting' => 'required|boolean',
            ]);

            $company = Company::find($companyId);
            
            if (!$company) {
                return response()->json(['success' => false, 'message' => 'Company not found'], 404);
            }

            $company->update([
                'is_accepting' => $validated['is_accepting'],
            ]);

            return response()->json([
                'success' => true,
                'is_accepting' => $validated['is_accepting'],
                'message' => $validated['is_accepting'] 
                    ? "{$company->name} is now accepting applications" 
                    : "{$company->name} is no longer accepting applications",
            ]);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    /**
     * Get company slot details with assigned interns
     */
    public function getCompanySlotDetails(Request $request, $companyId)
    {
        try {
            $company = Company::find($companyId);
            
            if (!$company) {
                return response()->json(['success' => false, 'message' => 'Company not found'], 404);
            }

            $filledSlots = CompanyIntern::where('company_id', $company->id)
                ->where('status', 'active')
                ->count();

            $assignedInterns = CompanyIntern::where('company_id', $company->id)
                ->where('status', 'active')
                ->with('user:id,name,student_id,department,course,email')
                ->get()
                ->map(function ($intern) {
                    return [
                        'id' => $intern->id,
                        'name' => $intern->user->name ?? 'Unknown',
                        'student_id' => $intern->user->student_id ?? 'N/A',
                        'department' => $intern->user->department ?? 'N/A',
                        'course' => $intern->user->course ?? 'N/A',
                        'email' => $intern->user->email ?? 'N/A',
                        'start_date' => $intern->start_date,
                        'end_date' => $intern->end_date,
                        'status' => $intern->status,
                    ];
                });

            $pendingRequests = StudentCompanySelection::where('company_id', $company->id)
                ->where('status', 'pending')
                ->with('student:id,name,student_id,department,course')
                ->orderBy('preference_order')
                ->get()
                ->map(function ($selection) {
                    return [
                        'id' => $selection->id,
                        'preference_order' => $selection->preference_order,
                        'submitted_at' => $selection->submitted_at,
                        'student' => [
                            'name' => $selection->student->name ?? 'Unknown',
                            'student_id' => $selection->student->student_id ?? 'N/A',
                            'department' => $selection->student->department ?? 'N/A',
                            'course' => $selection->student->course ?? 'N/A',
                        ],
                    ];
                });

            return response()->json([
                'success' => true,
                'company' => [
                    'id' => $company->id,
                    'name' => $company->name,
                    'company_code' => $company->company_code,
                    'industry' => $company->industry,
                    'total_slots' => $company->total_slots ?? 0,
                    'available_slots' => max(0, ($company->total_slots ?? 0) - $filledSlots),
                    'filled_slots' => $filledSlots,
                    'is_accepting' => $company->is_accepting ?? true,
                    'is_active' => $company->is_active,
                    'is_verified' => $company->is_verified,
                    'contact_person' => $company->contact_person,
                    'contact_email' => $company->contact_email,
                    'contact_phone' => $company->contact_phone,
                ],
                'assigned_interns' => $assignedInterns,
                'pending_requests' => $pendingRequests,
            ]);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    /**
     * Bulk update company slots (Admin function)
     */
    public function bulkUpdateSlots(Request $request)
    {
        try {
            $validated = $request->validate([
                'updates' => 'required|array',
                'updates.*.company_id' => 'required|integer|exists:companies,id',
                'updates.*.total_slots' => 'required|integer|min:0|max:500',
            ]);

            $results = [];
            $errors = [];

            foreach ($validated['updates'] as $update) {
                try {
                    $company = Company::find($update['company_id']);
                    $filledSlots = CompanyIntern::where('company_id', $company->id)
                        ->where('status', 'active')
                        ->count();

                    if ($update['total_slots'] < $filledSlots) {
                        $errors[] = "{$company->name}: Cannot reduce below filled count ({$filledSlots})";
                        continue;
                    }

                    $company->update([
                        'total_slots' => $update['total_slots'],
                        'available_slots' => $update['total_slots'] - $filledSlots,
                    ]);

                    $results[] = [
                        'company_id' => $company->id,
                        'name' => $company->name,
                        'total_slots' => $update['total_slots'],
                        'filled_slots' => $filledSlots,
                    ];
                } catch (\Exception $e) {
                    $errors[] = "Company ID {$update['company_id']}: {$e->getMessage()}";
                }
            }

            return response()->json([
                'success' => true,
                'updated' => $results,
                'errors' => $errors,
                'message' => count($results) . ' companies updated' . (count($errors) > 0 ? ', ' . count($errors) . ' errors' : ''),
            ]);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }
}
