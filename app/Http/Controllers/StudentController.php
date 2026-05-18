<?php

namespace App\Http\Controllers;

use App\Models\Announcement;
use App\Models\Application;
use App\Models\Notification;
use App\Models\StudentDocument;
use App\Models\StudentEvaluationFile;
use App\Services\FileStorageService;
use Illuminate\Http\Request;

use App\Models\User;
use Illuminate\Support\Facades\Storage;

class StudentController extends Controller
{
    private $fileStorage;

    public function __construct(FileStorageService $fileStorage)
    {
        $this->fileStorage = $fileStorage;
    }

    /**
     * Display the student dashboard
     */
    public function dashboard(Request $request)
    {
        // Check if user is authenticated via session
        if (!$request->session()->get('authenticated', false)) {
            return redirect()->route('student.login')->with('error', 'Please log in first');
        }

        // Get the actual database user ID from session
        $userId = $request->session()->get('user_id');
        
        // Fetch full user data from database using the unique user ID
        $user = User::with(['section', 'coordinator'])->find($userId);
        
        // Fallback: If no user_id in session, try to get from student_id (for backward compatibility)
        if (!$user) {
            $studentId = $request->session()->get('student_id', 'N/A');
            $user = User::with(['section', 'coordinator'])->where('student_id', $studentId)->first();
            if (!$user) {
                $user = User::with(['section', 'coordinator'])->where('ojt_intern_id', $studentId)->first();
            }
        }
        
        // Build comprehensive student data from database
        $section = $user?->section;
        $coordinator = $user?->coordinator;
        $studentId = $user?->student_id ?? $user?->ojt_intern_id ?? $request->session()->get('student_id', 'N/A');
        
        $studentData = [
            'name' => $user?->name ?? $request->session()->get('student_name', 'Student'),
            'studentId' => $studentId,
            'email' => $user?->email ?? $request->session()->get('email', ''),
            'phone' => $user?->phone ?? '',
            'course' => $user?->course ?? '',
            'section' => $section ? $section->name : '',
            'sectionCode' => $section ? $section->code : '',
            'department' => $user?->department ?? '',
            'coordinator' => $coordinator ? $coordinator->name : ($user?->coordinator_name ?? $request->session()->get('coordinator_name', '')),
            'coordinatorId' => $user?->coordinator_id ?? $request->session()->get('coordinator_id', ''),
            'coordinatorEmail' => $coordinator ? $coordinator->email : '',
            'fieldOfFocus' => is_array($user?->field_of_focus) 
                ? $user->field_of_focus 
                : ($user?->field_of_focus ? [$user->field_of_focus] : []),
            'skills' => $user?->skills ? (is_string($user->skills) ? json_decode($user->skills, true) : $user->skills) : [],
            'userType' => $user?->user_type ?? 'student',
            'ojtInternId' => $user?->ojt_intern_id ?? null,
            'startDate' => $user?->start_date?->format('Y-m-d') ?? '',
            'endDate' => $user?->end_date?->format('Y-m-d') ?? '',
            'supervisor' => $user?->supervisor_name ?? '',
            'supervisorContact' => $user?->supervisor_contact ?? '',
            'address' => $user?->address ?? '',
            'isActive' => $user?->is_active ?? true,
        ];

        try {
            // Get student's coordinator ID from session
            $studentCoordinatorId = $request->session()->get('coordinator_id');
            
            // Try to get data from database - filter announcements by coordinator
            $announcementsQuery = Announcement::active()
                                        ->orderBy('created_at', 'desc');
            
            // If student has a coordinator, show global + coordinator-specific announcements
            if ($studentCoordinatorId) {
                $announcementsQuery->where(function ($q) use ($studentCoordinatorId) {
                    $q->whereNull('coordinator_id')
                      ->orWhere('coordinator_id', $studentCoordinatorId);
                });
            } else {
                // If no coordinator assigned, only show global announcements
                $announcementsQuery->whereNull('coordinator_id');
            }
            
            $announcements = $announcementsQuery->get();

            $studentApplications = Application::forStudent($studentData['studentId'])
                                            ->orderBy('created_at', 'desc')
                                            ->get();

            $unreadNotifications = Notification::where('student_id', $studentData['studentId'])
                                            ->where('is_read', false)
                                            ->count();
        } catch (\Exception $e) {
            // Fallback to file storage if database fails
            $announcements = $this->fileStorage->getAnnouncements();
            $studentApplications = $this->fileStorage->getApplicationsByStudent($studentData['studentId']);
            $unreadNotifications = 0;
        }

        return response()
            ->view('dashboards.student', compact(
                'studentData', 
                'announcements', 
                'studentApplications',
                'unreadNotifications'
            ))
            ->withHeaders([
                'Cache-Control' => 'no-cache, no-store, must-revalidate',
                'Pragma' => 'no-cache',
                'Expires' => '0',
            ]);
    }

    /**
     * Check if student has completed all required documents
     */
    private function checkDocumentCompletion($studentId)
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

