<?php

namespace App\Http\Controllers;

use App\Models\Announcement;
use App\Models\Application;
use App\Models\Company;
use App\Models\User;
use App\Models\Department;
use App\Models\Section;
use App\Models\RfidRegistration;
use App\Models\CompanyIntern;
use App\Models\CoordinatorFile;
use App\Models\StudentEvaluationFile;
use App\Services\FileStorageService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;

class CoordinatorController extends Controller
{
    private $fileStorage;

    public function __construct(FileStorageService $fileStorage)
    {
        $this->fileStorage = $fileStorage;
    }

    /**
     * Display the coordinator dashboard
     */
    public function dashboard(Request $request)
    {
        $useDatabase = true;
        $pendingApplications = null;
        $recentApplications = null;
        $announcements = null;

        // Fetch coordinator data from database
        $coordinatorId = $request->session()->get('coordinator_id');
        $coordinator = null;
        
        if ($coordinatorId) {
            $coordinator = User::where('id', $coordinatorId)
                              ->where('role', 'coordinator')
                              ->first();
        }
        
        // Build coordinator data array with correct coordinator information
        $coordinatorData = [
            'name' => $coordinator?->name ?? $request->session()->get('coordinator_name', 'Coordinator'),
            'email' => $coordinator?->email ?? $request->session()->get('coordinator_email', ''),
            'coordinatorId' => $coordinator?->employee_id ?? 'COORD-2026-001',
            'employee_id' => $coordinator?->employee_id ?? 'COORD-2026-001',
            'department' => $coordinator?->department ?? 'College of Engineering',
            'phone' => $coordinator?->phone ?? '',
            'role' => 'coordinator',
            'is_active' => $coordinator?->is_active ?? true,
            'verification_status' => $coordinator?->verification_status ?? 'verified',
            'verified_at' => $coordinator?->verified_at?->toISOString(),
            'enrolled_at' => $coordinator?->enrolled_at?->toISOString(),
        ];

        try {
            // Try to get data from database
            $pendingApplications = Application::where('status', 'pending')->get();
            $recentApplications = Application::orderBy('created_at', 'desc')->take(10)->get();
            $announcements = Announcement::where('author_type', 'coordinator')
                                        ->orderBy('created_at', 'desc')
                                        ->take(5)
                                        ->get();
            
            \Log::info('Coordinator Dashboard - Database Query:', [
                'pending_count' => $pendingApplications->count(),
                'recent_count' => $recentApplications->count(),
                'all_applications' => Application::count()
            ]);
        } catch (\Exception $e) {
            \Log::error('Database error in coordinator dashboard: ' . $e->getMessage());
            $useDatabase = false;
        }

        // If database failed or returned no data, use file storage
        if (!$useDatabase || $pendingApplications->count() === 0 && $recentApplications->count() === 0) {
            \Log::info('Using file storage fallback for coordinator dashboard');
            $pendingApplications = $this->fileStorage->getApplicationsByStatus('pending');
            $recentApplications = $this->fileStorage->getApplications()->take(10);
            $announcements = $this->fileStorage->getAnnouncements()->take(5);
            
            \Log::info('File storage results:', [
                'pending_count' => $pendingApplications->count(),
                'recent_count' => $recentApplications->count()
            ]);
        }
        
        return view('dashboards.coordinator', compact(
            'pendingApplications',
            'recentApplications', 
            'announcements',
            'coordinatorData'
        ));
    }

