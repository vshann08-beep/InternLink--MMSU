<?php

namespace App\Http\Controllers;

use App\Models\Department;
use App\Models\Section;
use App\Models\StudentEnrollment;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use App\Http\Controllers\CoordinatorController;

class StudentEnrollmentController extends Controller
{
    /**
     * Show department selection page (now shows Coordinators)
     * Filters coordinators by student's department
     */
    public function showDepartmentSelection(Request $request)
    {
        // Check if user is in pre-enrollment state
        if (!$request->session()->get('pre_enrollment', false)) {
            return redirect()->route('student.login');
        }

        // Get the student's department from temp user data
        $tempUserId = $request->session()->get('temp_user_id');
        $studentDepartment = null;
        
        if ($tempUserId) {
            $user = User::find($tempUserId);
            if ($user) {
                $studentDepartment = $user->department;
            }
        }

        // Query coordinators - filter by student's department if available
        $coordinatorsQuery = User::where('role', 'coordinator')
            ->where('is_active', true)
            ->where('department', '!=', 'All Departments');
        
        // If student has a department, only show coordinators from that department
        if ($studentDepartment) {
            $coordinatorsQuery->where('department', $studentDepartment);
        }
        
        $coordinators = $coordinatorsQuery
            ->select('id', 'name', 'email', 'department', 'employee_id')
            ->orderBy('department')
            ->orderBy('name')
            ->get();

        return view('auth.coordinator-selection', compact('coordinators', 'studentDepartment'));
    }

    /**
     * Get coordinators for API
     * Supports filtering by student's department
     */
    public function getCoordinators(Request $request)
    {
        $query = User::where('role', 'coordinator')
            ->where('is_active', true)
            ->where('department', '!=', 'All Departments');
        
        // Filter by department if provided (for enrollment filtering)
        if ($request->has('department')) {
            $query->where('department', $request->input('department'));
        }
        
        $coordinators = $query->select('id', 'name', 'email', 'department', 'employee_id')
            ->orderBy('department')
            ->orderBy('name')
            ->get();

        // Group by department
        $grouped = $coordinators->groupBy('department')->map(function ($items) {
            return $items->map(function ($coordinator) {
                return [
                    'id' => $coordinator->id,
                    'name' => $coordinator->name,
                    'email' => $coordinator->email,
                    'employee_id' => $coordinator->employee_id,
                ];
            });
        });

        return response()->json($grouped);
    }

    /**
     * Handle coordinator selection
     */
    public function selectDepartment(Request $request)
    {
        if (!$request->session()->get('pre_enrollment', false)) {
            return redirect()->route('student.login');
        }

        $validated = $request->validate([
            'coordinator_id' => 'required|exists:users,id',
        ]);

        $coordinator = User::where('id', $validated['coordinator_id'])
            ->where('role', 'coordinator')
            ->firstOrFail();
        
        // Store coordinator in session and redirect to field of focus selection
        $request->session()->put('selected_coordinator', [
            'id' => $coordinator->id,
            'name' => $coordinator->name,
            'email' => $coordinator->email,
            'department' => $coordinator->department,
            'employee_id' => $coordinator->employee_id,
        ]);

        return redirect()->route('student.field.focus');
    }

    /**
     * Show field of focus selection page
     */
    public function showFieldOfFocus(Request $request)
    {
        if (!$request->session()->get('pre_enrollment', false) || !$request->session()->has('selected_coordinator')) {
            return redirect()->route('student.login');
        }

        $coordinator = $request->session()->get('selected_coordinator');
        return view('auth.field-of-focus', compact('coordinator'));
    }

    /**
     * Handle field of focus selection - redirect to passkey entry
     */
    public function selectFieldOfFocus(Request $request)
    {
        if (!$request->session()->get('pre_enrollment', false) || !$request->session()->has('selected_coordinator')) {
            return redirect()->route('student.login');
        }

        $validated = $request->validate([
            'field_of_focus' => 'required|array|min:1',
            'field_of_focus.*' => 'string',
            'other_field' => 'nullable|string|max:100',
        ]);

        // Handle custom "Other" field input
        $fieldOfFocus = $validated['field_of_focus'];
        if (in_array('Other', $fieldOfFocus) && !empty($validated['other_field'])) {
            // Replace 'Other' with the custom value
            $fieldOfFocus = array_map(function($field) use ($validated) {
                return $field === 'Other' ? $validated['other_field'] : $field;
            }, $fieldOfFocus);
        }

        // Store field of focus in session and redirect to passkey entry
        $request->session()->put('selected_field_of_focus', $fieldOfFocus);

        return redirect()->route('student.passkey.entry');
    }