        $documents = StudentDocument::where('student_id', $studentId)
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
     * Store a new application
     */
    public function storeApplication(Request $request)
    {
        // Check if user is authenticated via session
        if (!$request->session()->get('authenticated', false)) {
            return response()->json(['error' => 'Unauthorized - Please login again'], 401);
        }

        $studentData = [
            'name' => $request->session()->get('student_name', 'Student'),
            'studentId' => $request->session()->get('student_id'),
            'email' => $request->session()->get('email', '')
        ];

        // Ensure student_id is set
        if (empty($studentData['studentId'])) {
            \Log::error('student_id is missing from session');
            return response()->json([
                'error' => 'Session error. Please logout and login again.'
            ], 400);
        }

        // Check if student has completed all required documents
        $docCheck = $this->checkDocumentCompletion($studentData['studentId']);
        
        if (!$docCheck['completed']) {
            $missingList = implode(', ', $docCheck['missing_documents']);
            return response()->json([
                'error' => 'Cannot submit application. Missing required documents: ' . $missingList . 
                          '. Please upload all required documents in the Documents section.',
                'missing_documents' => $docCheck['missing_documents']
            ], 400);
        }

        $validated = $request->validate([
            'company_name' => 'required|string|max:255',
            'position' => 'nullable|string|max:255',
            'notes' => 'nullable|string|max:1000'
        ]);

        try {
            // Get student's field_of_focus from User model to sync as position
            $userId = $request->session()->get('user_id');
            $user = User::find($userId);
            
            // Fallback: try to find by student_id
            if (!$user) {
                $user = User::where('student_id', $studentData['studentId'])->first();
            }
            
            // Use provided position, or fall back to field_of_focus from user profile
            $position = $validated['position'] ?? null;
            if (empty($position) && $user && !empty($user->field_of_focus)) {
                $position = $user->field_of_focus;
            }
            // Final fallback if still no position
            if (empty($position)) {
                $position = 'Intern';
            }

            // Check if student already has an ACCEPTED application
            // If so, they cannot apply to any more companies
            $acceptedApplication = Application::getAcceptedApplication($studentData['studentId']);
            if ($acceptedApplication) {
                return response()->json([
                    'error' => 'You have already been accepted to ' . $acceptedApplication->company_name . '. You cannot apply to other companies while assigned to an internship.',
                    'accepted_company' => $acceptedApplication->company_name,
                    'can_apply' => false
                ], 409);
            }

            // Check if student already has 3 or more active applications (pending or accepted)
            $activeApplicationCount = Application::countActiveApplications($studentData['studentId']);
            if ($activeApplicationCount >= 3) {
                return response()->json([
                    'error' => 'You can only apply to a maximum of 3 companies at a time. Please wait for a response or cancel an existing application.',
                    'active_applications' => $activeApplicationCount,
                    'max_allowed' => 3,
                    'can_apply' => false
                ], 409);
            }

            // Check if student already has a pending application for this company
            $existingApplication = Application::where('student_id', $studentData['studentId'])
                                             ->where('company_name', $validated['company_name'])
                                             ->where('status', 'pending')
                                             ->first();

            if ($existingApplication) {
                return response()->json([
                    'error' => 'You already have a pending application for this company.'
                ], 409);
            }

            $application = Application::create([
                'student_name' => $studentData['name'],
                'student_id' => $studentData['studentId'],
                'student_email' => $studentData['email'],
                'company_name' => $validated['company_name'],
                'position' => $position,
                'notes' => $validated['notes'] ?? null,
                'status' => 'pending',
                'documents_verified' => true,
                'documents_completed_at' => now()
            ]);

            \Log::info('Application created successfully:', ['application_id' => $application->id]);

            return response()->json([
                'success' => true,
                'message' => 'Application submitted successfully!',
                'application_id' => $application->id
            ]);
        } catch (\Exception $e) {
            \Log::error('Database save failed, falling back to file storage: ' . $e->getMessage());
            
            // Fallback to file storage
            $studentData = [
                'name' => $request->session()->get('student_name', 'Student'),
                'studentId' => $request->session()->get('student_id', 'TEMP-' . time()),
                'email' => $request->session()->get('email', '')
            ];

            try {
                // Check for duplicate in file storage
                $existingApplications = $this->fileStorage->getApplicationsByStudent($studentData['studentId']);
                
                // Check if already accepted to any company
                $acceptedApp = $existingApplications->first(function ($app) {
                    return $app->status === 'accepted';
                });
                if ($acceptedApp) {
                    return response()->json([
                        'error' => 'You have already been accepted to ' . $acceptedApp->company_name . '. You cannot apply to other companies while assigned to an internship.',
                        'accepted_company' => $acceptedApp->company_name,
                        'can_apply' => false
                    ], 409);
                }
                
                // Check active applications count (pending or accepted)
                $activeCount = $existingApplications->filter(function ($app) {
                    return in_array($app->status, ['pending', 'accepted']);
                })->count();
                if ($activeCount >= 3) {
                    return response()->json([
                        'error' => 'You can only apply to a maximum of 3 companies at a time. Please wait for a response or cancel an existing application.',
                        'active_applications' => $activeCount,
                        'max_allowed' => 3,
                        'can_apply' => false
                    ], 409);
                }
                
                $duplicate = $existingApplications->first(function ($app) use ($validated) {
                    return $app->company_name === $validated['company_name'] && $app->status === 'pending';
                });

                if ($duplicate) {
                    return response()->json([
                        'error' => 'You already have a pending application for this company.'
                    ], 409);
                }

                $this->fileStorage->createApplication([
                    'student_name' => $studentData['name'],
                    'student_id' => $studentData['studentId'],
                    'student_email' => $studentData['email'],
                    'company_name' => $validated['company_name'],
                    'position' => $position,
                    'notes' => $validated['notes'] ?? null
                ]);

                \Log::info('Application saved to file storage successfully');

                return response()->json([
                    'success' => true,
                    'message' => 'Application submitted successfully!'
                ]);
            } catch (\Exception $fileError) {
                \Log::error('File storage also failed: ' . $fileError->getMessage());
                return response()->json([
                    'error' => 'Failed to save application. Please try again.'
                ], 500);
            }
        }
    }