    /**
     * Store a new announcement
     */
    public function storeAnnouncement(Request $request)
    {
        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'content' => 'required|string',
            'link' => 'nullable|url|max:500',
            'expires_at' => 'nullable|date|after:now'
        ]);

        try {
            // Get the actual coordinator ID and info from session
            $coordinatorId = $request->session()->get('coordinator_id') ?? auth()->id();
            $coordinator = User::find($coordinatorId);
            
            if (!$coordinator || $coordinator->role !== 'coordinator') {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized - Coordinator not found'
                ], 403);
            }

            Announcement::create([
                'title' => $validated['title'],
                'content' => $validated['content'],
                'link' => $validated['link'] ?? null,
                'author_type' => 'coordinator',
                'author_id' => $coordinatorId,
                'coordinator_id' => $coordinatorId, // Target this coordinator's students
                'author_name' => $coordinator->name,
                'expires_at' => $validated['expires_at'] ?? null,
                'is_active' => true
            ]);

            // Clear announcement cache
            $this->clearAnnouncementCache();

            return response()->json([
                'success' => true,
                'message' => 'Announcement posted successfully!',
                'announcement' => [
                    'title' => $validated['title'],
                    'content' => $validated['content'],
                    'link' => $validated['link'] ?? null,
                    'author_name' => $coordinator->name,
                    'formatted_date' => now()->format('F d, Y'),
                    'formatted_time' => now()->format('g:i A')
                ]
            ]);
        } catch (\Exception $e) {
            \Log::error('Announcement posting error: ' . $e->getMessage());
            
            // Fallback to file storage
            $this->fileStorage->createAnnouncement([
                ...$validated,
                'author_type' => 'coordinator',
                'author_name' => $request->session()->get('coordinator_name', 'Coordinator'),
                'coordinator_id' => $request->session()->get('coordinator_id')
            ]);
            
            return response()->json([
                'success' => true,
                'message' => 'Announcement posted successfully! (Using file storage)',
                'announcement' => [
                    'title' => $validated['title'],
                    'content' => $validated['content'],
                    'link' => $validated['link'] ?? null,
                    'author_name' => $request->session()->get('coordinator_name', 'Coordinator'),
                    'formatted_date' => now()->format('F d, Y'),
                    'formatted_time' => now()->format('g:i A')
                ]
            ]);
        }
    }

    /**
     * Find company by name with robust matching logic
     * This ensures we can match company names even with slight variations
     */
    private function findCompanyByName(string $companyName): ?\App\Models\Company
    {
        // 1. Try exact match (case-insensitive)
        $company = \App\Models\Company::whereRaw('LOWER(name) = LOWER(?)', [$companyName])->first();
        if ($company) {
            return $company;
        }

        // 2. Try partial match - application name contains company name
        $company = \App\Models\Company::whereRaw('LOWER(name) LIKE LOWER(?)', ['%' . $companyName . '%'])->first();
        if ($company) {
            return $company;
        }

        // 3. Try partial match - company name contains application name
        $company = \App\Models\Company::whereRaw('LOWER(?) LIKE CONCAT(\'%\', LOWER(name), \'%\')', [$companyName])->first();
        if ($company) {
            return $company;
        }

        // 4. Try word-by-word matching (for cases like "MMSU IT" vs "Mariano Marcos State University - IT Department")
        $words = explode(' ', strtolower($companyName));
        $words = array_filter($words, fn($w) => strlen($w) > 2); // Only words longer than 2 chars
        
        if (!empty($words)) {
            $query = \App\Models\Company::query();
            foreach ($words as $word) {
                $query->orWhereRaw('LOWER(name) LIKE LOWER(?)', ['%' . $word . '%']);
            }
            $company = $query->first();
            if ($company) {
                return $company;
            }
        }

        // 5. Try company_code matching if the name looks like a code (e.g., "HTI-001")
        if (preg_match('/^HTI-\d+$/i', $companyName)) {
            $company = \App\Models\Company::where('company_code', strtoupper($companyName))->first();
            if ($company) {
                return $company;
            }
        }

        return null;
    }

    /**
     * Create or find a company for an application
     * This ensures we always have a valid company record for CompanyIntern creation
     */
    private function ensureCompanyForApplication(\App\Models\Application $application): ?\App\Models\Company
    {
        // First try to find existing company
        $company = $this->findCompanyByName($application->company_name);
        if ($company) {
            return $company;
        }

        // If no company found, create a new one based on the application data
        try {
            $companyCode = 'HTI-' . strtoupper(substr(md5($application->company_name), 0, 6));
            
            // Check if a company with this code already exists
            $existingCompany = \App\Models\Company::where('company_code', $companyCode)->first();
            if ($existingCompany) {
                return $existingCompany;
            }

            // Create a new company
            $company = \App\Models\Company::create([
                'name' => $application->company_name,
                'company_code' => $companyCode,
                'email' => 'contact@' . str_replace(' ', '', strtolower($application->company_name)) . '.com',
                'password' => \Hash::make('hti123456'),
                'phone' => $application->company_phone ?? 'N/A',
                'address' => $application->company_address ?? 'Address not specified',
                'industry' => 'Internship Partner',
                'total_slots' => 10,
                'available_slots' => 9, // Will be decremented when intern is assigned
                'is_active' => true,
                'is_verified' => true,
                'description' => 'Company added automatically from application: ' . $application->company_name,
            ]);

            \Log::info('Auto-created company from application', [
                'company_id' => $company->id,
                'company_name' => $company->name,
                'company_code' => $company->company_code,
                'application_id' => $application->id,
            ]);

            return $company;
        } catch (\Exception $e) {
            \Log::error('Failed to auto-create company: ' . $e->getMessage(), [
                'application_id' => $application->id,
                'company_name' => $application->company_name,
            ]);
            return null;
        }
    }

    /**
     * Approve an application
     */
    public function approveApplication(Request $request, $id)
    {
        try {
            $application = Application::findOrFail($id);
            
            // Check if student already has an ACCEPTED application elsewhere
            // Auto-decline the existing one before accepting the new application
            $existingAccepted = Application::where('student_id', $application->student_id)
                                          ->where('status', 'accepted')
                                          ->where('id', '!=', $application->id)
                                          ->first();
            
            if ($existingAccepted) {
                \Log::info('Auto-declining existing accepted application before approving new one', [
                    'new_application_id' => $application->id,
                    'existing_accepted_id' => $existingAccepted->id,
                    'student_id' => $application->student_id,
                    'existing_company' => $existingAccepted->company_name,
                    'new_company' => $application->company_name,
                ]);
                
                // Decline the existing accepted application
                $existingAccepted->status = 'declined';
                $existingAccepted->notes = ($existingAccepted->notes ?? '') . "\n\n[Auto-declined: Student was reassigned to " . 
                                              $application->company_name . " on " . now()->format('Y-m-d H:i:s') . ". Previous internship at {$existingAccepted->company_name} was cancelled.]";
                $existingAccepted->save();
                
                // Also deactivate the CompanyIntern record for the old company
                $oldCompanyIntern = \App\Models\CompanyIntern::where('application_id', $existingAccepted->id)
                    ->where('student_id', $application->student_id)
                    ->where('status', 'active')
                    ->first();
                
                if ($oldCompanyIntern) {
                    $oldCompanyIntern->status = 'cancelled';
                    $oldCompanyIntern->save();
                    
                    // Increment available slots back
                    $oldCompany = \App\Models\Company::find($oldCompanyIntern->company_id);
                    if ($oldCompany) {
                        $oldCompany->increment('available_slots');
                    }
                    
                    \Log::info('Deactivated old CompanyIntern record', [
                        'company_intern_id' => $oldCompanyIntern->id,
                        'old_company_id' => $oldCompanyIntern->company_id,
                    ]);
                }
                
                // Create notification for student about the reassignment
                try {
                    \App\Models\Notification::create([
                        'student_id' => $application->student_id,
                        'title' => 'Internship Reassigned',
                        'message' => "Your previous internship at {$existingAccepted->company_name} has been cancelled. You are being reassigned to {$application->company_name}.",
                        'type' => 'application_reassigned',
                        'notifiable_type' => Application::class,
                        'notifiable_id' => $existingAccepted->id,
                    ]);
                } catch (\Exception $notifyError) {
                    \Log::error('Failed to create reassignment notification: ' . $notifyError->getMessage());
                }
            }
            
            // Find or create the company - ENSURE we have a valid company
            $company = $this->ensureCompanyForApplication($application);
            
            // Check if company has available slots
            if ($company && $company->available_slots <= 0) {
                // Auto-reject if slots are full
                $application->status = 'declined';
                $application->notes = ($application->notes ?? '') . "\n\n[Auto-rejected: Company slots are full on " . now()->format('Y-m-d H:i:s') . "]";
                $application->save();
                
                // Create notification for student about rejection
                \App\Models\Notification::create([
                    'student_id' => $application->student_id,
                    'title' => 'Application Auto-Rejected',
                    'message' => "Your application for {$application->position} at {$application->company_name} was automatically rejected because the company has no available slots.",
                    'type' => 'application_declined',
                    'notifiable_type' => Application::class,
                    'notifiable_id' => $application->id,
                ]);
                
                \Log::info('Application auto-rejected due to full slots', [
                    'application_id' => $application->id,
                    'company_id' => $company->id,
                    'company_name' => $company->name,
                ]);
                
                return response()->json([
                    'success' => false,
                    'message' => 'Application auto-rejected: Company has no available slots.',
                    'auto_rejected' => true
                ]);
            }
            
            $application->status = 'accepted';
            $application->notes = ($application->notes ?? '') . "\n\nApproved by coordinator on " . now()->format('Y-m-d H:i:s');
            $application->save();

            // Find the user by student_id
            $user = \App\Models\User::where('student_id', $application->student_id)->first();
            
            // Determine position: use application position, or fall back to user's field_of_focus
            $position = $application->position;
            if (empty($position) && $user && !empty($user->field_of_focus)) {
                $position = $user->field_of_focus;
            }
            if (empty($position)) {
                $position = 'Intern';
            }
            
            // Create CompanyIntern record linking the intern to the company
            // THIS IS CRITICAL - Always create the CompanyIntern record
            if ($company) {
                // Check if CompanyIntern already exists for this student/company
                $existingIntern = \App\Models\CompanyIntern::where('company_id', $company->id)
                    ->where('student_id', $application->student_id)
                    ->where('status', 'active')
                    ->first();
                
                if ($existingIntern) {
                    \Log::info('CompanyIntern already exists, updating instead', ['intern_id' => $existingIntern->id]);
                    $existingIntern->update([
                        'application_id' => $application->id,
                        'approved_by' => auth()->id() ?? 1,
                        'approved_at' => now(),
                        'position' => $position,
                    ]);
                    $companyIntern = $existingIntern;
                } else {
                    $companyIntern = \App\Models\CompanyIntern::create([
                        'company_id' => $company->id,
                        'student_id' => $application->student_id,
                        'user_id' => $user?->id,
                        'application_id' => $application->id,
                        'approved_by' => auth()->id() ?? 1,
                        'position' => $position,
                        'department' => $user?->department ?? 'General',
                        'student_email' => $application->student_email,
                        'student_phone' => $user?->phone,
                        'student_name' => $application->student_name,
                        'status' => 'active',
                        'approved_at' => now(),
                        'start_date' => $user?->start_date ?? now(),
                        'end_date' => $user?->end_date,
                        'credentials_snapshot' => [
                            'name' => $application->student_name,
                            'email' => $application->student_email,
                            'student_id' => $application->student_id,
                            'department' => $user?->department,
                            'course' => $user?->course,
                            'gender' => $user?->gender,
                            'phone' => $user?->phone,
                        ],
                    ]);
                    
                    // Decrement available slots
                    $company->decrement('available_slots');
                }
                
                \Log::info('CompanyIntern created/updated for approved application', [
                    'company_intern_id' => $companyIntern->id,
                    'company_id' => $company->id,
                    'company_name' => $company->name,
                    'student_id' => $application->student_id,
                    'student_name' => $application->student_name,
                ]);

                // Sync RFID registration with company when student is accepted
                if ($user) {
                    $this->syncRfidWithCompany($user, $company, $application->id);
                }
            } else {
                // This should never happen now with ensureCompanyForApplication
                \Log::error('CRITICAL: Company not found and could not be auto-created for approved application', [
                    'application_id' => $application->id,
                    'company_name' => $application->company_name,
                ]);
            }

            // Create notification for student with detailed information
            try {
                // Debug: Log the student_id being used
                \Log::info('Creating acceptance notification', [
                    'application_student_id' => $application->student_id,
                    'application_student_email' => $application->student_email,
                    'application_student_name' => $application->student_name,
                ]);
                
                // Find the actual user to ensure we use the correct student_id
                $user = \App\Models\User::where('email', $application->student_email)
                    ->orWhere('student_id', $application->student_id)
                    ->first();
                
                $correctStudentId = $user?->student_id ?? $application->student_id;
                
                if ($user && $user->student_id !== $application->student_id) {
                    \Log::warning('Student ID mismatch detected', [
                        'application_student_id' => $application->student_id,
                        'user_student_id' => $user->student_id,
                        'email' => $application->student_email,
                    ]);
                }
                
                $notification = \App\Models\Notification::create([
                    'student_id' => $correctStudentId,
                    'title' => 'Application Accepted!',
                    'message' => "Congratulations! Your application for {$application->position} at {$application->company_name} has been approved by the coordinator. You are now assigned to this company for your internship.",
                    'type' => 'application_accepted',
                    'notifiable_type' => Application::class,
                    'notifiable_id' => $application->id,
                ]);
                
                \Log::info('Notification created successfully for student', [
                    'notification_id' => $notification->id,
                    'student_id' => $notification->student_id,
                    'type' => $notification->type
                ]);
            } catch (\Exception $notifyError) {
                \Log::error('Failed to create notification: ' . $notifyError->getMessage(), [
                    'student_id' => $application->student_id,
                    'error' => $notifyError->getTraceAsString()
                ]);
            }

            // Create notification for HTI company (real-time notification)
            if ($company) {
                \App\Models\CompanyNotification::notifyApplicationAccepted(
                    $company->id,
                    $application,
                    $application->student_name
                );
                
                \Log::info('HTI Company notified of accepted application', [
                    'company_id' => $company->id,
                    'company_name' => $company->name,
                    'application_id' => $application->id,
                ]);
            }
            
            // Auto-cancel all other pending applications from this student
            // Since they were accepted to this company, their other applications are no longer needed
            $cancelledCount = $this->cancelOtherPendingApplications($application);
            
            // Clear coordinator's intern count cache for real-time update
            self::clearInternCountCache(auth()->id() ?? $request->session()->get('coordinator_id', 1));

            // Return JSON response for API/AJAX requests, redirect for web requests
            if ($request->expectsJson() || $request->ajax() || $request->header('X-Requested-With') === 'XMLHttpRequest') {
                $responseMessage = 'Application approved successfully!';
                if ($cancelledCount > 0) {
                    $responseMessage .= " {$cancelledCount} other pending application" . ($cancelledCount > 1 ? 's were' : ' was') . " automatically cancelled.";
                }
                
                return response()->json([
                    'success' => true,
                    'message' => $responseMessage,
                    'cancelled_applications_count' => $cancelledCount,
                    'application' => [
                        'id' => $application->id,
                        'status' => 'accepted',
                        'student_name' => $application->student_name,
                        'company_name' => $application->company_name,
                    ]
                ]);
            }

            return redirect()->route('coordinator.dashboard')
                            ->with('success', 'Application approved successfully!');
        } catch (\Exception $e) {
            \Log::error('Application approval error: ' . $e->getMessage());
            
            // Fallback to file storage
            $this->fileStorage->updateApplicationStatus($id, 'accepted', 'Approved by coordinator on ' . now()->format('Y-m-d H:i:s'));
            
            if ($request->expectsJson() || $request->ajax() || $request->header('X-Requested-With') === 'XMLHttpRequest') {
                return response()->json([
                    'success' => true,
                    'message' => 'Application approved successfully! (Using file storage)',
                ]);
            }
            
            return redirect()->route('coordinator.dashboard')
                            ->with('success', 'Application approved successfully! (Using file storage)');
        }
    }

    /**
     * Decline an application
     */
    public function declineApplication(Request $request, $id)
    {
        $validated = $request->validate([
            'reason' => 'required|string|max:500',
            'rejected_document_types' => 'nullable|array',
            'rejected_document_types.*' => 'string',
            'rejection_reason_category' => 'nullable|string|in:incomplete_requirements,not_qualified,other'
        ]);

        try {
            $application = Application::findOrFail($id);
            $application->status = 'rejected';
            $application->notes = ($application->notes ?? '') . "\n\nDeclined by coordinator on " . now()->format('Y-m-d H:i:s') . 
                                  "\nReason: " . $validated['reason'];
            
            // Store rejected document types if provided
            if (!empty($validated['rejected_document_types'])) {
                $application->rejected_document_types = $validated['rejected_document_types'];
            }
            
            // Store rejection reason category if provided
            if (!empty($validated['rejection_reason_category'])) {
                $application->rejection_reason_category = $validated['rejection_reason_category'];
            }
            
            $application->save();

            // If document types were specified, mark those documents as rejected
            $rejectedDocCount = 0;
            if (!empty($validated['rejected_document_types'])) {
                foreach ($validated['rejected_document_types'] as $docType) {
                    $docs = \App\Models\StudentDocument::where('student_id', $application->student_id)
                        ->where('document_type', $docType)
                        ->whereIn('status', ['pending', 'verified'])
                        ->get();
                    
                    foreach ($docs as $doc) {
                        $doc->reject(
                            auth()->id() ?? $request->session()->get('coordinator_id', 1),
                            "Document rejected due to application rejection. Reason: " . $validated['reason'] . ". Please reupload this document."
                        );
                        $rejectedDocCount++;
                    }
                }
            }

            // Create notification for student with error handling
            $notificationMessage = "Your application for {$application->position} at {$application->company_name} has been rejected. Reason: " . $validated['reason'];
            
            // Add message about required document reuploads
            if (!empty($validated['rejected_document_types'])) {
                $docList = implode(', ', $validated['rejected_document_types']);
                $notificationMessage .= "\n\nDocuments that must be reuploaded: " . $docList;
            }
            
            try {
                \App\Models\Notification::create([
                    'student_id' => $application->student_id,
                    'title' => 'Application Rejected',
                    'message' => $notificationMessage,
                    'type' => 'application_rejected',
                    'notifiable_type' => Application::class,
                    'notifiable_id' => $application->id,
                ]);
                
                \Log::info('Rejection notification created for student', [
                    'student_id' => $application->student_id,
                    'application_id' => $application->id,
                    'type' => 'application_rejected',
                    'rejected_documents' => $validated['rejected_document_types'] ?? []
                ]);
            } catch (\Exception $notifyError) {
                \Log::error('Failed to create rejection notification: ' . $notifyError->getMessage());
            }
            
            // If rejection is due to incomplete requirements, cancel ALL other pending applications
            $cancelledCount = 0;
            if ($validated['rejection_reason_category'] === 'incomplete_requirements') {
                $cancelledCount = $this->rejectAllOtherApplications($application, $validated['reason']);
            }
            
            // Clear coordinator's intern count cache for real-time update
            self::clearInternCountCache(auth()->id() ?? $request->session()->get('coordinator_id', 1));

            // Return JSON response for API/AJAX requests
            if ($request->expectsJson() || $request->ajax() || $request->header('X-Requested-With') === 'XMLHttpRequest') {
                $responseMessage = 'Application declined successfully!';
                if ($rejectedDocCount > 0) {
                    $responseMessage .= " {$rejectedDocCount} document(s) marked for reupload.";
                }
                if ($cancelledCount > 0) {
                    $responseMessage .= " {$cancelledCount} other application(s) cancelled due to incomplete requirements.";
                }
                
                return response()->json([
                    'success' => true,
                    'message' => $responseMessage,
                    'application' => [
                        'id' => $application->id,
                        'status' => 'rejected',
                        'student_name' => $application->student_name,
                        'company_name' => $application->company_name,
                    ],
                    'rejected_documents' => $validated['rejected_document_types'] ?? [],
                    'cancelled_applications_count' => $cancelledCount
                ]);
            }

            return redirect()->route('coordinator.dashboard')
                            ->with('success', 'Application declined successfully!');
        } catch (\Exception $e) {
            \Log::error('Application decline error: ' . $e->getMessage());
            
            // Fallback to file storage
            $notes = "Declined by coordinator on " . now()->format('Y-m-d H:i:s') . "\nReason: " . $validated['reason'];
            $this->fileStorage->updateApplicationStatus($id, 'rejected', $notes);
            
            if ($request->expectsJson() || $request->ajax() || $request->header('X-Requested-With') === 'XMLHttpRequest') {
                return response()->json([
                    'success' => true,
                    'message' => 'Application declined successfully! (Using file storage)',
                ]);
            }
            
            return redirect()->route('coordinator.dashboard')
                            ->with('success', 'Application declined successfully! (Using file storage)');
        }
    }
    
    /**
     * Reject all other pending applications from a student due to incomplete requirements
     */
    private function rejectAllOtherApplications(Application $rejectedApplication, string $reason): int
    {
        try {
            // Find all other pending applications from this student (excluding the already rejected one)
            $otherPendingApps = Application::where('student_id', $rejectedApplication->student_id)
                                          ->where('status', 'pending')
                                          ->where('id', '!=', $rejectedApplication->id)
                                          ->get();
            
            $rejectedCount = 0;
            
            foreach ($otherPendingApps as $pendingApp) {
                // Reject the pending application
                $pendingApp->status = 'rejected';
                $pendingApp->notes = ($pendingApp->notes ?? '') . "\n\n[Auto-rejected: Student was rejected from " . 
                                      $rejectedApplication->company_name . " due to incomplete requirements on " . now()->format('Y-m-d H:i:s') . 
                                      ". All applications were automatically cancelled. Please complete all requirements before reapplying.]";
                $pendingApp->rejection_reason_category = 'incomplete_requirements';
                $pendingApp->save();
                
                // Create notification for student about the rejection
                try {
                    \App\Models\Notification::create([
                        'student_id' => $pendingApp->student_id,
                        'title' => 'Application Auto-Rejected',
                        'message' => "Your application for {$pendingApp->position} at {$pendingApp->company_name} has been automatically rejected because your application to {$rejectedApplication->company_name} was rejected due to incomplete requirements. Please complete all requirements before reapplying.",
                        'type' => 'application_rejected',
                        'notifiable_type' => Application::class,
                        'notifiable_id' => $pendingApp->id,
                    ]);
                } catch (\Exception $notifyError) {
                    \Log::error('Failed to create auto-rejection notification: ' . $notifyError->getMessage());
                }
                
                $rejectedCount++;
                
                \Log::info('Auto-rejected pending application due to incomplete requirements', [
                    'rejected_application_id' => $pendingApp->id,
                    'student_id' => $pendingApp->student_id,
                    'rejected_company' => $rejectedApplication->company_name,
                    'pending_company' => $pendingApp->company_name,
                ]);
            }
            
            return $rejectedCount;
        } catch (\Exception $e) {
            \Log::error('Error in rejectAllOtherApplications: ' . $e->getMessage());
            return 0;
        }
    }

    /**
     * Cancel all other pending applications from a student when they are accepted to a company
     * This ensures a student can only be assigned to one company at a time
     */
    private function cancelOtherPendingApplications(Application $acceptedApplication): int
    {
        try {
            // Find all other pending applications from this student (excluding the accepted one)
            $otherPendingApps = Application::where('student_id', $acceptedApplication->student_id)
                                          ->where('status', 'pending')
                                          ->where('id', '!=', $acceptedApplication->id)
                                          ->get();
            
            $cancelledCount = 0;
            
            foreach ($otherPendingApps as $pendingApp) {
                // Cancel the pending application
                $pendingApp->status = 'cancelled';
                $pendingApp->notes = ($pendingApp->notes ?? '') . "\n\n[Auto-cancelled: Student was accepted to " . 
                                      $acceptedApplication->company_name . " on " . now()->format('Y-m-d H:i:s') . ". Applications to other companies were automatically cancelled.]";
                $pendingApp->save();
                
                // Create notification for student about the cancellation
                try {
                    \App\Models\Notification::create([
                        'student_id' => $pendingApp->student_id,
                        'title' => 'Application Cancelled',
                        'message' => "Your application for {$pendingApp->position} at {$pendingApp->company_name} has been automatically cancelled because you were accepted to {$acceptedApplication->company_name}. Congratulations on your new internship!",
                        'type' => 'application_cancelled',
                        'notifiable_type' => Application::class,
                        'notifiable_id' => $pendingApp->id,
                    ]);
                } catch (\Exception $notifyError) {
                    \Log::error('Failed to create cancellation notification: ' . $notifyError->getMessage());
                }
                
                $cancelledCount++;
                
                \Log::info('Auto-cancelled pending application due to acceptance elsewhere', [
                    'cancelled_application_id' => $pendingApp->id,
                    'student_id' => $pendingApp->student_id,
                    'cancelled_company' => $pendingApp->company_name,
                    'accepted_company' => $acceptedApplication->company_name,
                ]);
            }
            
            if ($cancelledCount > 0) {
                \Log::info('Total applications auto-cancelled', [
                    'student_id' => $acceptedApplication->student_id,
                    'cancelled_count' => $cancelledCount,
                    'accepted_company' => $acceptedApplication->company_name,
                ]);
            }
            
            return $cancelledCount;
        } catch (\Exception $e) {
            \Log::error('Error cancelling other pending applications: ' . $e->getMessage(), [
                'student_id' => $acceptedApplication->student_id,
                'accepted_application_id' => $acceptedApplication->id,
            ]);
            return 0;
        }
    }

    /**
     * Check document completion status for a student
     */
    private function checkStudentDocumentStatus($studentId)
    {
        $requiredDocTypes = [
            'Transcript of Records',
            'Resume/CV',
            'Valid ID',
            'Company Agreement',
            'Medical Certificate',
            'Notarized Parental Consent',
            'Notarized Affidavit of Good Moral Character',
            'Notarized Student Declaration',
            'Notarized Waiver of Liability'
        ];

        $documents = \App\Models\StudentDocument::where('student_id', $studentId)
            ->where('status', 'verified')
            ->get();

        $submittedDocTypes = $documents->pluck('document_type')->toArray();
        $missingDocs = [];

        foreach ($requiredDocTypes as $reqType) {
            if (!in_array($reqType, $submittedDocTypes)) {
                $missingDocs[] = $reqType;
            }
        }

        return [
            'completed' => count($missingDocs) === 0,
            'total_required' => count($requiredDocTypes),
            'submitted_count' => count($submittedDocTypes),
            'missing_documents' => $missingDocs,
            'completion_percentage' => round((count($submittedDocTypes) / count($requiredDocTypes)) * 100, 1)
        ];
    }

    /**
     * Get all applications for API
     * Optimized to properly fetch all students under this coordinator
     */
    public function getApplications(Request $request)
    {
        try {
            // Get current coordinator ID from session or auth
            $coordinatorId = $request->session()->get('coordinator_id') ?? auth()->id();
            $coordinator = User::find($coordinatorId);

            // Get coordinator's department
            $coordinatorDepartment = $coordinator?->department;

            \Log::info('Coordinator fetching applications', [
                'coordinator_id' => $coordinatorId,
                'coordinator_department' => $coordinatorDepartment,
            ]);

            // FIX: Get students directly assigned to this coordinator via coordinator_id
            // Include all student user types: student, ojt, intern
            $enrolledStudentIds = User::where('coordinator_id', $coordinatorId)
                ->whereIn('user_type', [User::TYPE_STUDENT, User::TYPE_OJT, User::TYPE_INTERN])
                ->pluck('student_id')
                ->toArray();

            // FIX: Get all students from the same department (regardless of coordinator_id)
            // This ensures coordinators see all applications from their department
            $departmentStudentIds = [];
            if ($coordinatorDepartment) {
                $departmentStudentIds = User::where('department', $coordinatorDepartment)
                    ->whereIn('user_type', [User::TYPE_STUDENT, User::TYPE_OJT, User::TYPE_INTERN])
                    ->pluck('student_id')
                    ->toArray();
            }

            // Also get students who have this coordinator set via coordinator_name
            $coordinatorNameStudents = [];
            if ($coordinator?->name) {
                $coordinatorNameStudents = User::where('coordinator_name', $coordinator->name)
                    ->whereIn('user_type', [User::TYPE_STUDENT, User::TYPE_OJT, User::TYPE_INTERN])
                    ->pluck('student_id')
                    ->toArray();
            }

            // Merge all student IDs and remove duplicates
            $allStudentIds = array_unique(array_merge(
                $enrolledStudentIds,
                $departmentStudentIds,
                $coordinatorNameStudents
            ));

            // Filter out null/empty values
            $allStudentIds = array_filter($allStudentIds);

            \Log::info('Students found for coordinator', [
                'coordinator_id' => $coordinatorId,
                'coordinator_department' => $coordinatorDepartment,
                'enrolled_count' => count($enrolledStudentIds),
                'department_count' => count($departmentStudentIds),
                'coordinator_name_count' => count($coordinatorNameStudents),
                'total_student_ids' => count($allStudentIds),
            ]);

            // Build the applications query with eager loading
            $applicationsQuery = Application::with(['company'])
                ->orderBy('created_at', 'desc');

            // If we found matching students, filter by them
            if (!empty($allStudentIds)) {
                $applicationsQuery->whereIn('student_id', $allStudentIds);
                \Log::info('Filtering applications by student IDs', ['count' => count($allStudentIds)]);
            } else {
                // If no students found, return empty result
                \Log::warning('No matching students found for coordinator', [
                    'coordinator_id' => $coordinatorId,
                    'coordinator_department' => $coordinatorDepartment,
                ]);

                return response()->json([
                    'success' => true,
                    'applications' => [],
                    'total' => 0,
                    'message' => 'No students found under your coordination',
                    'debug' => [
                        'coordinator_id' => $coordinatorId,
                        'coordinator_department' => $coordinatorDepartment,
                        'student_ids_found' => 0,
                    ]
                ]);
            }

            // OPTIMIZATION: Batch fetch all document statuses at once
            $studentIdsForDocs = $applicationsQuery->pluck('student_id')->unique()->toArray();
            $documentStatuses = $this->batchCheckStudentDocumentStatus($studentIdsForDocs);

            $applications = $applicationsQuery->get()->map(function ($app) use ($documentStatuses) {
                $docStatus = $documentStatuses[$app->student_id] ?? [
                    'completed' => false,
                    'total_required' => 9,
                    'submitted_count' => 0,
                    'missing_documents' => [],
                    'completion_percentage' => 0
                ];

                return [
                    'id' => $app->id,
                    'student_name' => $app->student_name,
                    'student_id' => $app->student_id,
                    'student_email' => $app->student_email,
                    'company_name' => $app->company_name,
                    'position' => $app->position,
                    'status' => $app->status,
                    'notes' => $app->notes,
                    'formatted_date' => $app->created_at?->format('M d, Y'),
                    'created_at' => $app->created_at,
                    'document_status' => $docStatus,
                    'documents_verified' => $app->documents_verified ?? false,
                    'document_warning' => !$docStatus['completed'] ? 'Required documents not completed' : null,
                    'company' => [
                        'total_slots' => $app->company?->total_slots ?? 10,
                        'filled_slots' => $app->company?->filled_slots ?? 0,
                        'available_slots' => $app->company?->available_slots ?? 10,
                    ],
                ];
            });

            \Log::info('Applications fetched for coordinator', [
                'coordinator_id' => $coordinatorId,
                'applications_count' => $applications->count(),
            ]);

            return response()->json([
                'success' => true,
                'applications' => $applications,
                'total' => $applications->count(),
                'debug' => [
                    'coordinator_id' => $coordinatorId,
                    'coordinator_department' => $coordinatorDepartment,
                    'student_ids_found' => count($allStudentIds),
                    'enrolled_student_count' => count($enrolledStudentIds),
                    'department_student_count' => count($departmentStudentIds),
                    'coordinator_name_student_count' => count($coordinatorNameStudents),
                ]
            ]);
        } catch (\Exception $e) {
            \Log::error('Error fetching applications: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString()
            ]);
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch applications',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Batch check document completion status for multiple students
     * OPTIMIZATION: Reduces N+1 queries to a single query
     */
    private function batchCheckStudentDocumentStatus(array $studentIds): array
    {
        if (empty($studentIds)) {
            return [];
        }

        $requiredDocTypes = [
            'Transcript of Records',
            'Resume/CV',
            'Valid ID',
            'Company Agreement',
            'Medical Certificate',
            'Notarized Parental Consent',
            'Notarized Affidavit of Good Moral Character',
            'Notarized Student Declaration',
            'Notarized Waiver of Liability'
        ];

        // Single query to get all documents for all students
        $allDocuments = \App\Models\StudentDocument::whereIn('student_id', $studentIds)
            ->where('status', 'verified')
            ->get()
            ->groupBy('student_id');

        $result = [];
        foreach ($studentIds as $studentId) {
            $documents = $allDocuments->get($studentId, collect());
            $submittedDocTypes = $documents->pluck('document_type')->toArray();
            $missingDocs = array_diff($requiredDocTypes, $submittedDocTypes);

            $result[$studentId] = [
                'completed' => count($missingDocs) === 0,
                'total_required' => count($requiredDocTypes),
                'submitted_count' => count($submittedDocTypes),
                'missing_documents' => array_values($missingDocs),
                'completion_percentage' => round((count($submittedDocTypes) / count($requiredDocTypes)) * 100, 1)
            ];
        }

        return $result;
    }

    /**
     * Get pending applications for API
     * Filtered by coordinator's students
     */
    public function getPendingApplications(Request $request)
    {
        try {
            // Get current coordinator ID from session or auth
            $coordinatorId = $request->session()->get('coordinator_id') ?? auth()->id();
            $coordinator = User::find($coordinatorId);
            $coordinatorDepartment = $coordinator?->department;

            // Get students under this coordinator
            $enrolledStudentIds = User::where('coordinator_id', $coordinatorId)
                ->whereIn('user_type', [User::TYPE_STUDENT, User::TYPE_OJT, User::TYPE_INTERN])
                ->pluck('student_id')
                ->toArray();

            $departmentStudentIds = $coordinatorDepartment
                ? User::where('department', $coordinatorDepartment)
                    ->whereIn('user_type', [User::TYPE_STUDENT, User::TYPE_OJT, User::TYPE_INTERN])
                    ->pluck('student_id')
                    ->toArray()
                : [];

            $allStudentIds = array_unique(array_merge($enrolledStudentIds, $departmentStudentIds));
            $allStudentIds = array_filter($allStudentIds);

            $query = Application::where('status', 'pending')
                ->whereIn('student_id', $allStudentIds)
                ->orderBy('created_at', 'desc');

            // Batch fetch document statuses
            $studentIds = $query->pluck('student_id')->unique()->toArray();
            $documentStatuses = $this->batchCheckStudentDocumentStatus($studentIds);

            $applications = $query->get()->map(function ($app) use ($documentStatuses) {
                $docStatus = $documentStatuses[$app->student_id] ?? [
                    'completed' => false,
                    'total_required' => 9,
                    'submitted_count' => 0,
                    'completion_percentage' => 0
                ];
                return [
                    'id' => $app->id,
                    'student_name' => $app->student_name,
                    'student_id' => $app->student_id,
                    'student_email' => $app->student_email,
                    'company_name' => $app->company_name,
                    'position' => $app->position,
                    'status' => $app->status,
                    'notes' => $app->notes,
                    'created_at' => $app->created_at,
                    'document_status' => $docStatus,
                    'documents_verified' => $app->documents_verified ?? false,
                ];
            });

            return response()->json([
                'success' => true,
                'applications' => $applications,
                'total' => $applications->count()
            ]);
        } catch (\Exception $e) {
            \Log::error('Error fetching pending applications: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch pending applications',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get dashboard data for API (all data in one call)
     * Filtered by students enrolled to this coordinator
     */
    public function getDashboardData(Request $request)
    {
        try {
            // Get current coordinator ID from session or auth
            $coordinatorId = $request->session()->get('coordinator_id') ?? auth()->id();
            $coordinator = User::find($coordinatorId);

            if (!$coordinator) {
                return response()->json([
                    'success' => false,
                    'message' => 'Coordinator not found'
                ], 404);
            }

            // Get coordinator's department
            $coordinatorDepartment = $coordinator->department;

            // FIX: Get students enrolled to this coordinator via coordinator_id
            // IMPORTANT: Use student_id field (not id) to match with Application.student_id
            $enrolledStudentIds = User::where('coordinator_id', $coordinatorId)
                ->whereIn('user_type', [User::TYPE_STUDENT, User::TYPE_OJT, User::TYPE_INTERN])
                ->pluck('student_id')
                ->toArray();

            // FIX: Also include students from the same department
            $departmentStudentIds = User::where('department', $coordinatorDepartment)
                ->whereIn('user_type', [User::TYPE_STUDENT, User::TYPE_OJT, User::TYPE_INTERN])
                ->pluck('student_id')
                ->toArray();

            // Also get students who have this coordinator set via coordinator_name
            $coordinatorNameStudents = [];
            if ($coordinator?->name) {
                $coordinatorNameStudents = User::where('coordinator_name', $coordinator->name)
                    ->whereIn('user_type', [User::TYPE_STUDENT, User::TYPE_OJT, User::TYPE_INTERN])
                    ->pluck('student_id')
                    ->toArray();
            }

            // Merge all student IDs and remove duplicates
            $allStudentIds = array_unique(array_merge(
                $enrolledStudentIds,
                $departmentStudentIds,
                $coordinatorNameStudents
            ));

            // Filter out null/empty values
            $allStudentIds = array_filter($allStudentIds);

            // FIX: Get real-time stats using student_id (not user id)
            $internCount = User::whereIn('student_id', $allStudentIds)
                ->whereIn('user_type', [User::TYPE_OJT, User::TYPE_INTERN])
                ->where('is_active', true)
                ->count();

            // OPTIMIZATION: Batch fetch document statuses for all applications at once
            $pendingAppsQuery = Application::where('status', 'pending')
                ->whereIn('student_id', $allStudentIds)
                ->orderBy('created_at', 'desc');

            $recentAppsQuery = Application::whereIn('student_id', $allStudentIds)
                ->orderBy('created_at', 'desc')
                ->take(10);

            // Get unique student IDs from both queries for batch document check
            $allAppStudentIds = array_unique(array_merge(
                $pendingAppsQuery->pluck('student_id')->toArray(),
                $recentAppsQuery->pluck('student_id')->toArray()
            ));
            $documentStatuses = $this->batchCheckStudentDocumentStatus($allAppStudentIds);

            // Get applications with batched document status
            $pendingApplications = $pendingAppsQuery->get()
                ->map(function ($app) use ($documentStatuses) {
                    $docStatus = $documentStatuses[$app->student_id] ?? [
                        'completed' => false,
                        'total_required' => 9,
                        'submitted_count' => 0,
                        'completion_percentage' => 0
                    ];
                    return [
                        'id' => $app->id,
                        'student_name' => $app->student_name,
                        'student_id' => $app->student_id,
                        'student_email' => $app->student_email,
                        'company_name' => $app->company_name,
                        'position' => $app->position,
                        'status' => $app->status,
                        'notes' => $app->notes,
                        'formatted_date' => $app->formatted_date,
                        'formatted_time' => $app->formatted_time,
                        'created_at' => $app->created_at,
                        'document_status' => $docStatus,
                        'documents_verified' => $app->documents_verified ?? false,
                        'document_warning' => !$docStatus['completed'] ? 'Required documents not completed' : null,
                    ];
                });

            $recentApplications = $recentAppsQuery->get()
                ->map(function ($app) use ($documentStatuses) {
                    $docStatus = $documentStatuses[$app->student_id] ?? [
                        'completed' => false,
                        'total_required' => 9,
                        'submitted_count' => 0,
                        'completion_percentage' => 0
                    ];
                    return [
                        'id' => $app->id,
                        'student_name' => $app->student_name,
                        'student_id' => $app->student_id,
                        'student_email' => $app->student_email,
                        'company_name' => $app->company_name,
                        'position' => $app->position,
                        'status' => $app->status,
                        'notes' => $app->notes,
                        'formatted_date' => $app->formatted_date,
                        'formatted_time' => $app->formatted_time,
                        'created_at' => $app->created_at,
                        'document_status' => $docStatus,
                        'documents_verified' => $app->documents_verified ?? false,
                        'document_warning' => !$docStatus['completed'] ? 'Required documents not completed' : null,
                    ];
                });

            // Get announcements created by this coordinator
            // Check both author_id and coordinator_id fields for compatibility
            $announcements = Announcement::where('author_type', 'coordinator')
                ->where(function ($query) use ($coordinatorId) {
                    $query->where('author_id', $coordinatorId)
                          ->orWhere('coordinator_id', $coordinatorId);
                })
                ->orderBy('created_at', 'desc')
                ->take(5)
                ->get()
                ->map(function ($ann) {
                    return [
                        'id' => $ann->id,
                        'title' => $ann->title,
                        'content' => $ann->content,
                        'author_type' => $ann->author_type,
                        'author_id' => $ann->author_id,
                        'author_name' => $ann->author_name,
                        'is_active' => $ann->is_active,
                        'formatted_date' => $ann->formatted_date,
                        'formatted_time' => $ann->formatted_time,
                        'created_at' => $ann->created_at,
                    ];
                });
            
            // Get unique companies that students applied to
            $companyNames = Application::whereIn('student_id', $allStudentIds)
                ->distinct('company_name')
                ->pluck('company_name')
                ->toArray();
            
            $companyCount = count($companyNames);

            // If database returned no results, try file storage
            if ($pendingApplications->isEmpty() && $recentApplications->isEmpty()) {
                throw new \Exception('No applications in database, using file storage');
            }

            return response()->json([
                'success' => true,
                'pendingApplications' => $pendingApplications,
                'recentApplications' => $recentApplications,
                'announcements' => $announcements,
                'stats' => [
                    'internCount' => $internCount,
                    'pending' => $pendingApplications->count(),
                    'approved' => Application::whereIn('student_id', $allStudentIds)->where('status', 'accepted')->count(),
                    'announcementCount' => Announcement::where('author_type', 'coordinator')->where('author_id', $coordinatorId)->count(),
                    'companyCount' => $companyCount,
                    'totalStudents' => count($allStudentIds),
                ],
                'coordinator' => [
                    'id' => $coordinatorId,
                    'department' => $coordinatorDepartment,
                    'name' => $coordinator->name,
                ]
            ]);
        } catch (\Exception $e) {
            \Log::error('Dashboard data error: ' . $e->getMessage());
            
            // Fallback to file storage
            return $this->getDashboardDataFromFileStorage($request);
        }
    }
    
    /**
     * Fallback method to get dashboard data from file storage
     */
    private function getDashboardDataFromFileStorage(Request $request)
    {
        $coordinatorId = $request->session()->get('coordinator_id') ?? auth()->id();
        
        $pendingApplications = $this->fileStorage->getApplicationsByStatus('pending')
            ->map(function ($app) {
                return [
                    'id' => $app->id,
                    'student_name' => $app->student_name,
                    'student_id' => $app->student_id,
                    'student_email' => $app->student_email,
                    'company_name' => $app->company_name,
                    'position' => $app->position,
                    'status' => $app->status,
                    'notes' => $app->notes ?? null,
                    'formatted_date' => $app->formatted_date,
                    'formatted_time' => $app->formatted_time,
                    'created_at' => $app->created_at,
                ];
            });

        $recentApplications = $this->fileStorage->getApplications()
            ->take(10)
            ->map(function ($app) {
                return [
                    'id' => $app->id,
                    'student_name' => $app->student_name,
                    'student_id' => $app->student_id,
                    'student_email' => $app->student_email,
                    'company_name' => $app->company_name,
                    'position' => $app->position,
                    'status' => $app->status,
                    'notes' => $app->notes ?? null,
                    'formatted_date' => $app->formatted_date,
                    'formatted_time' => $app->formatted_time,
                    'created_at' => $app->created_at,
                ];
            });

        $announcements = $this->fileStorage->getAnnouncements()->take(5);
        
        $allApps = $this->fileStorage->getApplications();
        $companyNames = $allApps->pluck('company_name')->unique()->toArray();

        return response()->json([
            'success' => true,
            'pendingApplications' => $pendingApplications,
            'recentApplications' => $recentApplications,
            'announcements' => $announcements,
            'stats' => [
                'internCount' => $allApps->count(),
                'pending' => $pendingApplications->count(),
                'approved' => $this->fileStorage->getApplicationsByStatus('accepted')->count(),
                'announcementCount' => $this->fileStorage->getAnnouncements()->count(),
                'companyCount' => count($companyNames),
                'totalStudents' => $allApps->pluck('student_id')->unique()->count(),
            ],
            'source' => 'file_storage',
            'coordinator' => [
                'id' => $coordinatorId,
                'department' => null,
                'name' => null,
            ]
        ]);
    }

    /**
     * Get all student company selections grouped by student
     * This shows all companies each student applied to, allowing coordinator to decide best placement
     */
    public function getStudentCompanySelections(Request $request)
    {
        try {
            $selections = \App\Models\StudentCompanySelection::with(['student', 'company'])
                ->orderBy('created_at', 'desc')
                ->get()
                ->groupBy('student_id')
                ->map(function ($studentSelections) {
                    $firstSelection = $studentSelections->first();
                    $student = $firstSelection->student;
                    
                    return [
                        'student' => [
                            'id' => $student->id,
                            'name' => $student->name,
                            'student_id' => $student->student_id ?? $student->ojt_intern_id ?? 'N/A',
                            'email' => $student->email,
                            'department' => $student->department ?? 'Not specified',
                            'course' => $student->course ?? 'Not specified',
                            'phone' => $student->phone,
                        ],
                        'selections' => $studentSelections->map(function ($selection) {
                            return [
                                'id' => $selection->id,
                                'company' => [
                                    'id' => $selection->company->id,
                                    'name' => $selection->company->name,
                                    'industry' => $selection->company->industry ?? 'General',
                                    'address' => $selection->company->address ?? 'Not specified',
                                    'available_slots' => $selection->company->available_slots ?? 0,
                                    'total_slots' => $selection->company->total_slots ?? 0,
                                ],
                                'preference_order' => $selection->preference_order,
                                'status' => $selection->status,
                                'student_notes' => $selection->student_notes,
                                'coordinator_notes' => $selection->coordinator_notes,
                                'submitted_at' => $selection->submitted_at?->format('Y-m-d H:i:s'),
                            ];
                        })->toArray(),
                        'total_selections' => $studentSelections->count(),
                        'pending_count' => $studentSelections->where('status', 'pending')->count(),
                        'approved_count' => $studentSelections->where('status', 'approved')->count(),
                        'submitted_at' => $firstSelection->submitted_at?->format('Y-m-d H:i:s'),
                    ];
                })
                ->values();

            return response()->json([
                'success' => true,
                'students' => $selections,
                'total_students' => $selections->count(),
            ]);
        } catch (\Exception $e) {
            \Log::error('Error fetching student company selections: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch student selections',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Get all submitted documents for a specific student
     */
    public function getStudentDocuments($studentId)
    {
        try {
            $documents = \App\Models\StudentDocument::where('student_id', $studentId)
                ->orderBy('created_at', 'desc')
                ->get()
                ->map(function ($doc) {
                    return [
                        'id' => $doc->id,
                        'document_type' => $doc->document_type,
                        'document_name' => $doc->document_name,
                        'description' => $doc->description,
                        'status' => $doc->status,
                        'file_path' => $doc->file_path,
                        'file_url' => $doc->file_url,
                        'file_name' => $doc->original_filename,
                        'file_size' => $doc->file_size,
                        'file_size_formatted' => $doc->formatted_file_size,
                        'uploaded_at' => $doc->created_at?->format('F d, Y g:i A'),
                        'verified_at' => $doc->verified_at?->format('F d, Y g:i A'),
                        'verification_notes' => $doc->verification_notes,
                        'icon' => $this->getDocumentIcon($doc->document_type),
                    ];
                });

            // Get required document types that haven't been submitted yet
            $requiredDocTypes = [
                'Transcript of Records',
                'Resume/CV',
                'Valid ID',
                'Company Agreement',
                'Medical Certificate',
                'Notarized Parental Consent',
                'Notarized Affidavit of Good Moral Character',
                'Notarized Student Declaration',
                'Notarized Waiver of Liability'
            ];

            $submittedDocTypes = $documents->pluck('document_type')->toArray();
            $pendingDocs = [];

            foreach ($requiredDocTypes as $reqType) {
                if (!in_array($reqType, $submittedDocTypes)) {
                    $pendingDocs[] = [
                        'document_type' => $reqType,
                        'document_name' => $reqType,
                        'description' => 'Required document not yet submitted',
                        'status' => 'pending',
                        'icon' => $this->getDocumentIcon($reqType),
                    ];
                }
            }

            return response()->json([
                'success' => true,
                'student_id' => $studentId,
                'documents' => $documents,
                'pending_documents' => $pendingDocs,
                'total_submitted' => $documents->count(),
                'total_pending' => count($pendingDocs),
                'all_required_submitted' => count($pendingDocs) === 0
            ]);
        } catch (\Exception $e) {
            \Log::error('Error fetching student documents: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch student documents',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get appropriate icon for document type
     */
    private function getDocumentIcon($documentType)
    {
        $icons = [
            'Transcript of Records' => 'fas fa-file-pdf',
            'Resume/CV' => 'fas fa-file-alt',
            'Valid ID' => 'fas fa-id-badge',
            'Company Agreement' => 'fas fa-file-contract',
            'Medical Certificate' => 'fas fa-file-medical',
            'Notarized Parental Consent' => 'fas fa-file-signature',
            'Notarized Affidavit of Good Moral Character' => 'fas fa-hand-paper',
            'Notarized Student Declaration' => 'fas fa-file-contract',
            'Notarized Waiver of Liability' => 'fas fa-shield-alt',
        ];

        return $icons[$documentType] ?? 'fas fa-file';
    }

    /**
     * Get all students with their submitted documents
     */
    public function getAllStudentDocuments()
    {
        try {
            \Log::info('Fetching all student documents');
            
            // Get all students who have submitted documents
            $documents = \App\Models\StudentDocument::with('user')
                ->orderBy('created_at', 'desc')
                ->get();
                
            \Log::info('Raw documents fetched', [
                'count' => $documents->count()
            ]);
                
            $grouped = $documents->groupBy('student_id');
            
            \Log::info('Documents grouped by student', [
                'student_count' => $grouped->count()
            ]);

            $result = $grouped->map(function ($studentDocs) {
                    $firstDoc = $studentDocs->first();
                    $user = $firstDoc->user;
                    
                    return [
                        'student' => [
                            'id' => $user?->id ?? $firstDoc->student_id,
                            'name' => $user?->name ?? $firstDoc->student_id,
                            'student_id' => $firstDoc->student_id,
                            'email' => $user?->email ?? null,
                            'department' => $user?->department ?? 'Not specified',
                            'course' => $user?->course ?? 'Not specified',
                        ],
                        'documents' => $studentDocs->map(function ($doc) {
                            return [
                                'id' => $doc->id,
                                'document_type' => $doc->document_type,
                                'document_name' => $doc->document_name,
                                'description' => $doc->description,
                                'status' => $doc->status,
                                'file_path' => $doc->file_path,
                                'file_url' => $doc->file_url,
                                'file_name' => $doc->original_filename,
                                'file_size' => $doc->file_size,
                                'file_size_formatted' => $doc->formatted_file_size,
                                'uploaded_at' => $doc->created_at?->format('F d, Y'),
                                'verified_at' => $doc->verified_at?->format('F d, Y'),
                                'icon' => $this->getDocumentIcon($doc->document_type),
                            ];
                        })->toArray(),
                        'total_documents' => $studentDocs->count(),
                        'verified_count' => $studentDocs->where('status', 'verified')->count(),
                        'pending_count' => $studentDocs->where('status', 'pending')->count(),
                    ];
                })
                ->values();

            \Log::info('Returning student documents', [
                'total_students' => $result->count()
            ]);

            return response()->json([
                'success' => true,
                'students' => $result,
                'total_students' => $result->count(),
            ]);
        } catch (\Exception $e) {
            \Log::error('Error fetching all student documents: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString()
            ]);
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch student documents',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Delete an announcement (coordinator can only delete their own)
     */
    public function deleteAnnouncement(Request $request, $id)
    {
        try {
            $coordinatorId = $request->session()->get('coordinator_id') ?? auth()->id();
            
            if (!$coordinatorId) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized - Coordinator not found'
                ], 403);
            }

            $announcement = \App\Models\Announcement::findOrFail($id);
            
            // Only allow deletion if the announcement was created by this coordinator
            if ($announcement->author_id != $coordinatorId && $announcement->coordinator_id != $coordinatorId) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized - You can only delete your own announcements'
                ], 403);
            }

            $announcement->delete();
            
            // Clear announcement cache
            $this->clearAnnouncementCache();

            return response()->json([
                'success' => true,
                'message' => 'Announcement deleted successfully'
            ]);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Announcement not found'
            ], 404);
        } catch (\Exception $e) {
            \Log::error('Announcement deletion error: ' . $e->getMessage());
            
            return response()->json([
                'success' => false,
                'message' => 'Failed to delete announcement: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Clear announcement cache
     */
    private function clearAnnouncementCache()
    {
        Cache::forget('announcements:active');
        Cache::forget('announcements:author:coordinator');
        Cache::forget('announcements:author:hti');
    }

    /**
     * Clean up duplicate documents - keeps only the latest document for each student/document_type combination
     */
    public function cleanupDuplicateDocuments()
    {
        try {
            \Log::info('Starting duplicate document cleanup');
            
            // Find all documents grouped by student_id and document_type
            $documents = \App\Models\StudentDocument::orderBy('created_at', 'desc')->get();
            $grouped = $documents->groupBy(function ($doc) {
                return $doc->student_id . '|' . $doc->document_type;
            });
            
            $deletedCount = 0;
            
            foreach ($grouped as $key => $docs) {
                if ($docs->count() > 1) {
                    // Keep the first one (most recent due to ordering), delete the rest
                    $docsToDelete = $docs->slice(1);
                    foreach ($docsToDelete as $doc) {
                        // Delete the file first
                        if ($doc->file_path) {
                            $filePath = str_replace('/storage/', '', $doc->file_path);
                            if (Storage::disk('public')->exists($filePath)) {
                                Storage::disk('public')->delete($filePath);
                                \Log::info('Deleted file: ' . $filePath);
                            }
                        }
                        // Delete the record
                        $doc->delete();
                        $deletedCount++;
                        \Log::info('Deleted duplicate document', [
                            'id' => $doc->id,
                            'student_id' => $doc->student_id,
                            'document_type' => $doc->document_type
                        ]);
                    }
                }
            }
            
            \Log::info('Duplicate document cleanup completed', [
                'deleted_count' => $deletedCount
            ]);
            
            return response()->json([
                'success' => true,
                'message' => 'Duplicate documents cleaned up successfully',
                'deleted_count' => $deletedCount
            ]);
            
        } catch (\Exception $e) {
            \Log::error('Error cleaning up duplicate documents: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString()
            ]);
            return response()->json([
                'success' => false,
                'message' => 'Failed to clean up duplicate documents',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Verify a student document (approve or reject)
     */
    public function verifyDocument(Request $request, $documentId)
    {
        try {
            $validated = $request->validate([
                'status' => 'required|in:verified,rejected',
                'notes' => 'nullable|string|max:1000'
            ]);

            $document = \App\Models\StudentDocument::findOrFail($documentId);
            
            $user = Auth::user();
            $verifierName = $user ? $user->name : 'Coordinator';
            
            \Log::info('Document verification started', [
                'document_id' => $documentId,
                'status' => $validated['status'],
                'verifier' => $verifierName
            ]);

            $document->update([
                'status' => $validated['status'],
                'verified_at' => now(),
                'verified_by' => $user?->id,
                'verification_notes' => $validated['notes'] ?? null
            ]);

            // Create notification for student
            $statusText = $validated['status'] === 'verified' ? 'approved' : 'rejected';
            $message = $validated['status'] === 'verified' 
                ? "Your document '{$document->document_name}' has been approved by the coordinator."
                : "Your document '{$document->document_name}' has been rejected. Reason: " . ($validated['notes'] ?? 'No reason provided');

            \App\Models\Notification::create([
                'student_id' => $document->student_id,
                'title' => "Document {$statusText}",
                'message' => $message,
                'type' => $validated['status'] === 'verified' ? 'document_approved' : 'document_rejected',
                'notifiable_type' => \App\Models\StudentDocument::class,
                'notifiable_id' => $document->id,
            ]);

            \Log::info('Document verification completed', [
                'document_id' => $documentId,
                'status' => $validated['status']
            ]);

            return response()->json([
                'success' => true,
                'message' => "Document {$statusText} successfully",
                'document' => [
                    'id' => $document->id,
                    'status' => $document->status,
                    'verified_at' => $document->verified_at?->format('F d, Y'),
                    'verification_notes' => $document->verification_notes
                ]
            ]);

        } catch (\Exception $e) {
            \Log::error('Document verification error: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString()
            ]);
            return response()->json([
                'success' => false,
                'message' => 'Failed to verify document',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get company applications with slot information
     * Filtered by coordinator's department - only shows students from coordinator's department
     */
    public function getCompanyApplications()
    {
        try {
            // Get current authenticated coordinator
            $coordinator = \Auth::user();
            
            if (!$coordinator || $coordinator->role !== 'coordinator') {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized access'
                ], 403);
            }
            
            // Get coordinator's department
            $coordinatorDept = $coordinator->department;
            
            // Get all student IDs from coordinator's department
            $departmentStudentIds = User::where('role', 'student')
                ->where('department', $coordinatorDept)
                ->pluck('student_id')
                ->toArray();
            
            // Get applications only from students in coordinator's department
            $allApplications = Application::whereIn('student_id', $departmentStudentIds)
                ->orderBy('created_at', 'desc')
                ->get();
            
            // Group applications by company name
            $groupedApps = $allApplications->groupBy('company_name');
            
            // Get all companies and merge with application data (only companies with apps from this department)
            $companiesWithApps = $groupedApps->keys()->toArray();
            
            $companies = Company::whereIn('name', $companiesWithApps)->get()->map(function($company) use ($groupedApps) {
                $companyApps = $groupedApps->get($company->name, collect());
                $acceptedCount = $companyApps->where('status', 'accepted')->count();
                $pendingCount = $companyApps->where('status', 'pending')->count();
                
                // Update filled slots based on accepted applications
                $company->filled_slots = $acceptedCount;
                $company->available_slots = max(0, $company->total_slots - $acceptedCount);
                $company->is_full = $company->available_slots === 0;
                $company->save();
                
                return [
                    'id' => $company->id,
                    'company_name' => $company->name,
                    'company_code' => $company->company_code,
                    'description' => $company->description,
                    'total_slots' => $company->total_slots,
                    'filled_slots' => $company->filled_slots,
                    'available_slots' => $company->available_slots,
                    'is_full' => $company->is_full,
                    'applications' => $companyApps->map(function($app) {
                        return [
                            'id' => $app->id,
                            'student_name' => $app->student_name,
                            'student_id' => $app->student_id,
                            'student_email' => $app->student_email,
                            'position' => $app->position,
                            'status' => $app->status,
                            'notes' => $app->notes,
                            'created_at' => $app->created_at->format('M d, Y'),
                        ];
                    }),
                    'pendingCount' => $pendingCount,
                ];
            });

            return response()->json([
                'success' => true,
                'companies' => $companies,
                'department' => $coordinatorDept
            ]);
        } catch (\Exception $e) {
            \Log::error('Error fetching company applications: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch company applications',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get all departments with sections and passkeys for coordinator management
     */
    public function getDepartmentsWithPasskeys()
    {
        try {
            $departments = Department::with(['sections' => function($query) {
                $query->orderBy('code');
            }])->get()->map(function($department) {
                return [
                    'id' => $department->id,
                    'name' => $department->name,
                    'code' => $department->code,
                    'is_active' => $department->is_active,
                    'total_enrolled' => $department->total_enrolled,
                    'sections' => $department->sections->map(function($section) {
                        return [
                            'id' => $section->id,
                            'name' => $section->name,
                            'code' => $section->code,
                            'passkey' => $section->passkey,
                            'max_students' => $section->max_students,
                            'enrolled_count' => $section->enrolled_count,
                            'available_slots' => $section->available_slots,
                            'is_active' => $section->is_active,
                            'is_full' => !$section->hasAvailableSlots(),
                        ];
                    }),
                ];
            });

            return response()->json([
                'success' => true,
                'departments' => $departments,
            ]);
        } catch (\Exception $e) {
            \Log::error('Error fetching departments with passkeys: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch departments',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Regenerate passkey for a section
     */
    public function regenerateSectionPasskey(Request $request, $sectionId)
    {
        try {
            $section = Section::findOrFail($sectionId);
            
            // Generate new passkey
            $newPasskey = Section::generatePasskey();
            
            $section->update([
                'passkey' => $newPasskey,
            ]);

            \Log::info('Section passkey regenerated', [
                'section_id' => $sectionId,
                'section_name' => $section->name,
                'coordinator_id' => Auth::id(),
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Passkey regenerated successfully',
                'new_passkey' => $newPasskey,
                'section' => [
                    'id' => $section->id,
                    'name' => $section->name,
                    'code' => $section->code,
                    'passkey' => $newPasskey,
                ]
            ]);
        } catch (\Exception $e) {
            \Log::error('Error regenerating section passkey: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to regenerate passkey',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Toggle section availability (active/inactive)
     */
    public function toggleSectionAvailability(Request $request, $sectionId)
    {
        try {
            $section = Section::findOrFail($sectionId);
            
            $section->update([
                'is_active' => !$section->is_active,
            ]);

            \Log::info('Section availability toggled', [
                'section_id' => $sectionId,
                'section_name' => $section->name,
                'is_active' => $section->is_active,
                'coordinator_id' => Auth::id(),
            ]);

            return response()->json([
                'success' => true,
                'message' => $section->is_active ? 'Section activated' : 'Section deactivated',
                'is_active' => $section->is_active,
            ]);
        } catch (\Exception $e) {
            \Log::error('Error toggling section availability: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to toggle section availability',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get students filtered by department and section
     */
    public function getStudentsBySection(Request $request)
    {
        try {
            $query = User::where('role', 'student')
                         ->where('is_enrolled', true);

            // Filter by department
            if ($request->has('department_id')) {
                $department = Department::find($request->department_id);
                if ($department) {
                    $query->where('department', $department->name);
                }
            }

            // Filter by section
            if ($request->has('section_id')) {
                $query->where('section_id', $request->section_id);
            }

            $students = $query->with('section')
                ->orderBy('name')
                ->get()
                ->map(function($student) {
                    return [
                        'id' => $student->id,
                        'name' => $student->name,
                        'email' => $student->email,
                        'student_id' => $student->student_id,
                        'department' => $student->department,
                        'section' => $student->section ? [
                            'id' => $student->section->id,
                            'name' => $student->section->name,
                            'code' => $student->section->code,
                        ] : null,
                        'enrolled_at' => $student->enrolled_at?->format('F d, Y'),
                    ];
                });

            return response()->json([
                'success' => true,
                'students' => $students,
                'count' => $students->count(),
            ]);
        } catch (\Exception $e) {
            \Log::error('Error fetching students by section: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch students',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get coordinator's enrollment passkey
     */
    public function getEnrollmentPasskey(Request $request)
    {
        try {
            $coordinator = Auth::user();
            
            if (!$coordinator || $coordinator->role !== 'coordinator') {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized'
                ], 403);
            }

            // Generate default passkey if not set
            $passkey = $coordinator->enrollment_passkey;
            if (!$passkey) {
                $passkey = $this->generateEnrollmentPasskey($coordinator);
            }

            return response()->json([
                'success' => true,
                'passkey' => $passkey,
                'coordinator_name' => $coordinator->name,
                'department' => $coordinator->department,
            ]);
        } catch (\Exception $e) {
            \Log::error('Error fetching enrollment passkey: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch passkey',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Regenerate coordinator's enrollment passkey
     */
    public function regenerateEnrollmentPasskey(Request $request)
    {
        try {
            $coordinator = Auth::user();
            
            if (!$coordinator || $coordinator->role !== 'coordinator') {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized'
                ], 403);
            }

            $newPasskey = $this->generateEnrollmentPasskey($coordinator);

            \Log::info('Coordinator enrollment passkey regenerated', [
                'coordinator_id' => $coordinator->id,
                'coordinator_name' => $coordinator->name,
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Enrollment passkey regenerated successfully',
                'passkey' => $newPasskey,
            ]);
        } catch (\Exception $e) {
            \Log::error('Error regenerating enrollment passkey: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to regenerate passkey',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Generate a unique enrollment passkey for coordinator
     */
    private function generateEnrollmentPasskey($coordinator)
    {
        // Generate 6-character alphanumeric passkey
        $passkey = strtoupper(substr(str_shuffle('ABCDEFGHJKLMNPQRSTUVWXYZ23456789'), 0, 6));
        
        // Ensure it's unique
        while (User::where('enrollment_passkey', $passkey)->where('id', '!=', $coordinator->id)->exists()) {
            $passkey = strtoupper(substr(str_shuffle('ABCDEFGHJKLMNPQRSTUVWXYZ23456789'), 0, 6));
        }

        $coordinator->update([
            'enrollment_passkey' => $passkey
        ]);

        return $passkey;
    }

    /**
     * Get coordinator profile information
     */
    public function getProfile(Request $request)
    {
        try {
            $user = Auth::user();
            
            if (!$user) {
                return response()->json([
                    'success' => false,
                    'message' => 'Not authenticated'
                ], 401);
            }

            // Verify the user is a coordinator
            if ($user->role !== 'coordinator') {
                \Log::warning('Non-coordinator attempted to access coordinator profile', [
                    'user_id' => $user->id,
                    'user_role' => $user->role,
                    'email' => $user->email
                ]);
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized. Only coordinators can access this profile.',
                    'role' => $user->role
                ], 403);
            }

            // Get credential info if available
            $credential = \App\Models\GeneratedCredential::where('email', $user->email)
                ->where('role', 'coordinator')
                ->first();

            $profile = [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'employee_id' => $user->employee_id,
                'department' => $user->department,
                'role' => $user->role,
                'is_active' => $user->is_active,
                'verification_status' => $user->verification_status,
                'verified_at' => $user->verified_at,
                'enrolled_at' => $user->enrolled_at,
                'credential_id' => $credential?->credential_id,
            ];

            return response()->json([
                'success' => true,
                'profile' => $profile
            ]);
        } catch (\Exception $e) {
            \Log::error('Error fetching coordinator profile: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch profile',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Change coordinator password
     */
    public function changePassword(Request $request)
    {
        try {
            $request->validate([
                'current_password' => 'required|string',
                'new_password' => 'required|string|min:6'
            ]);

            $user = Auth::user();
            
            if (!$user) {
                return response()->json([
                    'success' => false,
                    'message' => 'Not authenticated'
                ], 401);
            }

            // Verify current password
            if (!\Hash::check($request->current_password, $user->password)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Current password is incorrect'
                ], 400);
            }

            // Update password
            $user->update([
                'password' => \Hash::make($request->new_password)
            ]);

            // Also update in generated_credentials if exists
            $credential = \App\Models\GeneratedCredential::where('email', $user->email)
                ->where('role', 'coordinator')
                ->first();

            if ($credential) {
                $credential->update([
                    'password' => \Hash::make($request->new_password)
                ]);
            }

            \Log::info('Coordinator password changed', [
                'user_id' => $user->id,
                'email' => $user->email
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Password changed successfully'
            ]);
        } catch (\Exception $e) {
            \Log::error('Error changing coordinator password: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to change password',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get all students enrolled to this coordinator
     */
    public function getMyStudents(Request $request)
    {
        try {
            // Get coordinator ID from multiple sources
            $coordinatorId = $request->session()->get('coordinator_id') 
                ?? $request->session()->get('user_id')
                ?? auth()->id();
            
            // Try to find coordinator by ID first
            $coordinator = User::find($coordinatorId);
            
            // If not found by ID, try to find by session email
            if (!$coordinator && $request->session()->get('coordinator_email')) {
                $coordinator = User::where('email', $request->session()->get('coordinator_email'))
                    ->where('role', 'coordinator')
                    ->first();
                if ($coordinator) {
                    $coordinatorId = $coordinator->id;
                }
            }
            
            // Check if we have a valid coordinator
            if (!$coordinator || $coordinator->role !== 'coordinator') {
                \Log::warning('Unauthorized access to getMyStudents', [
                    'session_coordinator_id' => $request->session()->get('coordinator_id'),
                    'session_user_id' => $request->session()->get('user_id'),
                    'auth_id' => auth()->id(),
                    'found_coordinator_id' => $coordinatorId,
                    'found_role' => $coordinator?->role,
                    'session_all' => $request->session()->all()
                ]);
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized - Please login again',
                    'debug' => [
                        'session_has_coordinator_id' => $request->session()->has('coordinator_id'),
                        'auth_check' => auth()->check(),
                    ],
                    'students' => [],
                    'count' => 0
                ], 403);
            }

            // Clear cache to ensure fresh data
            $cacheKey = "coordinator:{$coordinatorId}:students";
            Cache::forget($cacheKey);

            \Log::info('Fetching students for coordinator', [
                'coordinator_id' => $coordinatorId,
                'coordinator_name' => $coordinator->name,
                'coordinator_department' => $coordinator->department
            ]);

            // Debug: Check raw counts
            $directAssignedCount = User::where('role', 'student')
                ->where('coordinator_id', $coordinatorId)
                ->where('is_enrolled', true)
                ->count();
            
            $departmentOnlyCount = 0;
            if (!empty($coordinator->department)) {
                $departmentOnlyCount = User::where('role', 'student')
                    ->where('department', $coordinator->department)
                    ->whereNull('coordinator_id')
                    ->where('is_enrolled', true)
                    ->count();
            }
            
            \Log::info('Student count debug', [
                'direct_assigned' => $directAssignedCount,
                'department_only' => $departmentOnlyCount,
                'total_expected' => $directAssignedCount + $departmentOnlyCount
            ]);

            // Fetch students with proper query
            $students = User::where('role', 'student')
                ->where(function($query) use ($coordinatorId, $coordinator) {
                    $query->where('coordinator_id', $coordinatorId)
                          ->orWhere(function($q) use ($coordinator) {
                              if (!empty($coordinator->department)) {
                                  $q->where('department', $coordinator->department)
                                    ->whereNull('coordinator_id');
                              }
                          });
                })
                ->where('is_enrolled', true)
                ->with(['section'])
                ->orderBy('name')
                ->get()
                ->map(function($student) {
                    // Calculate RFID attendance hours
                    $completedHours = $this->calculateStudentAttendanceHours($student->student_id);
                    
                    return [
                        'id' => $student->id,
                        'name' => $student->name,
                        'email' => $student->email,
                        'student_id' => $student->student_id,
                        'field_of_focus' => $student->field_of_focus,
                        'department' => $student->department,
                        'section' => $student->section ? [
                            'id' => $student->section->id,
                            'name' => $student->section->name,
                            'code' => $student->section->code,
                        ] : null,
                        'enrolled_at' => $student->enrolled_at?->format('M d, Y'),
                        'enrolled_at_datetime' => $student->enrolled_at,
                        'academic_year' => $student->academic_year,
                        'is_active' => $student->is_active,
                        'status' => $student->is_active ? 'active' : 'inactive',
                        'company_name' => null,
                        'position' => $student->field_of_focus,
                        'completed_hours' => $completedHours,
                        'required_hours' => $student->required_hours ?? 486,
                        'rfid_tag' => $student->rfid_tag,
                    ];
                });

            \Log::info('Students fetched successfully', [
                'coordinator_id' => $coordinatorId,
                'count' => $students->count(),
                'student_ids' => $students->pluck('student_id')->toArray()
            ]);

            return response()->json([
                'success' => true,
                'students' => $students,
                'count' => $students->count(),
                'coordinator_name' => $coordinator->name,
                'debug' => [
                    'direct_assigned' => $directAssignedCount,
                    'department_only' => $departmentOnlyCount,
                    'coordinator_department' => $coordinator->department,
                ]
            ]);
        } catch (\Exception $e) {
            \Log::error('Error fetching coordinator students: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString()
            ]);
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch students',
                'error' => $e->getMessage(),
                'students' => [],
                'count' => 0
            ], 500);
        }
    }

    /**
     * Get real-time intern count for coordinator with caching
     * Lightweight endpoint for polling
     */
    public function getInternCount(Request $request)
    {
        try {
            $coordinatorId = $request->session()->get('coordinator_id') ?? auth()->id();
            $coordinator = User::find($coordinatorId);
            
            if (!$coordinator) {
                return response()->json([
                    'success' => false,
                    'internCount' => 0
                ]);
            }
            
            // Cache key based on coordinator ID
            $cacheKey = "coordinator:{$coordinatorId}:intern_count";
            
            // Try to get from cache first (30 second TTL for real-time feel)
            $internCount = Cache::get($cacheKey);
            
            if ($internCount === null) {
                $internCount = $this->calculateInternCount($coordinatorId, $coordinator->department);
                // Cache for 30 seconds for performance
                Cache::put($cacheKey, $internCount, 30);
            }
            
            return response()->json([
                'success' => true,
                'internCount' => $internCount,
                'timestamp' => now()->toISOString(),
                'cached' => Cache::has($cacheKey)
            ]);
        } catch (\Exception $e) {
            \Log::error('Error fetching intern count: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'internCount' => 0,
                'error' => 'Failed to fetch count'
            ]);
        }
    }
    
    /**
     * Calculate intern count for a coordinator
     * Counts all enrolled students (matching Manage Students count)
     */
    private function calculateInternCount($coordinatorId, $coordinatorDepartment)
    {
        // Get all enrolled student IDs for this coordinator
        $enrolledStudentIds = User::where('coordinator_id', $coordinatorId)
            ->where('role', 'student')
            ->where('is_enrolled', true)
            ->pluck('student_id')
            ->toArray();
        
        // Also include students from the same department with no coordinator assigned
        if (!empty($coordinatorDepartment)) {
            $departmentStudentIds = User::where('department', $coordinatorDepartment)
                ->where('role', 'student')
                ->where('is_enrolled', true)
                ->whereNull('coordinator_id')
                ->pluck('student_id')
                ->toArray();
            
            $enrolledStudentIds = array_unique(array_merge($enrolledStudentIds, $departmentStudentIds));
        }
        
        // Return count of all enrolled students (matching Manage Students menu)
        return count($enrolledStudentIds);
    }
    
    /**
     * Calculate total hours from RFID attendance records
     * Pairs check_in and check_out records to calculate total hours
     */
    private function calculateStudentAttendanceHours($studentId)
    {
        $totalHours = 0;
        
        // Get all check-in and check-out records ordered by time
        $records = \App\Models\AttendanceRecord::where('student_id', $studentId)
            ->whereIn('type', ['check_in', 'check_out'])
            ->orderBy('recorded_at')
            ->get();
        
        $lastCheckIn = null;
        
        foreach ($records as $record) {
            if ($record->type === 'check_in') {
                $lastCheckIn = $record;
            } elseif ($record->type === 'check_out' && $lastCheckIn) {
                // Calculate hours between check-in and check-out
                $checkInTime = new \DateTime($lastCheckIn->recorded_at);
                $checkOutTime = new \DateTime($record->recorded_at);
                $diff = $checkInTime->diff($checkOutTime);
                $hours = $diff->h + ($diff->i / 60) + ($diff->days * 24);
                
                // Cap at 8 hours per day for internship purposes
                $hours = min($hours, 8);
                $totalHours += $hours;
                
                $lastCheckIn = null; // Reset for next pair
            }
        }
        
        return round($totalHours, 1);
    }
    
    /**
     * Get RFID attendance details for a specific student
     * Returns check-in/check-out history with calculated hours
     */
    public function getStudentAttendanceDetails(Request $request, $studentId)
    {
        try {
            $coordinatorId = $request->session()->get('coordinator_id') ?? auth()->id();
            $coordinator = User::find($coordinatorId);
            
            if (!$coordinator || $coordinator->role !== 'coordinator') {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized'
                ], 403);
            }
            
            // Get attendance records
            $records = \App\Models\AttendanceRecord::where('student_id', $studentId)
                ->whereIn('type', ['check_in', 'check_out'])
                ->orderBy('recorded_at', 'desc')
                ->get()
                ->map(function($record) {
                    return [
                        'id' => $record->id,
                        'type' => $record->type,
                        'type_label' => $record->type === 'check_in' ? 'Check In' : 'Check Out',
                        'recorded_at' => $record->recorded_at->format('M d, Y h:i A'),
                        'device_id' => $record->device_id,
                        'rfid_tag' => $record->rfid_tag,
                    ];
                });
            
            // Calculate total hours
            $totalHours = $this->calculateStudentAttendanceHours($studentId);
            
            // Get daily breakdown
            $dailyHours = [];
            $checkIns = [];
            
            $allRecords = \App\Models\AttendanceRecord::where('student_id', $studentId)
                ->whereIn('type', ['check_in', 'check_out'])
                ->orderBy('recorded_at')
                ->get();
            
            foreach ($allRecords as $record) {
                $date = $record->recorded_at->format('Y-m-d');
                
                if ($record->type === 'check_in') {
                    $checkIns[$date] = $record->recorded_at;
                } elseif ($record->type === 'check_out' && isset($checkIns[$date])) {
                    $checkIn = $checkIns[$date];
                    // Calculate hours precisely using minutes to capture fractional hours
                    $minutes = $checkIn->diffInMinutes($record->recorded_at);
                    $hours = min(round($minutes / 60, 2), 8);
                    
                    if (!isset($dailyHours[$date])) {
                        $dailyHours[$date] = 0;
                    }
                    $dailyHours[$date] += $hours;
                    unset($checkIns[$date]);
                }
            }
            
            // Format daily hours
            $dailyBreakdown = [];
            foreach ($dailyHours as $date => $hours) {
                $dailyBreakdown[] = [
                    'date' => $date,
                    'date_formatted' => date('M d, Y', strtotime($date)),
                    'hours' => round($hours, 1),
                ];
            }
            
            // Sort by date descending
            usort($dailyBreakdown, function($a, $b) {
                return strtotime($b['date']) - strtotime($a['date']);
            });
            
            return response()->json([
                'success' => true,
                'student_id' => $studentId,
                'total_hours' => $totalHours,
                'required_hours' => 486,
                'progress_percentage' => round(($totalHours / 486) * 100, 1),
                'attendance_count' => $records->count(),
                'recent_records' => $records->take(10),
                'daily_breakdown' => array_slice($dailyBreakdown, 0, 30),
            ]);
            
        } catch (\Exception $e) {
            \Log::error('Error fetching attendance details: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch attendance details',
                'error' => $e->getMessage()
            ], 500);
        }
    }
    
    /**
     * Clear intern count cache for a coordinator
     * Call this when students enroll/unenroll or status changes
     */
    public static function clearInternCountCache($coordinatorId)
    {
        Cache::forget("coordinator:{$coordinatorId}:intern_count");
        Cache::forget("coordinator:{$coordinatorId}:students");
    }
    
    /**
     * Clear students list cache for a coordinator
     * Call this when students enroll, unenroll, or their data changes
     */
    public static function clearStudentsCache($coordinatorId)
    {
        Cache::forget("coordinator:{$coordinatorId}:students");
        \Log::info('Cleared students cache for coordinator', ['coordinator_id' => $coordinatorId]);
    }

    /**
     * Remove a student from coordinator's supervision
     * This will set coordinator_id to null and clear the cache
     */
    public function removeStudent(Request $request, $id)
    {
        try {
            $coordinatorId = $request->session()->get('coordinator_id') ?? auth()->id();
            $coordinator = User::find($coordinatorId);
            
            if (!$coordinator || $coordinator->role !== 'coordinator') {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized - Coordinator not found'
                ], 403);
            }

            // Find the student
            $student = User::where('id', $id)
                ->where('role', 'student')
                ->first();

            if (!$student) {
                return response()->json([
                    'success' => false,
                    'message' => 'Student not found'
                ], 404);
            }

            // Verify the student belongs to this coordinator
            // Allow removal if:
            // 1. Student has this coordinator's ID directly assigned, OR
            // 2. Student is in the same department and has no coordinator assigned
            $isDirectlyAssigned = $student->coordinator_id === $coordinatorId;
            $isDepartmentMatch = !empty($coordinator->department) && 
                                 $student->department === $coordinator->department && 
                                 is_null($student->coordinator_id);
            
            if (!$isDirectlyAssigned && !$isDepartmentMatch) {
                return response()->json([
                    'success' => false,
                    'message' => 'Student is not assigned to this coordinator'
                ], 403);
            }

            // Store student info before removal for logging
            $studentName = $student->name;
            $studentId = $student->student_id;
            $companyId = null;
            $companyName = null;

            // Check if student has company assignment and free up the slot
            $companyIntern = \App\Models\CompanyIntern::where('student_id', $student->student_id)->first();
            if ($companyIntern) {
                $companyId = $companyIntern->company_id;
                $company = \App\Models\Company::find($companyId);
                $companyName = $company ? $company->name : 'Unknown Company';
                
                // Delete the company intern record to free up the slot
                $companyIntern->delete();
                
                \Log::info('Company slot freed up for removed student', [
                    'student_id' => $id,
                    'student_name' => $studentName,
                    'company_id' => $companyId,
                    'company_name' => $companyName
                ]);
            }

            // Remove student from coordinator by setting coordinator_id to null
            $student->update([
                'coordinator_id' => null,
                'coordinator_name' => null,
                'is_enrolled' => false,
            ]);

            // Clear the coordinator's cache for real-time update
            self::clearInternCountCache($coordinatorId);
            self::clearStudentsCache($coordinatorId);

            \Log::info('Student removed from coordinator', [
                'coordinator_id' => $coordinatorId,
                'student_id' => $id,
                'student_name' => $studentName,
                'student_student_id' => $studentId,
                'company_freed' => $companyName ? true : false,
                'company_name' => $companyName
            ]);

            return response()->json([
                'success' => true,
                'message' => "Student {$studentName} has been successfully removed",
                'student' => [
                    'id' => $id,
                    'name' => $studentName,
                    'student_id' => $studentId
                ]
            ]);

        } catch (\Exception $e) {
            \Log::error('Error removing student: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString(),
                'coordinator_id' => $coordinatorId ?? null,
                'student_id' => $id
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to remove student',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Sync all accepted applications with CompanyIntern records
     * This fixes the issue where students were accepted but not recorded in company_interns table
     */
    public function syncAcceptedApplicationsWithInterns(Request $request)
    {
        try {
            // Get all accepted applications that don't have a corresponding CompanyIntern record
            $acceptedApps = Application::where('status', 'accepted')
                ->whereNotIn('student_id', function($query) {
                    $query->select('student_id')
                        ->from('company_interns')
                        ->where('status', 'active');
                })
                ->get();

            $created = [];
            $failed = [];

            foreach ($acceptedApps as $application) {
                try {
                    // Find or create the company
                    $company = $this->ensureCompanyForApplication($application);

                    if (!$company) {
                        $failed[] = [
                            'application_id' => $application->id,
                            'student_name' => $application->student_name,
                            'reason' => 'Could not find or create company'
                        ];
                        continue;
                    }

                    // Find the user
                    $user = \App\Models\User::where('student_id', $application->student_id)->first();

                    // Determine position
                    $position = $application->position;
                    if (empty($position) && $user && !empty($user->field_of_focus)) {
                        $position = $user->field_of_focus;
                    }
                    if (empty($position)) {
                        $position = 'Intern';
                    }

                    // Create CompanyIntern record
                    $companyIntern = \App\Models\CompanyIntern::create([
                        'company_id' => $company->id,
                        'student_id' => $application->student_id,
                        'user_id' => $user?->id,
                        'application_id' => $application->id,
                        'approved_by' => auth()->id() ?? 1,
                        'position' => $position,
                        'department' => $user?->department ?? 'General',
                        'student_email' => $application->student_email,
                        'student_phone' => $user?->phone,
                        'student_name' => $application->student_name,
                        'status' => 'active',
                        'approved_at' => $application->updated_at ?? now(),
                        'start_date' => $user?->start_date ?? $application->updated_at ?? now(),
                        'end_date' => $user?->end_date,
                        'credentials_snapshot' => [
                            'name' => $application->student_name,
                            'email' => $application->student_email,
                            'student_id' => $application->student_id,
                            'department' => $user?->department,
                            'course' => $user?->course,
                            'gender' => $user?->gender,
                            'phone' => $user?->phone,
                        ],
                    ]);

                    // Decrement available slots
                    $company->decrement('available_slots');

                    $created[] = [
                        'application_id' => $application->id,
                        'company_intern_id' => $companyIntern->id,
                        'student_name' => $application->student_name,
                        'company_name' => $company->name,
                        'company_id' => $company->id,
                    ];

                } catch (\Exception $e) {
                    $failed[] = [
                        'application_id' => $application->id,
                        'student_name' => $application->student_name,
                        'reason' => $e->getMessage()
                    ];
                }
            }

            \Log::info('Sync completed for accepted applications', [
                'created_count' => count($created),
                'failed_count' => count($failed),
                'created' => $created,
                'failed' => $failed,
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Sync completed successfully',
                'created_count' => count($created),
                'failed_count' => count($failed),
                'created' => $created,
                'failed' => $failed,
            ]);

        } catch (\Exception $e) {
            \Log::error('Error syncing accepted applications: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString()
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to sync accepted applications',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Update required hours for all enrolled students under this coordinator
     * This will update both the users table and student_progress table
     */
    public function updateRequiredHours(Request $request)
    {
        try {
            $validated = $request->validate([
                'required_hours' => 'required|integer|min:1|max:2000'
            ]);

            $coordinatorId = $request->session()->get('coordinator_id') ?? auth()->id();
            $coordinator = User::find($coordinatorId);

            if (!$coordinator || $coordinator->role !== 'coordinator') {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized - Coordinator not found'
                ], 403);
            }

            $requiredHours = $validated['required_hours'];

            // Get all student IDs under this coordinator (directly assigned or same department)
            $studentQuery = User::where('role', 'student')
                ->where('is_enrolled', true)
                ->where(function($query) use ($coordinatorId, $coordinator) {
                    $query->where('coordinator_id', $coordinatorId)
                          ->orWhere(function($q) use ($coordinator) {
                              if (!empty($coordinator->department)) {
                                  $q->where('department', $coordinator->department)
                                    ->whereNull('coordinator_id');
                              }
                          });
                });

            $studentIds = $studentQuery->pluck('student_id')->toArray();
            $userIds = $studentQuery->pluck('id')->toArray();

            // Update users table
            $updatedUsers = User::whereIn('id', $userIds)
                ->update(['required_hours' => $requiredHours]);

            // Update student_progress table for each student
            $updatedProgress = 0;
            foreach ($studentIds as $studentId) {
                $progress = \App\Models\StudentProgress::where('student_id', $studentId)->first();
                if ($progress) {
                    $progress->hours_required = $requiredHours;
                    $progress->calculateCompletionPercentage();
                    $progress->save();
                    $updatedProgress++;
                } else {
                    // Create student progress record if it doesn't exist
                    $student = User::where('student_id', $studentId)->first();
                    if ($student) {
                        \App\Models\StudentProgress::create([
                            'student_id' => $studentId,
                            'student_name' => $student->name,
                            'student_email' => $student->email,
                            'hours_required' => $requiredHours,
                            'total_hours_worked' => 0,
                            'status' => 'active'
                        ]);
                        $updatedProgress++;
                    }
                }
            }

            // Clear cache for real-time updates
            self::clearStudentsCache($coordinatorId);

            \Log::info('Updated required hours for coordinator students', [
                'coordinator_id' => $coordinatorId,
                'required_hours' => $requiredHours,
                'students_updated' => $updatedUsers,
                'progress_records_updated' => $updatedProgress
            ]);

            return response()->json([
                'success' => true,
                'message' => "Required hours updated to {$requiredHours} hours for all {$updatedUsers} enrolled students",
                'required_hours' => $requiredHours,
                'students_updated' => $updatedUsers,
                'progress_records_updated' => $updatedProgress
            ]);

        } catch (\Exception $e) {
            \Log::error('Error updating required hours: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString()
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to update required hours',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get current required hours setting for this coordinator's students
     */
    public function getRequiredHoursSetting(Request $request)
    {
        try {
            $coordinatorId = $request->session()->get('coordinator_id') ?? auth()->id();
            $coordinator = User::find($coordinatorId);

            if (!$coordinator || $coordinator->role !== 'coordinator') {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized'
                ], 403);
            }

            // Get the most common required_hours value from coordinator's students
            $studentQuery = User::where('role', 'student')
                ->where('is_enrolled', true)
                ->where(function($query) use ($coordinatorId, $coordinator) {
                    $query->where('coordinator_id', $coordinatorId)
                          ->orWhere(function($q) use ($coordinator) {
                              if (!empty($coordinator->department)) {
                                  $q->where('department', $coordinator->department)
                                    ->whereNull('coordinator_id');
                              }
                          });
                });

            $mostCommonHours = $studentQuery
                ->selectRaw('required_hours, COUNT(*) as count')
                ->groupBy('required_hours')
                ->orderByDesc('count')
                ->first();

            $requiredHours = $mostCommonHours ? $mostCommonHours->required_hours : 486;
            $studentCount = $studentQuery->count();

            return response()->json([
                'success' => true,
                'required_hours' => (int) $requiredHours,
                'default_hours' => 486,
                'student_count' => $studentCount,
                'coordinator_id' => $coordinatorId
            ]);

        } catch (\Exception $e) {
            \Log::error('Error getting required hours setting: ' . $e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'Failed to get required hours setting',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get current academic year setting for this coordinator's students
     */
    public function getAcademicYearSetting(Request $request)
    {
        try {
            $coordinatorId = $request->session()->get('coordinator_id') ?? auth()->id();
            $coordinator = User::find($coordinatorId);

            if (!$coordinator || $coordinator->role !== 'coordinator') {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized'
                ], 403);
            }

            // Get the most common academic_year value from coordinator's students
            $studentQuery = User::where('role', 'student')
                ->where('is_enrolled', true)
                ->where(function($query) use ($coordinatorId, $coordinator) {
                    $query->where('coordinator_id', $coordinatorId)
                          ->orWhere(function($q) use ($coordinator) {
                              if (!empty($coordinator->department)) {
                                  $q->where('department', $coordinator->department)
                                    ->whereNull('coordinator_id');
                              }
                          });
                });

            $mostCommonYear = $studentQuery
                ->selectRaw('academic_year, COUNT(*) as count')
                ->groupBy('academic_year')
                ->orderByDesc('count')
                ->first();

            // Default to current year-next year format if no academic year is set
            $defaultYear = now()->format('Y') . '-' . (now()->format('Y') + 1);
            $academicYear = $mostCommonYear ? $mostCommonYear->academic_year : $defaultYear;
            $studentCount = $studentQuery->count();

            return response()->json([
                'success' => true,
                'academic_year' => $academicYear,
                'default_year' => $defaultYear,
                'student_count' => $studentCount,
                'coordinator_id' => $coordinatorId
            ]);

        } catch (\Exception $e) {
            \Log::error('Error getting academic year setting: ' . $e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'Failed to get academic year setting',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Update academic year for all enrolled students under this coordinator
     * or for a specific student
     */
    public function updateAcademicYear(Request $request, $studentId = null)
    {
        try {
            $validated = $request->validate([
                'academic_year' => ['required', 'string', 'regex:/^\d{4}-\d{4}$/'],
            ]);

            $coordinatorId = $request->session()->get('coordinator_id') ?? auth()->id();
            $coordinator = User::find($coordinatorId);

            if (!$coordinator || $coordinator->role !== 'coordinator') {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized'
                ], 403);
            }

            $academicYear = $validated['academic_year'];

            // If studentId is provided, update only that student
            if ($studentId) {
                $student = User::where('role', 'student')
                    ->where('id', $studentId)
                    ->where(function($query) use ($coordinatorId, $coordinator) {
                        $query->where('coordinator_id', $coordinatorId)
                              ->orWhere(function($q) use ($coordinator) {
                                  if (!empty($coordinator->department)) {
                                      $q->where('department', $coordinator->department)
                                        ->whereNull('coordinator_id');
                                  }
                              });
                    })
                    ->first();

                if (!$student) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Student not found or not assigned to you'
                    ], 404);
                }

                $student->academic_year = $academicYear;
                $student->save();

                $updatedCount = 1;
                $message = "Academic year updated for {$student->name}";
            } else {
                // Update all students under this coordinator
                $studentQuery = User::where('role', 'student')
                    ->where('is_enrolled', true)
                    ->where(function($query) use ($coordinatorId, $coordinator) {
                        $query->where('coordinator_id', $coordinatorId)
                              ->orWhere(function($q) use ($coordinator) {
                                  if (!empty($coordinator->department)) {
                                      $q->where('department', $coordinator->department)
                                        ->whereNull('coordinator_id');
                                  }
                              });
                    });

                $updatedCount = $studentQuery->count();
                $studentQuery->update(['academic_year' => $academicYear]);

                $message = "Academic year updated for all {$updatedCount} students";
            }

            \Log::info('Academic year updated by coordinator', [
                'coordinator_id' => $coordinatorId,
                'coordinator_name' => $coordinator->name,
                'academic_year' => $academicYear,
                'student_count' => $updatedCount,
                'student_id' => $studentId ?? 'all'
            ]);

            return response()->json([
                'success' => true,
                'message' => $message,
                'academic_year' => $academicYear,
                'updated_count' => $updatedCount
            ]);

        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid academic year format. Use YYYY-YYYY (e.g., 2026-2027)',
                'errors' => $e->errors()
            ], 422);
        } catch (\Exception $e) {
            \Log::error('Error updating academic year: ' . $e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'Failed to update academic year',
                'error' => $e->getMessage()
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
                \Log::info("Found RFID registration for student", [
                    'student_id' => $studentId,
                    'rfid_tag' => $rfidRegistration->rfid_tag,
                    'current_status' => $rfidRegistration->status,
                    'current_company_id' => $rfidRegistration->company_id,
                    'target_company_id' => $company->id,
                    'target_company_name' => $company->name,
                ]);

                // Check if already linked to this company
                if ($rfidRegistration->company_id === $company->id) {
                    \Log::info("RFID already linked to company {$company->name} for student {$studentId}");
                    return;
                }

                // Link RFID to company
                $rfidRegistration->linkToCompany($company->id, $company->name, $applicationId);

                // Also update the CompanyIntern record with RFID if not set
                $companyIntern = CompanyIntern::where('student_id', $studentId)
                    ->where('company_id', $company->id)
                    ->where('status', 'active')
                    ->first();

                if ($companyIntern && empty($companyIntern->rfid_tag) && $rfidRegistration->rfid_tag) {
                    $companyIntern->registerRfid($rfidRegistration->rfid_tag);
                    \Log::info("RFID {$rfidRegistration->rfid_tag} synced to CompanyIntern record for student {$studentId}");
                }

                \Log::info("RFID {$rfidRegistration->rfid_tag} linked to company {$company->name} for student {$studentId}");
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
            \Log::info("Creating RfidRegistration for approved student {$studentId}", [
                'rfid_tag' => $rfidTag ?? 'PENDING',
                'source' => $companyIntern ? 'CompanyIntern' : ($student->rfid_tag ? 'User' : 'Pending'),
            ]);
            
            // Validate application_id exists before using it
            $validatedAppId = null;
            if ($applicationId) {
                $appExists = \App\Models\CompanyApplication::where('id', $applicationId)->exists();
                if ($appExists) {
                    $validatedAppId = $applicationId;
                } else {
                    \Log::warning("Application ID {$applicationId} not found, setting to null");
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
            
            \Log::info("Created RfidRegistration for student {$studentId} linked to company {$company->name}");

            // Also update the CompanyIntern record with RFID if not set
            $companyIntern = CompanyIntern::where('student_id', $studentId)
                ->where('company_id', $company->id)
                ->where('status', 'active')
                ->first();

            if ($companyIntern && empty($companyIntern->rfid_tag)) {
                $companyIntern->registerRfid($rfidRegistration->rfid_tag);
                \Log::info("RFID {$rfidRegistration->rfid_tag} synced to CompanyIntern record for student {$studentId}");
            }

            \Log::info("RFID {$rfidRegistration->rfid_tag} linked to company {$company->name} for student {$studentId}");
        } catch (\Exception $e) {
            \Log::error("Error syncing RFID with company: " . $e->getMessage(), [
                'student_id' => $student->id,
                'company_id' => $company->id,
                'trace' => $e->getTraceAsString(),
            ]);
        }
    }

    /**
     * Get student documentation folders for a specific student
     * Allows coordinators to view student uploaded photos/files
     */
    public function getStudentDocumentationFolders(Request $request, $studentId)
    {
        try {
            $coordinatorId = $request->session()->get('coordinator_id') ?? auth()->id();
            $coordinator = User::find($coordinatorId);

            if (!$coordinator || $coordinator->role !== 'coordinator') {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized'
                ], 403);
            }

            // Find the student by student_id (string) or user id
            $student = User::where('student_id', $studentId)
                ->orWhere('id', $studentId)
                ->first();

            if (!$student) {
                return response()->json([
                    'success' => false,
                    'message' => 'Student not found'
                ], 404);
            }

            // Verify the student belongs to this coordinator
            $isDirectlyAssigned = $student->coordinator_id === $coordinatorId;
            $isDepartmentMatch = !empty($coordinator->department) &&
                                 $student->department === $coordinator->department;

            if (!$isDirectlyAssigned && !$isDepartmentMatch) {
                return response()->json([
                    'success' => false,
                    'message' => 'Student is not assigned to this coordinator'
                ], 403);
            }

            // Get all folders for this student
            $folders = \App\Models\StudentDocFolder::where('user_id', $student->id)
                ->withCount('files')
                ->withSum('files', 'size')
                ->orderBy('created_at', 'desc')
                ->get();

            return response()->json([
                'success' => true,
                'student' => [
                    'id' => $student->id,
                    'name' => $student->name,
                    'student_id' => $student->student_id,
                ],
                'folders' => $folders->map(function ($folder) {
                    return [
                        'id' => $folder->id,
                        'name' => $folder->name,
                        'description' => $folder->description,
                        'color' => $folder->color,
                        'file_count' => $folder->files_count ?? 0,
                        'total_size' => $this->formatFileSize($folder->files_sum_size ?? 0),
                        'created_at' => $folder->created_at->format('M d, Y'),
                    ];
                }),
                'total_folders' => $folders->count(),
            ]);
        } catch (\Exception $e) {
            \Log::error('Error fetching student documentation folders: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString()
            ]);
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch student folders',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get files in a specific folder for a student
     */
    public function getStudentDocumentationFiles(Request $request, $studentId, $folderId)
    {
        try {
            $coordinatorId = $request->session()->get('coordinator_id') ?? auth()->id();
            $coordinator = User::find($coordinatorId);

            if (!$coordinator || $coordinator->role !== 'coordinator') {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized'
                ], 403);
            }

            // Find the student
            $student = User::where('student_id', $studentId)
                ->orWhere('id', $studentId)
                ->first();

            if (!$student) {
                return response()->json([
                    'success' => false,
                    'message' => 'Student not found'
                ], 404);
            }

            // Verify the student belongs to this coordinator
            $isDirectlyAssigned = $student->coordinator_id === $coordinatorId;
            $isDepartmentMatch = !empty($coordinator->department) &&
                                 $student->department === $coordinator->department;

            if (!$isDirectlyAssigned && !$isDepartmentMatch) {
                return response()->json([
                    'success' => false,
                    'message' => 'Student is not assigned to this coordinator'
                ], 403);
            }

            // Get the folder
            $folder = \App\Models\StudentDocFolder::where('id', $folderId)
                ->where('user_id', $student->id)
                ->first();

            if (!$folder) {
                return response()->json([
                    'success' => false,
                    'message' => 'Folder not found'
                ], 404);
            }

            // Get all files in this folder
            $files = \App\Models\StudentDocFile::where('folder_id', $folderId)
                ->where('user_id', $student->id)
                ->orderBy('created_at', 'desc')
                ->get();

            return response()->json([
                'success' => true,
                'student' => [
                    'id' => $student->id,
                    'name' => $student->name,
                    'student_id' => $student->student_id,
                ],
                'folder' => [
                    'id' => $folder->id,
                    'name' => $folder->name,
                    'color' => $folder->color,
                ],
                'files' => $files->map(function ($file) {
                    return [
                        'id' => $file->id,
                        'name' => $file->name,
                        'original_name' => $file->original_name,
                        'description' => $file->description,
                        'mime_type' => $file->mime_type,
                        'size' => $this->formatFileSize($file->size),
                        'file_type' => $file->file_type,
                        'url' => $file->url,
                        'preview_url' => $file->getPreviewUrl(),
                        'is_image' => $file->isImage(),
                        'created_at' => $file->created_at->format('M d, Y g:i A'),
                    ];
                }),
                'total_files' => $files->count(),
            ]);
        } catch (\Exception $e) {
            \Log::error('Error fetching student documentation files: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString()
            ]);
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch student files',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get all documentation files for a student (across all folders)
     */
    public function getStudentAllDocumentation(Request $request, $studentId)
    {
        try {
            $coordinatorId = $request->session()->get('coordinator_id') ?? auth()->id();
            $coordinator = User::find($coordinatorId);

            if (!$coordinator || $coordinator->role !== 'coordinator') {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized'
                ], 403);
            }

            // Find the student
            $student = User::where('student_id', $studentId)
                ->orWhere('id', $studentId)
                ->first();

            if (!$student) {
                return response()->json([
                    'success' => false,
                    'message' => 'Student not found'
                ], 404);
            }

            // Verify the student belongs to this coordinator
            $isDirectlyAssigned = $student->coordinator_id === $coordinatorId;
            $isDepartmentMatch = !empty($coordinator->department) &&
                                 $student->department === $coordinator->department;

            if (!$isDirectlyAssigned && !$isDepartmentMatch) {
                return response()->json([
                    'success' => false,
                    'message' => 'Student is not assigned to this coordinator'
                ], 403);
            }

            // Get all files for this student with folder info
            $files = \App\Models\StudentDocFile::where('user_id', $student->id)
                ->with('folder')
                ->orderBy('created_at', 'desc')
                ->get();

            // Group by file type
            $groupedFiles = $files->groupBy('file_type');

            return response()->json([
                'success' => true,
                'student' => [
                    'id' => $student->id,
                    'name' => $student->name,
                    'student_id' => $student->student_id,
                ],
                'files' => $files->map(function ($file) {
                    return [
                        'id' => $file->id,
                        'name' => $file->name,
                        'original_name' => $file->original_name,
                        'description' => $file->description,
                        'mime_type' => $file->mime_type,
                        'size' => $this->formatFileSize($file->size),
                        'file_type' => $file->file_type,
                        'url' => $file->url,
                        'preview_url' => $file->getPreviewUrl(),
                        'is_image' => $file->isImage(),
                        'folder_name' => $file->folder?->name ?? 'Unknown Folder',
                        'folder_color' => $file->folder?->color ?? '#4CAF50',
                        'created_at' => $file->created_at->format('M d, Y g:i A'),
                    ];
                }),
                'grouped_by_type' => $groupedFiles->map(function ($typeFiles, $type) {
                    return [
                        'type' => $type,
                        'count' => $typeFiles->count(),
                        'files' => $typeFiles->map(function ($file) {
                            return [
                                'id' => $file->id,
                                'name' => $file->name,
                                'is_image' => $file->isImage(),
                                'preview_url' => $file->getPreviewUrl(),
                                'created_at' => $file->created_at->format('M d, Y'),
                            ];
                        }),
                    ];
                })->values(),
                'total_files' => $files->count(),
                'image_count' => $files->where('file_type', 'image')->count(),
                'document_count' => $files->where('file_type', 'document')->count(),
            ]);
        } catch (\Exception $e) {
            \Log::error('Error fetching student all documentation: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString()
            ]);
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch student documentation',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Helper method to format file size
     */
    private function formatFileSize($bytes)
    {
        $units = ['B', 'KB', 'MB', 'GB'];
        $unitIndex = 0;

        while ($bytes >= 1024 && $unitIndex < count($units) - 1) {
            $bytes /= 1024;
            $unitIndex++;
        }

        return round($bytes, 2) . ' ' . $units[$unitIndex];
    }

    /**
     * Upload a file for a specific student
     */
    public function uploadStudentFile(Request $request)
    {
        try {
            $validated = $request->validate([
                'student_id' => 'required|string',
                'file' => 'required|file|max:10240', // 10MB max
                'description' => 'nullable|string|max:500'
            ]);

            $coordinatorId = $request->session()->get('coordinator_id');
            if (!$coordinatorId) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized - Coordinator not found'
                ], 401);
            }

            $file = $request->file('file');
            $originalName = $file->getClientOriginalName();
            $extension = strtolower($file->getClientOriginalExtension());
            
            // Generate unique filename
            $fileName = uniqid('coord_file_') . '.' . $extension;
            $filePath = 'coordinator_files/' . $coordinatorId . '/' . $fileName;
            
            // Store file
            Storage::disk('public')->put($filePath, file_get_contents($file));

            // Create database record
            $coordinatorFile = CoordinatorFile::create([
                'coordinator_id' => $coordinatorId,
                'student_id' => $validated['student_id'],
                'file_name' => $fileName,
                'original_name' => $originalName,
                'file_path' => $filePath,
                'file_type' => $extension,
                'file_size' => $file->getSize(),
                'description' => $validated['description'] ?? null,
                'status' => 'active',
                'is_read' => false,
            ]);

            // Create notification for student
            $coordinator = User::find($coordinatorId);
            $notificationData = [
                'student_id' => $validated['student_id'],
                'title' => 'New File from Coordinator',
                'message' => 'Your coordinator has shared a file with you: ' . $originalName,
                'type' => 'coordinator_file',
                'data' => [
                    'file_id' => $coordinatorFile->id,
                    'file_name' => $originalName,
                    'file_type' => $extension,
                    'file_size' => $coordinatorFile->readable_size,
                    'description' => $validated['description'] ?? null,
                    'coordinator_name' => $coordinator?->name ?? 'Your Coordinator',
                    'uploaded_at' => now()->toISOString()
                ],
                'is_read' => false,
            ];

            // Use Notification model to create
            \App\Models\Notification::create($notificationData);

            return response()->json([
                'success' => true,
                'message' => 'File uploaded successfully',
                'file' => [
                    'id' => $coordinatorFile->id,
                    'original_name' => $originalName,
                    'file_type' => $extension,
                    'file_size' => $coordinatorFile->readable_size,
                    'description' => $validated['description'] ?? null,
                    'created_at' => $coordinatorFile->created_at->format('M d, Y h:i A')
                ]
            ]);
        } catch (\Exception $e) {
            \Log::error('Error uploading coordinator file: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString()
            ]);
            
            return response()->json([
                'success' => false,
                'message' => 'Failed to upload file: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get files for the currently logged-in student (files sent by coordinator)
     */
    public function getMyCoordinatorFiles(Request $request)
    {
        try {
            $userId = $request->session()->get('user_id');
            if (!$userId) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized'
                ], 401);
            }

            // Get the student record to find the student_id string
            $student = User::find($userId);
            if (!$student) {
                return response()->json([
                    'success' => false,
                    'message' => 'Student not found'
                ], 404);
            }

            // Use student_id string (e.g., "22-00006") for lookup, not the integer user_id
            $studentIdString = $student->student_id ?? $student->ojt_intern_id ?? $userId;

            $files = CoordinatorFile::forStudent($studentIdString)
                ->active()
                ->with(['coordinator' => function ($query) {
                    $query->select('id', 'name');
                }])
                ->orderBy('created_at', 'desc')
                ->get()
                ->map(function ($file) {
                    return [
                        'id' => $file->id,
                        'original_name' => $file->original_name,
                        'file_type' => $file->file_type,
                        'file_size' => $file->readable_size,
                        'description' => $file->description,
                        'is_read' => $file->is_read,
                        'created_at' => $file->created_at->format('M d, Y h:i A'),
                        'file_icon' => $file->file_icon,
                        'coordinator_name' => $file->coordinator?->name ?? 'Your Coordinator'
                    ];
                });

            return response()->json([
                'success' => true,
                'files' => $files,
                'total' => $files->count()
            ]);
        } catch (\Exception $e) {
            \Log::error('Error fetching coordinator files for student: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch files'
            ], 500);
        }
    }

    /**
     * Get files uploaded by coordinator for a specific student
     */
    public function getStudentFiles(Request $request, $studentId)
    {
        try {
            $coordinatorId = $request->session()->get('coordinator_id');
            if (!$coordinatorId) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized'
                ], 401);
            }

            $files = CoordinatorFile::forCoordinator($coordinatorId)
                ->forStudent($studentId)
                ->active()
                ->orderBy('created_at', 'desc')
                ->get()
                ->map(function ($file) {
                    return [
                        'id' => $file->id,
                        'original_name' => $file->original_name,
                        'file_type' => $file->file_type,
                        'file_size' => $file->readable_size,
                        'description' => $file->description,
                        'is_read' => $file->is_read,
                        'created_at' => $file->created_at->format('M d, Y h:i A'),
                        'file_icon' => $file->file_icon
                    ];
                });

            return response()->json([
                'success' => true,
                'files' => $files,
                'total' => $files->count()
            ]);
        } catch (\Exception $e) {
            \Log::error('Error fetching student files: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch files'
            ], 500);
        }
    }

    /**
     * Delete an uploaded file
     */
    public function deleteStudentFile(Request $request, $fileId)
    {
        try {
            $coordinatorId = $request->session()->get('coordinator_id');
            if (!$coordinatorId) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized'
                ], 401);
            }

            $file = CoordinatorFile::forCoordinator($coordinatorId)
                ->findOrFail($fileId);

            // Delete from storage
            if (Storage::disk('public')->exists($file->file_path)) {
                Storage::disk('public')->delete($file->file_path);
            }

            // Soft delete - mark as deleted
            $file->status = 'deleted';
            $file->save();

            return response()->json([
                'success' => true,
                'message' => 'File deleted successfully'
            ]);
        } catch (\Exception $e) {
            \Log::error('Error deleting coordinator file: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to delete file'
            ], 500);
        }
    }

    /**
     * View a coordinator file (inline display without forcing download)
     */
    public function viewStudentFile(Request $request, $fileId)
    {
        try {
            $coordinatorId = $request->session()->get('coordinator_id');
            $studentId = $request->session()->get('student_id') ?? $request->session()->get('user_id');
            
            $query = CoordinatorFile::where('id', $fileId)->active();
            
            // Coordinator can view their own files
            if ($coordinatorId) {
                $query->forCoordinator($coordinatorId);
            }
            // Student can view files sent to them
            elseif ($studentId) {
                $query->forStudent($studentId);
            } else {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized'
                ], 401);
            }

            $file = $query->firstOrFail();

            if (!Storage::disk('public')->exists($file->file_path)) {
                return response()->json([
                    'success' => false,
                    'message' => 'File not found'
                ], 404);
            }

            // Mark as read if student is viewing
            if ($studentId && !$file->is_read) {
                $file->is_read = true;
                $file->read_at = now();
                $file->save();
            }

            // Return file for inline viewing (no Content-Disposition: attachment)
            $path = Storage::disk('public')->path($file->file_path);
            $mimeType = mime_content_type($path) ?: 'application/octet-stream';
            
            return response()->file($path, [
                'Content-Type' => $mimeType,
                'Content-Disposition' => 'inline; filename="' . $file->original_name . '"'
            ]);
        } catch (\Exception $e) {
            \Log::error('Error viewing coordinator file: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to view file'
            ], 500);
        }
    }

    /**
     * Download a coordinator file
     */
    public function downloadStudentFile(Request $request, $fileId)
    {
        try {
            $coordinatorId = $request->session()->get('coordinator_id');
            $studentId = $request->session()->get('student_id') ?? $request->session()->get('user_id');
            
            $query = CoordinatorFile::where('id', $fileId)->active();
            
            // Coordinator can download their own files
            if ($coordinatorId) {
                $query->forCoordinator($coordinatorId);
            }
            // Student can download files sent to them
            elseif ($studentId) {
                $query->forStudent($studentId);
            } else {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized'
                ], 401);
            }

            $file = $query->firstOrFail();

            if (!Storage::disk('public')->exists($file->file_path)) {
                return response()->json([
                    'success' => false,
                    'message' => 'File not found'
                ], 404);
            }

            // Mark as read if student is downloading
            if ($studentId && !$file->is_read) {
                $file->is_read = true;
                $file->read_at = now();
                $file->save();
            }

            return Storage::disk('public')->download($file->file_path, $file->original_name);
        } catch (\Exception $e) {
            \Log::error('Error downloading coordinator file: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to download file'
            ], 500);
        }
    }

    /**
     * Get all files uploaded by coordinator
     */
    public function getCoordinatorFiles(Request $request)
    {
        try {
            $coordinatorId = $request->session()->get('coordinator_id');
            if (!$coordinatorId) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized'
                ], 401);
            }

            $files = CoordinatorFile::forCoordinator($coordinatorId)
                ->active()
                ->with(['student' => function ($query) {
                    $query->select('student_id', 'name');
                }])
                ->orderBy('created_at', 'desc')
                ->get()
                ->map(function ($file) {
                    return [
                        'id' => $file->id,
                        'student_id' => $file->student_id,
                        'student_name' => $file->student?->name ?? 'Unknown Student',
                        'original_name' => $file->original_name,
                        'file_type' => $file->file_type,
                        'file_size' => $file->readable_size,
                        'description' => $file->description,
                        'is_read' => $file->is_read,
                        'created_at' => $file->created_at->format('M d, Y h:i A'),
                        'file_icon' => $file->file_icon
                    ];
                });

            return response()->json([
                'success' => true,
                'files' => $files,
                'total' => $files->count()
            ]);
        } catch (\Exception $e) {
            \Log::error('Error fetching coordinator files: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch files'
            ], 500);
        }
    }

    /**
     * Get all student evaluation files uploaded to this coordinator
     */
    public function getStudentEvaluationFiles(Request $request)
    {
        try {
            $coordinatorId = $request->session()->get('coordinator_id');
            if (!$coordinatorId) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized'
                ], 401);
            }

            $files = StudentEvaluationFile::forCoordinator($coordinatorId)
                ->active()
                ->with(['student' => function ($query) {
                    $query->select('id', 'student_id', 'name', 'first_name', 'last_name', 'email');
                }])
                ->orderBy('created_at', 'desc')
                ->get()
                ->map(function ($file) {
                    // Get student's name - check multiple fields
                    $studentName = 'Unknown Student';
                    if ($file->student) {
                        $studentName = $file->student->name 
                            ?? ($file->student->first_name . ' ' . $file->student->last_name) 
                            ?? $file->student->email 
                            ?? 'Unknown Student';
                    }
                    
                    // Get student's accepted company
                    $companyName = 'No Company Assigned';
                    if ($file->student) {
                        $acceptedApplication = \App\Models\Application::where('student_id', $file->student_id)
                            ->where('status', 'accepted')
                            ->with('company')
                            ->first();
                        
                        if ($acceptedApplication) {
                            $companyName = $acceptedApplication->company?->name ?? 'Unknown Company';
                        }
                    }

                    return [
                        'id' => $file->id,
                        'student_id' => $file->student_id,
                        'student_name' => $studentName,
                        'company_name' => $companyName,
                        'original_name' => $file->original_name,
                        'file_type' => $file->file_type,
                        'file_size' => $file->readable_size,
                        'description' => $file->description,
                        'is_read' => $file->is_read,
                        'created_at' => $file->created_at->format('M d, Y h:i A'),
                        'file_icon' => $file->file_icon
                    ];
                });

            return response()->json([
                'success' => true,
                'files' => $files,
                'total' => $files->count()
            ]);
        } catch (\Exception $e) {
            \Log::error('Error fetching student evaluation files: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch evaluation files'
            ], 500);
        }
    }

    /**
     * Get student evaluation files for a specific student
     */
    public function getStudentEvaluationFilesByStudent(Request $request, $studentId)
    {
        try {
            $coordinatorId = $request->session()->get('coordinator_id');
            if (!$coordinatorId) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized'
                ], 401);
            }

            $files = StudentEvaluationFile::forCoordinator($coordinatorId)
                ->forStudent($studentId)
                ->active()
                ->with(['student' => function ($query) {
                    $query->select('id', 'student_id', 'name');
                }])
                ->orderBy('created_at', 'desc')
                ->get()
                ->map(function ($file) {
                    return [
                        'id' => $file->id,
                        'student_id' => $file->student_id,
                        'student_name' => $file->student?->name ?? 'Unknown Student',
                        'original_name' => $file->original_name,
                        'file_type' => $file->file_type,
                        'file_size' => $file->readable_size,
                        'description' => $file->description,
                        'is_read' => $file->is_read,
                        'created_at' => $file->created_at->format('M d, Y h:i A'),
                        'file_icon' => $file->file_icon
                    ];
                });

            return response()->json([
                'success' => true,
                'files' => $files,
                'total' => $files->count()
            ]);
        } catch (\Exception $e) {
            \Log::error('Error fetching student evaluation files: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch evaluation files'
            ], 500);
        }
    }

    /**
     * View a student evaluation file (inline)
     */
    public function viewStudentEvaluationFile(Request $request, $fileId)
    {
        try {
            $coordinatorId = $request->session()->get('coordinator_id');
            if (!$coordinatorId) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized'
                ], 401);
            }

            $file = StudentEvaluationFile::forCoordinator($coordinatorId)
                ->findOrFail($fileId);

            if (!Storage::disk('public')->exists($file->file_path)) {
                return response()->json([
                    'success' => false,
                    'message' => 'File not found'
                ], 404);
            }

            // Mark as read
            if (!$file->is_read) {
                $file->is_read = true;
                $file->read_at = now();
                $file->save();
            }

            $path = Storage::disk('public')->path($file->file_path);
            $mimeType = mime_content_type($path) ?: 'application/octet-stream';

            return response()->file($path, [
                'Content-Type' => $mimeType,
                'Content-Disposition' => 'inline; filename="' . $file->original_name . '"'
            ]);
        } catch (\Exception $e) {
            \Log::error('Error viewing student evaluation file: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to view file'
            ], 500);
        }
    }

    /**
     * Download a student evaluation file
     */
    public function downloadStudentEvaluationFile(Request $request, $fileId)
    {
        try {
            $coordinatorId = $request->session()->get('coordinator_id');
            if (!$coordinatorId) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized'
                ], 401);
            }

            $file = StudentEvaluationFile::forCoordinator($coordinatorId)
                ->findOrFail($fileId);

            if (!Storage::disk('public')->exists($file->file_path)) {
                return response()->json([
                    'success' => false,
                    'message' => 'File not found'
                ], 404);
            }

            // Mark as read
            if (!$file->is_read) {
                $file->is_read = true;
                $file->read_at = now();
                $file->save();
            }

            return Storage::disk('public')->download($file->file_path, $file->original_name);
        } catch (\Exception $e) {
            \Log::error('Error downloading student evaluation file: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to download file'
            ], 500);
        }
    }
}