    /**
     * Show passkey entry page
     */
    public function showPasskeyEntry(Request $request)
    {
        if (!$request->session()->get('pre_enrollment', false) || 
            !$request->session()->has('selected_coordinator') || 
            !$request->session()->has('selected_field_of_focus')) {
            return redirect()->route('student.login');
        }

        $coordinator = $request->session()->get('selected_coordinator');
        $fieldOfFocus = $request->session()->get('selected_field_of_focus');

        return view('auth.passkey-entry', compact('coordinator', 'fieldOfFocus'));
    }

    /**
     * Verify passkey and complete enrollment
     */
    public function verifyPasskey(Request $request)
    {
        if (!$request->session()->get('pre_enrollment', false) || 
            !$request->session()->has('selected_coordinator') || 
            !$request->session()->has('selected_field_of_focus')) {
            return redirect()->route('student.login');
        }

        $validated = $request->validate([
            'passkey' => 'required|string|size:6',
        ]);

        $coordinatorData = $request->session()->get('selected_coordinator');
        $fieldOfFocus = $request->session()->get('selected_field_of_focus');
        
        // Support both temp_user_data (full data) and temp_user_id (user ID only)
        $tempUserData = $request->session()->get('temp_user_data');
        $tempUserId = $request->session()->get('temp_user_id');
        
        // If we only have temp_user_id, fetch the user from database
        if (!$tempUserData && $tempUserId) {
            $user = User::find($tempUserId);
            if ($user) {
                $tempUserData = [
                    'id' => $user->id,
                    'email' => $user->email,
                    'name' => $user->name,
                    'student_id' => $user->student_id ?? $user->ojt_intern_id,
                    'department' => $user->department,
                    'course' => $user->course,
                    'gender' => $user->gender,
                    'phone' => $user->phone,
                ];
                // Store for future use
                $request->session()->put('temp_user_data', $tempUserData);
            }
        }

        // Find section by passkey within the coordinator's department
        $passkey = strtoupper($validated['passkey']);
        
        \Log::info('Verifying passkey for enrollment', [
            'passkey' => $passkey,
            'coordinator_department' => $coordinatorData['department'] ?? 'N/A',
            'has_temp_user_data' => !!$tempUserData,
            'has_temp_user_id' => !!$tempUserId,
        ]);

        // Find section by passkey (case-insensitive) in the coordinator's department
        $section = Section::whereRaw('UPPER(passkey) = ?', [$passkey])
            ->where('is_active', true)
            ->with('department')
            ->first();

        if (!$section) {
            \Log::warning('Invalid passkey entered', ['passkey' => $passkey]);
            return back()->withErrors(['passkey' => 'Invalid passkey. Please check with your coordinator for the correct passkey.']);
        }

        // Verify the section belongs to the coordinator's department
        if ($section->department->name !== $coordinatorData['department']) {
            \Log::warning('Passkey does not match coordinator department', [
                'passkey' => $passkey,
                'section_department' => $section->department->name,
                'coordinator_department' => $coordinatorData['department']
            ]);
            return back()->withErrors(['passkey' => 'Invalid passkey for this coordinator. Please check with your coordinator for the correct passkey.']);
        }

        // Check if section has available slots
        if (!$section->hasAvailableSlots()) {
            \Log::warning('Section is full', ['section_id' => $section->id]);
            return back()->withErrors(['passkey' => 'This section is already full. Please contact your coordinator.']);
        }

        // Get the coordinator
        $coordinator = User::where('id', $coordinatorData['id'])
            ->where('role', 'coordinator')
            ->first();

        if (!$coordinator) {
            return back()->withErrors(['passkey' => 'Invalid coordinator. Please try again.']);
        }

        // Debug: Check temp_user_data
        if (!$tempUserData || !isset($tempUserData['email'])) {
            \Log::error('Missing temp_user_data in session', [
                'temp_user_data' => $tempUserData,
                'temp_user_id' => $tempUserId,
                'session_id' => $request->session()->getId(),
                'session_keys' => array_keys($request->session()->all()),
            ]);
            return back()->withErrors(['passkey' => 'Session data missing. Please restart enrollment from the beginning.']);
        }

        try {
            DB::transaction(function () use ($tempUserData, $coordinatorData, $coordinator, $fieldOfFocus, $section, $passkey, $request) {
                \Log::info('Starting enrollment transaction', [
                    'email' => $tempUserData['email'],
                    'section_id' => $section->id,
                    'coordinator_id' => $coordinator->id,
                    'coordinator_name' => $coordinatorData['name'],
                    'coordinator_department' => $coordinatorData['department'],
                ]);
                
                // Sync department from coordinator (e.g., Christian Sagadraca -> Information Technology)
                $assignedDepartment = $coordinatorData['department'];
                
                // Create or update user with coordinator, section, field of focus, and course
                // IMPORTANT: Match on BOTH email AND student_id to prevent credential mismatch
                $user = User::updateOrCreate(
                    [
                        'email' => $tempUserData['email'],
                        'student_id' => $tempUserData['student_id'],
                    ],
                    [
                        'name' => $tempUserData['name'],
                        'student_id' => $tempUserData['student_id'],
                        'email' => $tempUserData['email'],
                        'role' => 'student',
                        'user_type' => 'student',
                        'verification_status' => 'verified',
                        'coordinator_id' => $coordinatorData['id'],
                        'coordinator_name' => $coordinatorData['name'],
                        'department' => $assignedDepartment, // Sync from coordinator's department
                        'course' => $section->department->name, // Set course from department
                        'field_of_focus' => is_array($fieldOfFocus) ? $fieldOfFocus : [$fieldOfFocus],
                        'section_id' => $section->id,
                        'is_enrolled' => true,
                        'enrolled_at' => now(),
                    ]
                );

                \Log::info('User created/updated with department', [
                    'user_id' => $user->id,
                    'department' => $assignedDepartment,
                ]);

                // Increment section enrolled count
                $section->incrementEnrolledCount();

                // Create or update enrollment record
                StudentEnrollment::updateOrCreate(
                    ['user_id' => $user->id],
                    [
                        'department_id' => $section->department_id,
                        'section_id' => $section->id,
                        'passkey_used' => $passkey,
                        'enrolled_at' => now(),
                        'enrolled_by' => null, // Self-enrollment
                    ]
                );

                \Log::info('Enrollment record created/updated');

                // Log the user in
                Auth::login($user);

                // Create student folder for documents
                $this->createStudentFolder($user->name);

                // Set session data
                $request->session()->regenerate();
                $request->session()->put([
                    'user_id' => $user->id,
                    'student_name' => $user->name,
                    'student_id' => $user->student_id,
                    'email' => $user->email,
                    'authenticated' => true,
                    'user_type' => 'student',
                    'coordinator_id' => $coordinatorData['id'],
                    'coordinator_name' => $coordinatorData['name'],
                    'department' => $coordinatorData['department'],
                    'field_of_focus' => $fieldOfFocus,
                    'section_id' => $section->id,
                    'is_enrolled' => true,
                ]);

                // Clear pre-enrollment session data
                $request->session()->forget([
                    'pre_enrollment',
                    'temp_user_data',
                    'selected_coordinator',
                    'selected_field_of_focus',
                ]);
                
                // Clear coordinator's caches for real-time update
                if ($coordinator) {
                    CoordinatorController::clearInternCountCache($coordinator->id);
                    CoordinatorController::clearStudentsCache($coordinator->id);
                }
            });

            return redirect()->route('student.dashboard')->with('success', 'You have been successfully enrolled!');

        } catch (\Exception $e) {
            \Log::error('Enrollment error: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString(),
                'temp_user_data' => $tempUserData ?? null,
                'section_id' => $section->id ?? null,
                'coordinator_id' => $coordinator->id ?? null
            ]);
            return back()->withErrors(['passkey' => 'Error: ' . $e->getMessage()]);
        }
    }

    /**
     * Show section selection page
     */
    public function showSectionSelection(Request $request)
    {
        if (!$request->session()->get('pre_enrollment', false) || !$request->session()->has('selected_department')) {
            return redirect()->route('student.login');
        }

        $departmentData = $request->session()->get('selected_department');
        $department = Department::with(['sections' => function ($query) {
            $query->where('is_active', true)
                  ->whereColumn('enrolled_count', '<', 'max_students');
        }])->findOrFail($departmentData['id']);

        return view('auth.section-selection', compact('department'));
    }

    /**
     * Handle section selection
     */
    public function selectSection(Request $request)
    {
        if (!$request->session()->get('pre_enrollment', false) || !$request->session()->has('selected_department')) {
            return redirect()->route('student.login');
        }

        $validated = $request->validate([
            'section_id' => 'required|exists:sections,id',
        ]);

        $section = Section::with('department')->findOrFail($validated['section_id']);
        
        // Check if section has available slots
        if (!$section->hasAvailableSlots()) {
            return back()->withErrors(['section' => 'This section is already full. Please select another section.']);
        }

        // Store in session and redirect to passkey entry
        $request->session()->put('selected_section', [
            'id' => $section->id,
            'name' => $section->name,
            'code' => $section->code,
            'department_name' => $section->department->name,
        ]);

        return redirect()->route('student.passkey.entry');
    }

    /**
     * API: Get all departments with sections
     */
    public function getDepartments()
    {
        $departments = Department::active()
            ->with(['activeSections' => function ($query) {
                $query->select('id', 'department_id', 'name', 'code', 'max_students', 'enrolled_count', 'is_active')
                      ->where('is_active', true);
            }])
            ->get(['id', 'name', 'code', 'description']);

        return response()->json($departments);
    }

    /**
     * API: Verify passkey for a section
     */
    public function apiVerifyPasskey(Request $request)
    {
        $validated = $request->validate([
            'section_id' => 'required|exists:sections,id',
            'passkey' => 'required|string',
        ]);

        $section = Section::findOrFail($validated['section_id']);

        $isValid = $section->verifyPasskey(strtoupper($validated['passkey']));

        return response()->json([
            'valid' => $isValid,
            'has_available_slots' => $section->hasAvailableSlots(),
        ]);
    }

    /**
     * Check if user needs enrollment
     */
    public function checkEnrollmentStatus(Request $request)
    {
        $studentId = $request->session()->get('student_id');
        
        if (!$studentId) {
            return response()->json(['enrolled' => false]);
        }

        $user = User::where('student_id', $studentId)->first();
        
        if (!$user) {
            return response()->json(['enrolled' => false]);
        }

        return response()->json([
            'enrolled' => $user->is_enrolled,
            'section_id' => $user->section_id,
            'department' => $user->department,
        ]);
    }

    /**
     * API: Verify passkey and get coordinator info for enrollment
     */
    public function verifyPasskeyForEnrollment(Request $request)
    {
        $validated = $request->validate([
            'passkey' => 'required|string|size:6',
        ]);

        $passkey = strtoupper($validated['passkey']);
        
        \Log::info('Passkey verification attempt', ['passkey' => $passkey]);

        // Find section by passkey (case-insensitive)
        $section = Section::whereRaw('UPPER(passkey) = ?', [$passkey])
            ->where('is_active', true)
            ->with('department')
            ->first();
            
        \Log::info('Section lookup result', [
            'found' => $section ? true : false,
            'section_id' => $section?->id,
            'section_name' => $section?->name
        ]);

        if (!$section) {
            // Check if section exists but is inactive
            $inactiveSection = Section::whereRaw('UPPER(passkey) = ?', [$passkey])->first();
            if ($inactiveSection) {
                return response()->json([
                    'success' => false,
                    'message' => 'This section is currently inactive. Please contact your coordinator.',
                ], 400);
            }
            
            return response()->json([
                'success' => false,
                'message' => 'Invalid passkey. Please check with your coordinator.',
            ], 404);
        }

        // Check if section has available slots
        if (!$section->hasAvailableSlots()) {
            return response()->json([
                'success' => false,
                'message' => 'This section is already full. Please contact your coordinator.',
            ], 400);
        }

        // Get coordinator for this department
        $coordinator = User::where('role', 'coordinator')
            ->where('department', $section->department->name)
            ->where('is_active', true)
            ->first();

        if (!$coordinator) {
            return response()->json([
                'success' => false,
                'message' => 'No coordinator found for this department. Please contact support.',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'section' => [
                'id' => $section->id,
                'name' => $section->name,
                'code' => $section->code,
                'available_slots' => $section->available_slots,
            ],
            'department' => [
                'id' => $section->department->id,
                'name' => $section->department->name,
                'code' => $section->department->code,
            ],
            'coordinator' => [
                'id' => $coordinator->id,
                'name' => $coordinator->name,
                'email' => $coordinator->email,
                'employee_id' => $coordinator->employee_id,
            ],
        ]);
    }

    /**
     * Enroll student using passkey only
     */
    public function enrollWithPasskey(Request $request)
    {
        $validated = $request->validate([
            'student_id' => 'required|string',
            'email' => 'required|email',
            'name' => 'required|string',
            'password' => 'required|string',
            'passkey' => 'required|string|size:6',
        ]);

        $passkey = strtoupper($validated['passkey']);
        
        \Log::info('Enrollment attempt with passkey', ['passkey' => $passkey, 'email' => $validated['email']]);

        // Find section by passkey (case-insensitive)
        $section = Section::whereRaw('UPPER(passkey) = ?', [$passkey])
            ->where('is_active', true)
            ->with('department')
            ->first();

        if (!$section) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid passkey.',
            ], 404);
        }

        if (!$section->hasAvailableSlots()) {
            return response()->json([
                'success' => false,
                'message' => 'Section is full.',
            ], 400);
        }

        // Get coordinator
        $coordinator = User::where('role', 'coordinator')
            ->where('department', $section->department->name)
            ->where('is_active', true)
            ->first();

        try {
            DB::transaction(function () use ($validated, $section, $coordinator, $passkey) {
                // Sync department from coordinator (ensures consistency)
                $department = $coordinator->department ?? $section->department->name;
                
                \Log::info('Enrolling student with coordinator department', [
                    'coordinator_id' => $coordinator->id,
                    'coordinator_name' => $coordinator->name,
                    'coordinator_department' => $coordinator->department,
                    'section_department' => $section->department->name,
                    'assigned_department' => $department,
                ]);
                
                // Create or update student with course from department
                // IMPORTANT: Match on BOTH email AND student_id to prevent credential mismatch
                $user = User::updateOrCreate(
                    [
                        'email' => $validated['email'],
                        'student_id' => $validated['student_id'],
                    ],
                    [
                        'name' => $validated['name'],
                        'student_id' => $validated['student_id'],
                        'password' => Hash::make($validated['password']),
                        'role' => 'student',
                        'user_type' => 'student',
                        'section_id' => $section->id,
                        'department' => $department, // Sync from coordinator's department
                        'course' => $section->department->name, // Set course from department
                        'coordinator_id' => $coordinator->id,
                        'coordinator_name' => $coordinator->name,
                        'is_enrolled' => true,
                        'enrolled_at' => now(),
                        'verification_status' => 'verified',
                    ]
                );

                // Increment section enrolled count
                $section->incrementEnrolledCount();

                // Create or update enrollment record
                StudentEnrollment::updateOrCreate(
                    ['user_id' => $user->id],
                    [
                        'department_id' => $section->department_id,
                        'section_id' => $section->id,
                        'passkey_used' => $passkey,
                        'enrolled_at' => now(),
                        'enrolled_by' => null, // Self-enrollment
                    ]
                );
                
                // Create student folder for documents
                $this->createStudentFolder($user->name);
                
                // Clear coordinator's caches for real-time update
                if ($coordinator) {
                    CoordinatorController::clearInternCountCache($coordinator->id);
                    CoordinatorController::clearStudentsCache($coordinator->id);
                }
            });

            return response()->json([
                'success' => true,
                'message' => 'Successfully enrolled!',
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Enrollment failed. Please try again.',
            ], 500);
        }
    }

    /**
     * Create student folder for document storage
     */
    private function createStudentFolder($studentName)
    {
        $folderName = $this->sanitizeFolderName($studentName);
        $basePath = "student_documents/{$folderName}";
        
        // Define category folders
        $categories = [
            'Internship_Documents',
            'Medical_Documents',
            'Notary_Documents',
            'Other_Documents'
        ];
        
        // Create main folder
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
     * Sanitize student name for use as folder name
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
        
        return $name;
    }
}