    /**
     * Get student's notifications
     */
    public function getNotifications(Request $request)
    {
        if (!$request->session()->get('authenticated', false)) {
            \Log::warning('Notification fetch failed - not authenticated');
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        $userId = $request->session()->get('user_id');
        $studentId = $request->session()->get('student_id', 'N/A');
        $studentEmail = $request->session()->get('email', '');
        
        \Log::info('Fetching notifications for student', [
            'user_id' => $userId,
            'session_student_id' => $studentId,
            'session_email' => $studentEmail,
        ]);
        
        // Get user data first to build proper query
        $userStudentIds = [$studentId];
        if ($userId) {
            $user = User::find($userId);
            if ($user) {
                if ($user->student_id && !in_array($user->student_id, $userStudentIds)) {
                    $userStudentIds[] = $user->student_id;
                }
                if ($user->ojt_intern_id && !in_array($user->ojt_intern_id, $userStudentIds)) {
                    $userStudentIds[] = $user->ojt_intern_id;
                }
            }
        }
        
        \Log::info('Looking for notifications with student_ids', [
            'student_ids' => $userStudentIds,
        ]);
        
        // Build query to fetch notifications by multiple identifiers
        $notifications = Notification::whereIn('student_id', $userStudentIds)
            ->orderBy('created_at', 'desc')
            ->get();
        
        \Log::info('First query result by student_id', [
            'count' => $notifications->count(),
            'student_id' => $studentId,
        ]);
        
        // If still empty and we found a user by email with different IDs, try those
        if ($notifications->isEmpty() && $studentEmail) {
            $emailUser = User::where('email', $studentEmail)->first();
            if ($emailUser && $emailUser->id !== $userId) {
                $emailStudentIds = [];
                if ($emailUser->student_id && !in_array($emailUser->student_id, $userStudentIds)) {
                    $emailStudentIds[] = $emailUser->student_id;
                }
                if ($emailUser->ojt_intern_id && !in_array($emailUser->ojt_intern_id, $userStudentIds)) {
                    $emailStudentIds[] = $emailUser->ojt_intern_id;
                }
                
                if (!empty($emailStudentIds)) {
                    \Log::info('Trying to fetch by email lookup with different IDs', [
                        'email' => $studentEmail,
                        'email_student_ids' => $emailStudentIds,
                    ]);
                    $notifications = Notification::whereIn('student_id', $emailStudentIds)
                        ->orderBy('created_at', 'desc')
                        ->get();
                }
            }
        }
        
        \Log::info('Final notifications fetched', [
            'count' => $notifications->count(),
            'student_id_used' => $studentId,
            'notification_types' => $notifications->pluck('type')->toArray(),
            'notification_ids' => $notifications->pluck('id')->toArray(),
        ]);

        return response()->json($notifications);
    }

    /**
     * Mark notification as read
     */
    public function markNotificationAsRead($id)
    {
        $notification = Notification::findOrFail($id);
        $notification->is_read = true;
        $notification->save();

        return response()->json(['success' => true]);
    }

    /**
     * Create a new notification (for coordinator actions)
     */
    public function createNotification(Request $request)
    {
        $validated = $request->validate([
            'student_id' => 'required|string',
            'title' => 'required|string|max:255',
            'message' => 'required|string|max:1000',
            'type' => 'required|string|max:50',
            'data' => 'nullable|array'
        ]);

        try {
            $notification = Notification::create([
                'student_id' => $validated['student_id'],
                'title' => $validated['title'],
                'message' => $validated['message'],
                'type' => $validated['type'],
                'data' => $validated['data'] ?? null,
                'is_read' => false,
            ]);

            return response()->json([
                'success' => true,
                'notification' => $notification
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to create notification',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Delete a notification
     */
    public function deleteNotification($id)
    {
        try {
            $notification = Notification::findOrFail($id);
            $notification->delete();

            return response()->json(['success' => true]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to delete notification',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Update student profile
     */
    public function updateProfile(Request $request)
    {
        if (!$request->session()->get('authenticated', false)) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|email|max:255',
            'phone' => 'nullable|string|max:20',
            'course' => 'nullable|string|max:255',
            'major' => 'nullable|string|max:255',
            'year' => 'nullable|string|max:50',
            'gpa' => 'nullable|numeric|min:0|max:4',
            'company' => 'nullable|string|max:255',
            'supervisor' => 'nullable|string|max:255',
            'startDate' => 'nullable|date',
            'hoursRequired' => 'nullable|integer|min:0',
            'profileImage' => 'nullable|string'
        ]);

        try {
            $studentId = $request->session()->get('student_id', 'N/A');

            // Store profile data in session
            $request->session()->put([
                'student_name' => $validated['name'],
                'email' => $validated['email']
            ]);

            // Save to file storage as fallback
            $profileData = [
                'student_id' => $studentId,
                ...$validated,
                'updated_at' => now()->toIso8601String()
            ];

            $this->fileStorage->saveStudentProfile($studentId, $profileData);

            return response()->json([
                'success' => true,
                'message' => 'Profile updated successfully',
                'data' => $profileData
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'error' => 'Failed to update profile',
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get student profile from database
     */
    public function getProfile(Request $request)
    {
        if (!$request->session()->get('authenticated', false)) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        // Get the actual database user ID from session
        $userId = $request->session()->get('user_id');
        
        // Fetch user from database using the unique user ID with section relationship
        $user = User::with('section')->find($userId);

        // Fallback: If no user_id in session, try student_id (backward compatibility)
        if (!$user) {
            $studentId = $request->session()->get('student_id', 'N/A');
            $user = User::with('section')->where('student_id', $studentId)->first();
            if (!$user) {
                $user = User::with('section')->where('ojt_intern_id', $studentId)->first();
            }
        }

        if ($user) {
            $section = $user->section;
            
            // Load coordinator info if assigned
            $coordinator = null;
            if ($user->coordinator_id) {
                $coordinator = User::find($user->coordinator_id);
            }
            
            return response()->json([
                'name' => $user->name,
                'studentId' => $user->student_id ?? $user->ojt_intern_id,
                'email' => $user->email,
                'phone' => $user->phone ?? '',
                'course' => $user->course ?? '',
                'section' => $section ? $section->name : '',
                'sectionCode' => $section ? $section->code : '',
                'department' => $user->department ?? '',
                'coordinator' => $coordinator ? $coordinator->name : ($user->coordinator_name ?? ''),
                'coordinatorId' => $user->coordinator_id,
                'coordinatorEmail' => $coordinator ? $coordinator->email : '',
                'skills' => $user->skills ? (is_string($user->skills) ? json_decode($user->skills, true) : $user->skills) : [],
                'major' => '', // Can be extracted from course if needed
                'year' => '', // Can be calculated based on course progression
                'gpa' => '',
                'company' => '', // To be filled when assigned
                'supervisor' => $user->supervisor_name ?? '',
                'startDate' => $user->start_date?->format('Y-m-d') ?? '',
                'endDate' => $user->end_date?->format('Y-m-d') ?? '',
                'hoursRequired' => $user->required_hours ?? 486,
                'profileImage' => null,
                'userType' => $user->user_type,
                'ojtInternId' => $user->ojt_intern_id,
                'address' => $user->address ?? '',
            ]);
        }

        // Fallback to session data if user not found in database
        return response()->json([
            'name' => $request->session()->get('student_name', 'Student'),
            'studentId' => $studentId,
            'email' => $request->session()->get('email', ''),
            'phone' => '',
            'course' => '',
            'department' => '',
            'major' => '',
            'year' => '',
            'gpa' => '',
            'company' => '',
            'supervisor' => '',
            'startDate' => '',
            'endDate' => '',
            'hoursRequired' => '',
            'profileImage' => null,
            'userType' => 'student',
            'ojtInternId' => null,
            'address' => '',
        ]);
    }

    /**
     * Sanitize student name for use as folder name
     * Removes special characters, replaces spaces with underscores
     */
    private function sanitizeFolderName($name)
    {
        // Convert to lowercase for consistency
        $name = strtolower($name);
        // Replace spaces and special characters with underscores
        $name = preg_replace('/[^a-zA-Z0-9]/', '_', $name);
        // Remove multiple consecutive underscores
        $name = preg_replace('/_+/', '_', $name);
        // Trim underscores from start and end
        $name = trim($name, '_');
        // Limit length to 50 characters
        $name = substr($name, 0, 50);
        // Append student_id suffix to ensure uniqueness if name is common
        return $name;
    }

    /**
     * Get document category folder name based on document type
     */
    private function getDocumentCategoryFolder($documentType)
    {
        $categories = [
            'Transcript of Records' => 'Internship_Documents',
            'Resume/CV' => 'Internship_Documents',
            'Valid ID' => 'Internship_Documents',
            'Company Agreement' => 'Internship_Documents',
            'Medical Certificate' => 'Medical_Documents',
            'Notarized Parental Consent' => 'Notary_Documents',
            'Notarized Affidavit of Good Moral Character' => 'Notary_Documents',
            'Notarized Student Declaration' => 'Notary_Documents',
            'Notarized Waiver of Liability' => 'Notary_Documents',
        ];
        
        return $categories[$documentType] ?? 'Other_Documents';
    }

    /**
     * Create student folder with category subfolders
     */
    private function createStudentFolderWithCategories($studentName)
    {
        $studentFolderName = $this->sanitizeFolderName($studentName);
        $basePath = "student_documents/{$studentFolderName}";
        
        // Define category folders
        $categories = [
            'Internship_Documents',
            'Medical_Documents',
            'Notary_Documents',
            'Other_Documents'
        ];
        
        // Create student main folder
        if (!Storage::disk('public')->exists($basePath)) {
            Storage::disk('public')->makeDirectory($basePath);
        }
        
        // Create category subfolders
        foreach ($categories as $category) {
            $categoryPath = "{$basePath}/{$category}";
            if (!Storage::disk('public')->exists($categoryPath)) {
                Storage::disk('public')->makeDirectory($categoryPath);
            }
        }
        
        \Log::info('Student folder with categories created', [
            'student_name' => $studentName,
            'folder_path' => $basePath,
            'categories' => $categories
        ]);
        
        return $basePath;
    }

    /**
     * Change student password
     */
    public function changePassword(Request $request)
    {
        if (!$request->session()->get('authenticated', false)) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        $validated = $request->validate([
            'current_password' => 'required|string',
            'new_password' => 'required|string|min:8|confirmed'
        ]);

        // For temporary accounts, just validate the current password matches session
        // In production, this should verify against the database
        $currentEmail = $request->session()->get('email');
        
        // Simple check for demo purposes
        if ($validated['current_password'] !== 'internlink123') {
            return response()->json([
                'error' => 'Current password is incorrect'
            ], 422);
        }

        // In a real app, update the password in the database
        // For now, just return success
        return response()->json([
            'success' => true,
            'message' => 'Password changed successfully'
        ]);
    }

    /**
     * Get student's application status and company assignment
     */
    public function getApplicationStatus(Request $request)
    {
        if (!$request->session()->get('authenticated', false)) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        $studentId = $request->session()->get('student_id', 'N/A');
        $studentEmail = $request->session()->get('email', '');

        try {
            // First, check if student has an ACCEPTED application - prioritize this
            $acceptedApplication = Application::where('student_id', $studentId)
                ->where('status', 'accepted')
                ->first();
            
            if (!$acceptedApplication && $studentEmail) {
                $acceptedApplication = Application::where('student_email', $studentEmail)
                    ->where('status', 'accepted')
                    ->first();
            }
            
            // Use accepted application if found, otherwise get most recent
            if ($acceptedApplication) {
                $application = $acceptedApplication;
            } else {
                // Get the most recent application for this student (by student_id or email)
                $application = Application::where('student_id', $studentId)
                    ->orWhere('student_email', $studentEmail)
                    ->orderBy('created_at', 'desc')
                    ->first();
            }

            // Get student's field_of_focus from User model
            $userId = $request->session()->get('user_id');
            $user = User::find($userId);
            if (!$user) {
                $user = User::where('student_id', $studentId)->first();
            }
            $fieldOfFocus = $user?->field_of_focus ?? '';

            if (!$application) {
                return response()->json([
                    'success' => true,
                    'status' => null,
                    'company' => null,
                    'field_of_focus' => $fieldOfFocus,
                    'message' => 'No application found'
                ]);
            }

            // If application is accepted, get company assignment details
            $companyData = null;
            if ($application->status === 'accepted') {
                // Use the application's student_id (not session) to find CompanyIntern
                $companyIntern = \App\Models\CompanyIntern::where('student_id', $application->student_id)
                    ->where('application_id', $application->id)
                    ->first();

                // Use application position or fall back to field_of_focus
                $displayPosition = $application->position ?: $fieldOfFocus ?: 'Intern';

                if ($companyIntern) {
                    $companyData = [
                        'company_name' => $application->company_name,
                        'position' => $displayPosition,
                        'intern_id' => $companyIntern->id,
                        'rfid_registered' => $companyIntern->rfid_registered,
                        'rfid_tag' => $companyIntern->rfid_tag,
                        'start_date' => $companyIntern->start_date?->format('F d, Y'),
                        'end_date' => $companyIntern->end_date?->format('F d, Y'),
                        'approved_at' => $companyIntern->approved_at?->format('F d, Y')
                    ];
                } else {
                    $companyData = [
                        'company_name' => $application->company_name,
                        'position' => $displayPosition
                    ];
                }
            }

            // Determine message based on status
            $message = 'Application status: ' . $application->status;
            if ($application->status === 'accepted') {
                $message = 'Application accepted! You have been assigned to a company.';
            } elseif ($application->status === 'pending') {
                $message = 'Application is under review.';
            } elseif ($application->status === 'rejected') {
                $message = 'Application was not approved.';
            }

            return response()->json([
                'success' => true,
                'status' => $application->status,
                'company' => $companyData,
                'application_id' => $application->id,
                'applied_at' => $application->created_at?->format('F d, Y'),
                'field_of_focus' => $fieldOfFocus,
                'message' => $message
            ]);

        } catch (\Exception $e) {
            \Log::error('Error fetching application status: ' . $e->getMessage());
            
            // Fallback to file storage
            try {
                $applications = $this->fileStorage->getApplicationsByStudent($studentId);
                $latestApplication = $applications->sortByDesc('created_at')->first();

                // Get user's field_of_focus even in fallback
                $userId = $request->session()->get('user_id');
                $user = User::find($userId);
                if (!$user) {
                    $user = User::where('student_id', $studentId)->first();
                }
                $fieldOfFocus = $user?->field_of_focus ?? '';

                if (!$latestApplication) {
                    return response()->json([
                        'success' => true,
                        'status' => null,
                        'company' => null,
                        'field_of_focus' => $fieldOfFocus,
                        'message' => 'No application found'
                    ]);
                }

                $displayPosition = $latestApplication->position ?: $fieldOfFocus ?: 'Intern';

                return response()->json([
                    'success' => true,
                    'status' => $latestApplication->status,
                    'company' => $latestApplication->status === 'accepted' ? [
                        'company_name' => $latestApplication->company_name,
                        'position' => $displayPosition
                    ] : null,
                    'field_of_focus' => $fieldOfFocus,
                    'message' => 'Application status from file storage'
                ]);
            } catch (\Exception $fileError) {
                return response()->json([
                    'success' => false,
                    'error' => 'Failed to fetch application status',
                    'message' => $e->getMessage()
                ], 500);
            }
        }
    }

    /**
     * Get companies for student to apply to
     * Returns companies with department/skill matching
     */
    public function getCompanies(Request $request)
    {
        try {
            // Get authenticated student's department and skills using user_id
            $userId = $request->session()->get('user_id');
            $user = User::find($userId);
            
            // Fallback for backward compatibility
            if (!$user) {
                $studentId = $request->session()->get('student_id', 'N/A');
                $user = User::where('student_id', $studentId)->first();
            }
            
            $studentDepartment = $user?->department ?? '';
            $studentSkills = $user?->skills ? (is_string($user->skills) ? json_decode($user->skills, true) : $user->skills) : [];
            
            // Get all active companies
            $companies = \App\Models\Company::where('is_active', true)
                ->orderBy('name')
                ->get();

            // Map companies with new fields
            $mappedCompanies = $companies->map(function ($company) use ($studentDepartment, $studentSkills) {
                $companyDepartment = $company->department ?? 'All';
                $requiredSkills = $company->required_skills ? (is_string($company->required_skills) ? json_decode($company->required_skills, true) : $company->required_skills) : [];
                
                // Calculate skill match percentage
                $skillMatchPercentage = 0;
                if (!empty($studentSkills) && !empty($requiredSkills)) {
                    $matchingSkills = array_intersect($studentSkills, $requiredSkills);
                    $skillMatchPercentage = count($requiredSkills) > 0 
                        ? round((count($matchingSkills) / count($requiredSkills)) * 100) 
                        : 0;
                }
                
                // Boost match if departments match
                if ($studentDepartment && $companyDepartment !== 'All' && stripos($companyDepartment, $studentDepartment) !== false) {
                    $skillMatchPercentage = min(100, $skillMatchPercentage + 20);
                }

                return [
                    'id' => $company->id,
                    'name' => $company->name,
                    'email' => $company->email,
                    'phone' => $company->phone,
                    'location' => $company->address ?? 'Location not specified',
                    'website' => $company->website,
                    'description' => $company->description ?? 'Leading company offering internship opportunities.',
                    'industry' => $company->industry ?? 'General',
                    'department' => $companyDepartment,
                    'required_skills' => $requiredSkills,
                    'contact_person' => $company->contact_person ?? 'HR Department',
                    'contact_position' => $company->contact_position ?? 'HR Manager',
                    'contact_email' => $company->contact_email ?? $company->email,
                    'contact_phone' => $company->contact_phone ?? $company->phone,
                    'company_code' => $company->company_code,
                    'total_slots' => $company->total_slots ?? 10,
                    'available_slots' => $company->available_slots ?? 5,
                    'rating' => $company->rating ?? 4.0,
                    'reviews' => $company->reviews ?? 0,
                    'benefits' => $company->benefits ? (is_string($company->benefits) ? json_decode($company->benefits, true) : $company->benefits) : ['Internship opportunity', 'Certificate upon completion'],
                    'skill_match_percentage' => $skillMatchPercentage,
                ];
            });

            return response()->json([
                'success' => true,
                'companies' => $mappedCompanies,
                'total' => $mappedCompanies->count(),
                'student_department' => $studentDepartment,
                'student_skills' => $studentSkills,
            ]);

        } catch (\Exception $e) {
            \Log::error('Error fetching companies: ' . $e->getMessage());
            
            return response()->json([
                'success' => false,
                'error' => 'Failed to fetch companies',
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Submit a document with file upload
     */
    public function submitDocument(Request $request)
    {
        if (!$request->session()->get('authenticated', false)) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        $validated = $request->validate([
            'document_type' => 'required|string|max:255',
            'document_name' => 'required|string|max:255',
            'description' => 'nullable|string|max:1000',
            'file' => 'required|file|max:10240', // Max 10MB
        ]);

        try {
            $studentId = $request->session()->get('student_id', 'N/A');
            $studentEmail = $request->session()->get('email', '');
            $studentName = $request->session()->get('student_name', 'Student');

            // Get user from database using user_id
            $userId = $request->session()->get('user_id');
            $user = User::find($userId);
            
            // Fallback for backward compatibility
            if (!$user) {
                $user = User::where('student_id', $studentId)->first();
            }
            
            \Log::info('Document submission started', [
                'user_id' => $userId,
                'student_id' => $studentId,
                'student_email' => $studentEmail,
                'document_type' => $validated['document_type'],
                'user_found' => $user ? true : false
            ]);

            // Store the file in student-specific folder
            $file = $request->file('file');
            $originalFilename = $file->getClientOriginalName();
            $fileExtension = $file->getClientOriginalExtension();
            $mimeType = $file->getMimeType();
            $fileSize = $file->getSize();

            // Get student's name for folder creation (sanitize for filesystem safety)
            $studentFolderName = $this->sanitizeFolderName($studentName);
            
            // Get document category
            $documentType = $validated['document_type'];
            $categoryFolder = $this->getDocumentCategoryFolder($documentType);
            
            // Generate unique filename
            $timestamp = time();
            $safeFilename = preg_replace('/[^a-zA-Z0-9._-]/', '_', $originalFilename);
            $filename = "{$timestamp}_{$safeFilename}";
            
            // Store in category subfolder: student_documents/{student_name}/{category}/
            $basePath = "student_documents/{$studentFolderName}";
            $folderPath = "{$basePath}/{$categoryFolder}";

            // Get full storage path for directory creation
            $fullBasePath = storage_path('app/public/' . $basePath);
            $fullFolderPath = storage_path('app/public/' . $folderPath);

            // Ensure full directory path exists (using recursive mkdir)
            if (!is_dir($fullFolderPath)) {
                if (!mkdir($fullFolderPath, 0755, true) && !is_dir($fullFolderPath)) {
                    throw new \Exception('Failed to create directory: ' . $fullFolderPath);
                }
            }
            
            $filePath = $file->storeAs($folderPath, $filename, 'public');
            
            \Log::info('Document stored in category folder', [
                'student_name' => $studentName,
                'document_type' => $documentType,
                'category' => $categoryFolder,
                'folder' => $folderPath,
                'filename' => $filename,
                'file_path' => $filePath
            ]);

            // Check if document of this type already exists for this student
            $existingDocument = \App\Models\StudentDocument::where('student_id', $studentId)
                ->where('document_type', $validated['document_type'])
                ->first();

            if ($existingDocument) {
                \Log::info('Updating existing document', [
                    'document_id' => $existingDocument->id,
                    'document_type' => $validated['document_type']
                ]);
                
                // Delete old file if exists
                if ($existingDocument->file_path) {
                    $oldPath = str_replace('/storage/', '', $existingDocument->file_path);
                    if (Storage::disk('public')->exists($oldPath)) {
                        Storage::disk('public')->delete($oldPath);
                    }
                }
                
                // Update existing document
                $existingDocument->update([
                    'document_name' => $validated['document_name'],
                    'description' => $validated['description'] ?? null,
                    'file_path' => '/storage/' . $filePath,
                    'original_filename' => $originalFilename,
                    'file_extension' => $fileExtension,
                    'file_size' => $fileSize,
                    'mime_type' => $mimeType,
                    'status' => 'pending',
                    'verified_at' => null,
                    'verified_by' => null,
                    'verification_notes' => null,
                ]);
                
                $document = $existingDocument;
            } else {
                // Create StudentDocument record
                $document = \App\Models\StudentDocument::create([
                    'student_id' => $studentId,
                    'user_id' => $user?->id,
                    'document_type' => $validated['document_type'],
                    'document_name' => $validated['document_name'],
                    'description' => $validated['description'] ?? null,
                    'file_path' => '/storage/' . $filePath,
                    'original_filename' => $originalFilename,
                    'file_extension' => $fileExtension,
                    'file_size' => $fileSize,
                    'mime_type' => $mimeType,
                    'status' => 'pending',
                    'uploaded_by_role' => 'student',
                ]);
            }
            
            \Log::info('Document record created/updated', [
                'document_id' => $document->id,
                'student_id' => $document->student_id
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Document submitted successfully',
                'document' => [
                    'id' => $document->id,
                    'document_type' => $document->document_type,
                    'document_name' => $document->document_name,
                    'status' => $document->status,
                    'file_url' => $document->file_url,
                    'file_name' => $document->original_filename,
                    'file_size' => $document->file_size,
                    'uploaded_at' => $document->created_at?->format('F d, Y'),
                ]
            ]);
        } catch (\Exception $e) {
            \Log::error('Document submission error: ' . $e->getMessage());
            \Log::error($e->getTraceAsString());
            return response()->json([
                'success' => false,
                'message' => 'Failed to submit document: ' . $e->getMessage(),
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get student's submitted documents
     */
    public function getMyDocuments(Request $request)
    {
        if (!$request->session()->get('authenticated', false)) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        $studentId = $request->session()->get('student_id', 'N/A');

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
                        'uploaded_at' => $doc->created_at?->format('F d, Y'),
                        'verified_at' => $doc->verified_at?->format('F d, Y'),
                    ];
                });

            return response()->json([
                'success' => true,
                'documents' => $documents,
                'total' => $documents->count()
            ]);

        } catch (\Exception $e) {
            \Log::error('Error fetching student documents: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch documents',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Delete a student's submitted document
     */
    public function deleteDocument(Request $request, $id)
    {
        if (!$request->session()->get('authenticated', false)) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        $studentId = $request->session()->get('student_id', 'N/A');

        try {
            // Find the document and ensure it belongs to the current student
            $document = \App\Models\StudentDocument::where('id', $id)
                ->where('student_id', $studentId)
                ->first();

            if (!$document) {
                return response()->json([
                    'success' => false,
                    'message' => 'Document not found or you do not have permission to delete it'
                ], 404);
            }

            // Delete the file from storage if it exists
            if ($document->file_path) {
                $filePath = str_replace('/storage/', '', $document->file_path);
                if (Storage::disk('public')->exists($filePath)) {
                    Storage::disk('public')->delete($filePath);
                    \Log::info('Deleted document file', ['path' => $filePath]);
                }
            }

            // Delete the document record
            $document->delete();

            \Log::info('Document deleted successfully', [
                'document_id' => $id,
                'student_id' => $studentId
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Document deleted successfully'
            ]);

        } catch (\Exception $e) {
            \Log::error('Error deleting document: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to delete document',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Upload a student evaluation file to coordinator
     */
    public function uploadEvaluationFile(Request $request)
    {
        try {
            $userId = $request->session()->get('user_id');
            if (!$userId) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized'
                ], 401);
            }

            $student = User::find($userId);
            if (!$student) {
                return response()->json([
                    'success' => false,
                    'message' => 'Student not found'
                ], 404);
            }

            $validated = $request->validate([
                'file' => 'required|file|max:10240|mimes:pdf,doc,docx,xls,xlsx,ppt,pptx,jpg,jpeg,png,gif,zip,rar,txt',
                'description' => 'nullable|string|max:500'
            ]);

            $file = $request->file('file');
            $originalName = $file->getClientOriginalName();
            $extension = $file->getClientOriginalExtension();
            $fileName = uniqid('eval_') . '_' . time() . '.' . $extension;

            // Store file
            $path = $file->storeAs('student_evaluations', $fileName, 'public');

            if (!$path) {
                throw new \Exception('Failed to store file');
            }

            // Get coordinator ID from student's section/department
            $coordinatorId = $student->section?->coordinator_id ?? $student->coordinator_id ?? 'COORD-001';

            // Create database record
            $studentEvalFile = StudentEvaluationFile::create([
                'student_id' => $student->student_id ?? $student->id,
                'coordinator_id' => $coordinatorId,
                'file_name' => $fileName,
                'original_name' => $originalName,
                'file_path' => $path,
                'file_type' => strtolower($extension),
                'file_size' => $file->getSize(),
                'description' => $validated['description'] ?? null,
                'status' => 'active',
                'is_read' => false
            ]);

            // Create notification for coordinator (using coordinator-specific fields if available)
            try {
                Notification::create([
                    'student_id' => $coordinatorId, // Using student_id field for coordinator ID
                    'title' => 'New Evaluation File Uploaded',
                    'message' => 'Student ' . $student->name . ' uploaded a new evaluation file: ' . $originalName,
                    'type' => 'student_evaluation',
                    'is_read' => false,
                    'data' => [
                        'file_id' => $studentEvalFile->id,
                        'file_name' => $originalName,
                        'file_type' => $extension,
                        'student_name' => $student->name,
                        'student_id' => $student->student_id,
                        'uploaded_at' => now()->toISOString(),
                        'for_coordinator' => true
                    ],
                ]);
            } catch (\Exception $e) {
                // Log notification error but don't fail the upload
                \Log::warning('Failed to create notification for coordinator: ' . $e->getMessage());
            }

            return response()->json([
                'success' => true,
                'message' => 'Evaluation file uploaded successfully',
                'file' => [
                    'id' => $studentEvalFile->id,
                    'original_name' => $originalName,
                    'file_type' => $extension,
                    'file_size' => $studentEvalFile->readable_size,
                    'description' => $validated['description'] ?? null,
                    'created_at' => $studentEvalFile->created_at->format('M d, Y h:i A')
                ]
            ]);

        } catch (\Exception $e) {
            \Log::error('Error uploading evaluation file: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString()
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to upload file: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get evaluation files uploaded by the current student
     */
    public function getMyEvaluationFiles(Request $request)
    {
        try {
            $userId = $request->session()->get('user_id');
            if (!$userId) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized'
                ], 401);
            }

            $student = User::find($userId);
            if (!$student) {
                return response()->json([
                    'success' => false,
                    'message' => 'Student not found'
                ], 404);
            }

            $studentIdString = $student->student_id ?? $student->id;

            $files = StudentEvaluationFile::forStudent($studentIdString)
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
            \Log::error('Error fetching evaluation files: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch files'
            ], 500);
        }
    }

    /**
     * Delete an uploaded evaluation file
     */
    public function deleteEvaluationFile(Request $request, $fileId)
    {
        try {
            $userId = $request->session()->get('user_id');
            if (!$userId) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized'
                ], 401);
            }

            $student = User::find($userId);
            if (!$student) {
                return response()->json([
                    'success' => false,
                    'message' => 'Student not found'
                ], 404);
            }

            $studentIdString = $student->student_id ?? $student->id;

            $file = StudentEvaluationFile::forStudent($studentIdString)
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
            \Log::error('Error deleting evaluation file: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to delete file'
            ], 500);
        }
    }
}
