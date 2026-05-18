<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\Application;
use App\Models\Announcement;
use App\Models\AdminActivityLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class AdminController extends Controller
{
    /**
     * Get Admin Dashboard Statistics
     */
    public function getDashboardStats()
    {
        try {
            $stats = [
                'coordinators' => [
                    'total' => User::where('role', 'coordinator')->count(),
                    'active' => User::where('role', 'coordinator')->where('is_active', true)->count(),
                    'by_department' => User::where('role', 'coordinator')
                        ->select('department', DB::raw('count(*) as count'))
                        ->groupBy('department')
                        ->pluck('count', 'department')
                        ->toArray()
                ],
                'htis' => [
                    'total' => Company::count(),
                    'active' => Company::where('is_active', true)->count(),
                    'by_industry' => Company::select('industry', DB::raw('count(*) as count'))
                        ->groupBy('industry')
                        ->pluck('count', 'industry')
                        ->toArray()
                ],
                'students' => [
                    'total' => User::whereIn('user_type', ['student', 'ojt', 'intern'])->count(),
                    'active' => User::whereIn('user_type', ['student', 'ojt', 'intern'])
                        ->where('is_active', true)->count(),
                    'ojt' => User::where('user_type', 'ojt')->count(),
                    'interns' => User::where('user_type', 'intern')->count(),
                    'online' => User::whereIn('user_type', ['student', 'ojt', 'intern'])
                        ->where('last_active_at', '>=', now()->subMinutes(15))
                        ->count()
                ],
                'applications' => [
                    'total' => Application::count(),
                    'pending' => Application::where('status', 'pending')->count(),
                    'approved' => Application::where('status', 'approved')->count(),
                    'declined' => Application::where('status', 'declined')->count()
                ],
                'announcements' => [
                    'total' => Announcement::count(),
                    'active' => Announcement::where('is_active', true)->count()
                ]
            ];

            return response()->json($stats);
        } catch (\Exception $e) {
            return response()->json(['error' => 'Failed to fetch statistics: ' . $e->getMessage()], 500);
        }
    }

    /**
     * Get all coordinators
     */
    public function getCoordinators(Request $request)
    {
        try {
            $query = User::where('role', 'coordinator');

            // Apply search filter
            if ($request->has('search')) {
                $search = $request->get('search');
                $query->where(function ($q) use ($search) {
                    $q->where('name', 'like', "%{$search}%")
                      ->orWhere('email', 'like', "%{$search}%")
                      ->orWhere('student_id', 'like', "%{$search}%")
                      ->orWhere('department', 'like', "%{$search}%");
                });
            }

            // Apply department filter
            if ($request->has('department') && $request->get('department')) {
                $query->where('department', $request->get('department'));
            }

            // Apply status filter
            if ($request->has('status')) {
                $isActive = $request->get('status') === 'active';
                $query->where('is_active', $isActive);
            }

            $coordinators = $query->orderBy('name')->get();

            return response()->json($coordinators);
        } catch (\Exception $e) {
            return response()->json(['error' => 'Failed to fetch coordinators: ' . $e->getMessage()], 500);
        }
    }

    /**
     * Create a new coordinator
     */
    public function createCoordinator(Request $request)
    {
        try {
            $validated = $request->validate([
                'name' => 'required|string|max:255',
                'email' => 'required|email|unique:users,email',
                'password' => 'required|string|min:8',
                'student_id' => 'required|string|unique:users,student_id',
                'department' => 'required|string|max:255',
                'phone' => 'nullable|string|max:20',
                'is_active' => 'boolean'
            ]);

            $validated['role'] = 'coordinator';
            $validated['user_type'] = 'student';
            $validated['password'] = Hash::make($validated['password']);
            $validated['is_active'] = $validated['is_active'] ?? true;

            $coordinator = User::create($validated);

            // Log activity
            $this->logActivity('create_coordinator', User::class, $coordinator->id, [
                'name' => $coordinator->name,
                'email' => $coordinator->email
            ]);

            return response()->json([
                'message' => 'Coordinator created successfully',
                'coordinator' => $coordinator
            ], 201);
        } catch (\Exception $e) {
            return response()->json(['error' => 'Failed to create coordinator: ' . $e->getMessage()], 500);
        }
    }

    /**
     * Update a coordinator
     */
    public function updateCoordinator(Request $request, $id)
    {
        try {
            $coordinator = User::where('role', 'coordinator')->findOrFail($id);

            $validated = $request->validate([
                'name' => 'string|max:255',
                'email' => 'email|unique:users,email,' . $id,
                'password' => 'nullable|string|min:8',
                'student_id' => 'string|unique:users,student_id,' . $id,
                'department' => 'string|max:255',
                'phone' => 'nullable|string|max:20',
                'is_active' => 'boolean'
            ]);

            if (isset($validated['password']) && $validated['password']) {
                $validated['password'] = Hash::make($validated['password']);
            } else {
                unset($validated['password']);
            }

            $coordinator->update($validated);

            // Log activity
            $this->logActivity('update_coordinator', User::class, $coordinator->id, [
                'name' => $coordinator->name,
                'changes' => $validated
            ]);

            return response()->json([
                'message' => 'Coordinator updated successfully',
                'coordinator' => $coordinator
            ]);
        } catch (\Exception $e) {
            return response()->json(['error' => 'Failed to update coordinator: ' . $e->getMessage()], 500);
        }
    }

    /**
     * Delete a coordinator
     */
    public function deleteCoordinator($id)
    {
        try {
            $coordinator = User::where('role', 'coordinator')->findOrFail($id);

            // Log activity before deletion
            $this->logActivity('delete_coordinator', User::class, $coordinator->id, [
                'name' => $coordinator->name,
                'email' => $coordinator->email
            ]);

            $coordinator->delete();

            return response()->json(['message' => 'Coordinator deleted successfully']);
        } catch (\Exception $e) {
            return response()->json(['error' => 'Failed to delete coordinator: ' . $e->getMessage()], 500);
        }
    }

    /**
     * Get all HTI companies
     */
    public function getCompanies(Request $request)
    {
        try {
            $query = Company::query();

            // Apply search filter
            if ($request->has('search')) {
                $search = $request->get('search');
                $query->where(function ($q) use ($search) {
                    $q->where('name', 'like', "%{$search}%")
                      ->orWhere('email', 'like', "%{$search}%")
                      ->orWhere('company_code', 'like', "%{$search}%")
                      ->orWhere('industry', 'like', "%{$search}%");
                });
            }

            // Apply industry filter
            if ($request->has('industry') && $request->get('industry')) {
                $query->where('industry', $request->get('industry'));
            }

            // Apply status filter
            if ($request->has('status')) {
                $isActive = $request->get('status') === 'active';
                $query->where('is_active', $isActive);
            }

            $companies = $query->orderBy('name')->get();

            return response()->json($companies);
        } catch (\Exception $e) {
            return response()->json(['error' => 'Failed to fetch companies: ' . $e->getMessage()], 500);
        }
    }

    /**
     * Create a new HTI company
     */
    public function createCompany(Request $request)
    {
        try {
            $validated = $request->validate([
                'name' => 'required|string|max:255',
                'email' => 'required|email|unique:companies,email',
                'password' => 'required|string|min:8',
                'company_code' => 'required|string|unique:companies,company_code',
                'industry' => 'required|string|max:255',
                'address' => 'nullable|string|max:500',
                'phone' => 'nullable|string|max:20',
                'description' => 'nullable|string',
                'is_active' => 'boolean'
            ]);

            $validated['password'] = Hash::make($validated['password']);
            $validated['is_active'] = $validated['is_active'] ?? true;

            $company = Company::create($validated);

            // Log activity
            $this->logActivity('create_company', Company::class, $company->id, [
                'name' => $company->name,
                'email' => $company->email
            ]);

            return response()->json([
                'message' => 'Company created successfully',
                'company' => $company
            ], 201);
        } catch (\Exception $e) {
            return response()->json(['error' => 'Failed to create company: ' . $e->getMessage()], 500);
        }
    }

    /**
     * Update an HTI company
     */
    public function updateCompany(Request $request, $id)
    {
        try {
            $company = Company::findOrFail($id);

            $validated = $request->validate([
                'name' => 'string|max:255',
                'email' => 'email|unique:companies,email,' . $id,
                'password' => 'nullable|string|min:8',
                'company_code' => 'string|unique:companies,company_code,' . $id,
                'industry' => 'string|max:255',
                'address' => 'nullable|string|max:500',
                'phone' => 'nullable|string|max:20',
                'description' => 'nullable|string',
                'is_active' => 'boolean'
            ]);

            if (isset($validated['password']) && $validated['password']) {
                $validated['password'] = Hash::make($validated['password']);
            } else {
                unset($validated['password']);
            }

            $company->update($validated);

            // Log activity
            $this->logActivity('update_company', Company::class, $company->id, [
                'name' => $company->name,
                'changes' => $validated
            ]);

            return response()->json([
                'message' => 'Company updated successfully',
                'company' => $company
            ]);
        } catch (\Exception $e) {
            return response()->json(['error' => 'Failed to update company: ' . $e->getMessage()], 500);
        }
    }

    /**
     * Delete an HTI company
     */
    public function deleteCompany($id)
    {
        try {
            $company = Company::findOrFail($id);

            // Log activity before deletion
            $this->logActivity('delete_company', Company::class, $company->id, [
                'name' => $company->name,
                'email' => $company->email
            ]);

            $company->delete();

            return response()->json(['message' => 'Company deleted successfully']);
        } catch (\Exception $e) {
            return response()->json(['error' => 'Failed to delete company: ' . $e->getMessage()], 500);
        }
    }

    /**
     * Get all students/OJT/Interns
     */
    public function getStudents(Request $request)
    {
        try {
            $query = User::whereIn('user_type', ['student', 'ojt', 'intern']);

            // Apply search filter
            if ($request->has('search')) {
                $search = $request->get('search');
                $query->where(function ($q) use ($search) {
                    $q->where('name', 'like', "%{$search}%")
                      ->orWhere('email', 'like', "%{$search}%")
                      ->orWhere('student_id', 'like', "%{$search}%")
                      ->orWhere('department', 'like', "%{$search}%")
                      ->orWhere('academic_year', 'like', "%{$search}%");
                });
            }

            // Apply user type filter
            if ($request->has('user_type') && $request->get('user_type')) {
                $query->where('user_type', $request->get('user_type'));
            }

            // Apply department filter
            if ($request->has('department') && $request->get('department')) {
                $query->where('department', $request->get('department'));
            }

            // Apply active status filter
            if ($request->has('status')) {
                $isActive = $request->get('status') === 'active';
                $query->where('is_active', $isActive);
            }

            // Apply verification status filter (default to approved for admin view)
            if ($request->has('verification_status')) {
                $verificationStatus = $request->get('verification_status');
                if ($verificationStatus === 'approved') {
                    $query->where('status', User::STATUS_APPROVED);
                } elseif ($verificationStatus === 'pending') {
                    $query->where('status', User::STATUS_PENDING_VERIFICATION);
                } elseif ($verificationStatus === 'rejected') {
                    $query->where('status', User::STATUS_REJECTED);
                }
            }

            $students = $query->orderBy('name')
                ->get()
                ->map(function($student) {
                    return [
                        'id' => $student->id,
                        'name' => $student->name,
                        'email' => $student->email,
                        'student_id' => $student->student_id,
                        'department' => $student->department,
                        'course' => $student->course,
                        'year_section' => $student->year_section,
                        'academic_year' => $student->academic_year,
                        'is_enrolled' => $student->is_enrolled,
                        'is_active' => $student->is_active,
                        'status' => $student->status,
                        'verification_notes' => $student->verification_notes,
                        'created_at' => $student->created_at,
                        'user_type' => $student->user_type,
                    ];
                });

            return response()->json($students);
        } catch (\Exception $e) {
            return response()->json(['error' => 'Failed to fetch students: ' . $e->getMessage()], 500);
        }
    }

    /**
     * Get system activity logs
     */
    public function getActivityLogs(Request $request)
    {
        try {
            $query = AdminActivityLog::with('admin')->orderBy('created_at', 'desc');

            // Apply filter by admin
            if ($request->has('admin_id')) {
                $query->where('admin_id', $request->get('admin_id'));
            }

            // Apply filter by action type
            if ($request->has('action')) {
                $query->where('action', $request->get('action'));
            }

            // Apply date range filter
            if ($request->has('from_date')) {
                $query->where('created_at', '>=', $request->get('from_date'));
            }
            if ($request->has('to_date')) {
                $query->where('created_at', '<=', $request->get('to_date'));
            }

            $logs = $query->limit(100)->get();

            return response()->json($logs);
        } catch (\Exception $e) {
            return response()->json(['error' => 'Failed to fetch activity logs: ' . $e->getMessage()], 500);
        }
    }

    /**
     * Log admin activity
     */
    private function logActivity($action, $entityType = null, $entityId = null, $details = null)
    {
        try {
            AdminActivityLog::create([
                'admin_id' => Auth::id() ?? 1,
                'action' => $action,
                'entity_type' => $entityType,
                'entity_id' => $entityId,
                'details' => json_encode($details),
                'ip_address' => request()->ip(),
                'user_agent' => request()->userAgent()
            ]);
        } catch (\Exception $e) {
            // Silently fail logging to not interrupt main operation
            \Log::error('Failed to log admin activity: ' . $e->getMessage());
        }
    }

    /**
     * Get credentials grouped by role
     */
    public function getCredentials(Request $request)
    {
        try {
            $role = $request->get('role');
            $status = $request->get('status'); // 'all', 'assigned', 'unassigned'

            $query = \App\Models\GeneratedCredential::query();

            if ($role && $role !== 'all') {
                $query->where('role', $role);
            }

            if ($status === 'assigned') {
                $query->where('is_assigned', true);
            } elseif ($status === 'unassigned') {
                $query->where('is_assigned', false);
            }

            $credentials = $query->orderBy('created_at', 'desc')
                ->get()
                ->groupBy('role')
                ->map(function ($items, $role) {
                    return [
                        'role' => $role,
                        'role_display' => $items->first()->role_display ?? ucfirst($role),
                        'total' => $items->count(),
                        'assigned' => $items->where('is_assigned', true)->count(),
                        'unassigned' => $items->where('is_assigned', false)->where('is_active', true)->count(),
                        'items' => $items
                    ];
                });

            return response()->json([
                'success' => true,
                'credentials' => $credentials
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch credentials',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Generate new credentials
     */
    public function generateCredentials(Request $request)
    {
        try {
            $request->validate([
                'role' => 'required|string|in:student,coordinator,hti,admin,attendance_officer',
                'count' => 'required|integer|min:1|max:100',
                'additional_info' => 'nullable|array'
            ]);

            $role = $request->get('role');
            $count = $request->get('count');
            $additionalInfo = $request->get('additional_info') ?: [];

            // Get the prefix for this role
            $prefix = match($role) {
                'student' => '11',
                'coordinator' => '33',
                'hti' => '22',
                'admin' => '99',
                'attendance_officer' => '55',
                default => '00',
            };

            $generated = [];
            $maxRetries = 3;
            
            // Use database transaction with locking to prevent duplicate IDs
            return DB::transaction(function () use ($role, $count, $prefix, $additionalInfo, &$generated) {
                // Lock the table to prevent concurrent ID generation
                $lastCredential = \App\Models\GeneratedCredential::where('role', $role)
                    ->where('credential_id', 'like', "$prefix-%")
                    ->lockForUpdate()
                    ->orderBy('credential_id', 'desc')
                    ->first();

                $nextNumber = 1;
                if ($lastCredential) {
                    $parts = explode('-', $lastCredential->credential_id);
                    if (count($parts) >= 2) {
                        $nextNumber = intval($parts[1]) + 1;
                    }
                }

                // Pre-check: verify none of the target IDs already exist
                $targetIds = [];
                for ($i = 0; $i < $count; $i++) {
                    $targetIds[] = sprintf("%s-%04d", $prefix, $nextNumber + $i);
                }

                $existingIds = \App\Models\GeneratedCredential::whereIn('credential_id', $targetIds)
                    ->pluck('credential_id')
                    ->toArray();

                if (!empty($existingIds)) {
                    throw new \Exception('Some credential IDs already exist: ' . implode(', ', $existingIds));
                }

                // Generate credentials with incrementing numbers
                for ($i = 0; $i < $count; $i++) {
                    $credentialId = sprintf("%s-%04d", $prefix, $nextNumber + $i);
                    $password = $credentialId; // Password same as credential_id

                    // Double-check ID doesn't exist (extra safety)
                    $exists = \App\Models\GeneratedCredential::where('credential_id', $credentialId)->exists();
                    if ($exists) {
                        throw new \Exception("Credential ID {$credentialId} already exists");
                    }

                    // Extract skills and address from additional_info for HTI role
                    $skills = null;
                    $address = null;
                    if ($role === 'hti' && is_array($additionalInfo)) {
                        $skills = $additionalInfo['skills'] ?? null;
                        $address = $additionalInfo['address'] ?? null;
                    }

                    $credential = \App\Models\GeneratedCredential::create([
                        'credential_id' => $credentialId,
                        'role' => $role,
                        'password' => Hash::make($password),
                        'additional_info' => is_array($additionalInfo) ? $additionalInfo : null,
                        'skills' => $skills,
                        'address' => $address,
                        'is_active' => true,
                        'is_assigned' => false,
                    ]);

                    $generated[] = [
                        'id' => $credential->id,
                        'credential_id' => $credentialId,
                        'password' => $password, // Return plain password for display
                        'role' => $role,
                    ];
                }

                // Log the activity
                $this->logActivity(
                    'generate_credentials',
                    'generated_credentials',
                    null,
                    ['role' => $role, 'count' => $count, 'ids' => array_column($generated, 'credential_id')]
                );

                return response()->json([
                    'success' => true,
                    'message' => "Generated {$count} credentials for {$role}",
                    'credentials' => $generated
                ]);
            });

        } catch (\Exception $e) {
            \Log::error('Failed to generate credentials: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to generate credentials: ' . $e->getMessage(),
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Assign credential to a user
     */
    public function assignCredential(Request $request, $id)
    {
        try {
            $request->validate([
                'user_id' => 'required|string',
                'user_name' => 'required|string',
                'user_email' => 'nullable|email'
            ]);

            $credential = \App\Models\GeneratedCredential::findOrFail($id);

            if ($credential->is_assigned) {
                return response()->json([
                    'success' => false,
                    'message' => 'This credential is already assigned'
                ], 400);
            }

            $userId = $request->get('user_id');
            $userName = $request->get('user_name');
            $userEmail = $request->get('user_email');

            // Update credential with skills if provided (for HTI)
            if ($credential->role === 'hti' && $request->filled('skills')) {
                $credential->update(['skills' => $request->get('skills')]);
            }

            // Create or update the actual user record based on role
            switch ($credential->role) {
                case 'student':
                    $this->createOrUpdateStudent($credential, $userId, $userName, $userEmail);
                    break;
                case 'coordinator':
                    $this->createOrUpdateCoordinator($credential, $userId, $userName, $userEmail);
                    break;
                case 'hti':
                    $skills = $request->get('skills') ?: $credential->skills;
                    $address = $request->get('address') ?: null;
                    \Log::info('Assigning HTI credential', [
                        'credential_id' => $credential->credential_id,
                        'user_id' => $userId,
                        'user_name' => $userName,
                        'skills' => $skills,
                        'address' => $address,
                    ]);
                    $this->createOrUpdateHTI($credential, $userId, $userName, $userEmail, $skills, $address);
                    break;
                case 'admin':
                    $this->createOrUpdateAdmin($credential, $userId, $userName, $userEmail);
                    break;
                case 'attendance_officer':
                    $this->createOrUpdateAttendanceOfficer($credential, $userId, $userName, $userEmail);
                    break;
            }

            $credential->update([
                'is_assigned' => true,
                'assigned_at' => now(),
                'assigned_to_user_id' => $userId,
                'assigned_by_admin_id' => Auth::id() ?? 1,
                'name' => $userName,
                'email' => $userEmail,
            ]);

            // Log the activity
            $this->logActivity(
                'assign_credential',
                'generated_credentials',
                $credential->id,
                ['credential_id' => $credential->credential_id, 'assigned_to' => $userId]
            );

            return response()->json([
                'success' => true,
                'message' => 'Credential assigned successfully. User can now log in.',
                'credential' => $credential
            ]);
        } catch (\Exception $e) {
            \Log::error('Failed to assign credential: ' . $e->getMessage(), [
                'credential_id' => $id,
                'trace' => $e->getTraceAsString()
            ]);
            return response()->json([
                'success' => false,
                'message' => 'Failed to assign credential: ' . $e->getMessage(),
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Create or update student user
     */
    private function createOrUpdateStudent($credential, $userId, $userName, $userEmail)
    {
        $user = User::where('student_id', $userId)->first();
        
        $userData = [
            'name' => $userName,
            'email' => $userEmail ?: $credential->credential_id . '@internlink.local',
            'password' => $credential->password, // Already hashed
            'role' => 'student',
            'user_type' => 'student',
            'student_id' => $userId,
            'is_active' => true,
            'verification_status' => 'verified',
            'verified_at' => now(),
            'department' => $credential->additional_info['department'] ?? null,
        ];

        if ($user) {
            $user->update($userData);
        } else {
            User::create($userData);
        }
    }

    /**
     * Create or update coordinator user
     */
    private function createOrUpdateCoordinator($credential, $userId, $userName, $userEmail)
    {
        $user = User::where('employee_id', $userId)->orWhere('email', $userEmail)->first();
        
        $userData = [
            'name' => $userName,
            'email' => $userEmail ?: $credential->credential_id . '@internlink.local',
            'password' => $credential->password,
            'role' => 'coordinator',
            'employee_id' => $userId,
            'is_active' => true,
            'verification_status' => 'verified',
            'verified_at' => now(),
            'department' => $credential->additional_info['department'] ?? null,
        ];

        if ($user) {
            $user->update($userData);
        } else {
            User::create($userData);
        }
    }

    /**
     * Create or update HTI company user
     */
    private function createOrUpdateHTI($credential, $userId, $userName, $userEmail, $skills = null, $address = null)
    {
        try {
            // For HTI, create a CompanyUser record
            $companyUser = \App\Models\CompanyUser::where('employee_id', $userId)->first();
            
            // Use provided skills or fallback to credential skills
            if (!$skills) {
                $skills = $credential->skills;
            }
            
            // Use provided address or fallback to additional_info
            if (!$address) {
                $additionalInfo = is_array($credential->additional_info) ? $credential->additional_info : [];
                $address = $additionalInfo['address'] ?? null;
            }
            
            $companyData = [
                'full_name' => $userName,
                'email' => $userEmail ?: $credential->credential_id . '@internlink.local',
                'password' => $credential->password,
                'employee_id' => $userId,
                'is_active' => true,
                'company_code' => $additionalInfo['company_code'] ?? null,
                'skills' => $skills,
                'address' => $address,
            ];

            if ($companyUser) {
                $companyUser->update($companyData);
                // Also update the associated company with skills and address
                if ($companyUser->company) {
                    $companyUser->company->update([
                        'skills' => $skills,
                        'address' => $address,
                    ]);
                }
            } else {
                // Try to find or create company
                $companyCode = $additionalInfo['company_code'] ?? '';
                $company = \App\Models\Company::where('company_code', $companyCode)->first();
                
                if (!$company) {
                    $newCompanyCode = !empty($companyCode) ? $companyCode : $credential->credential_id;
                    $company = \App\Models\Company::create([
                        'name' => $userName . ' Company',
                        'company_code' => $newCompanyCode,
                        'email' => $userEmail ?: $credential->credential_id . '@internlink.local',
                        'password' => $credential->password,
                        'industry' => $additionalInfo['industry'] ?? 'General',
                        'skills' => $skills,
                        'address' => $address,
                        'is_active' => true,
                    ]);
                } else {
                    // Update existing company with skills and address
                    $company->update([
                        'skills' => $skills,
                        'address' => $address,
                    ]);
                }
                
                $companyData['company_id'] = $company->id;
                \App\Models\CompanyUser::create($companyData);
            }
        } catch (\Exception $e) {
            \Log::error('Error in createOrUpdateHTI: ' . $e->getMessage());
            throw $e;
        }
    }

    /**
     * Create or update admin user
     */
    private function createOrUpdateAdmin($credential, $userId, $userName, $userEmail)
    {
        $user = User::where('employee_id', $userId)->orWhere('email', $userEmail)->first();
        
        $userData = [
            'name' => $userName,
            'email' => $userEmail ?: $credential->credential_id . '@internlink.local',
            'password' => $credential->password,
            'role' => 'admin',
            'employee_id' => $userId,
            'is_active' => true,
            'verification_status' => 'verified',
            'verified_at' => now(),
        ];

        if ($user) {
            $user->update($userData);
        } else {
            User::create($userData);
        }
    }

    /**
     * Create or update attendance officer
     */
    private function createOrUpdateAttendanceOfficer($credential, $userId, $userName, $userEmail)
    {
        $user = User::where('employee_id', $userId)->orWhere('email', $userEmail)->first();
        
        $userData = [
            'name' => $userName,
            'email' => $userEmail ?: $credential->credential_id . '@internlink.local',
            'password' => $credential->password,
            'role' => 'attendance_officer',
            'employee_id' => $userId,
            'is_active' => true,
            'verification_status' => 'verified',
            'verified_at' => now(),
        ];

        if ($user) {
            $user->update($userData);
        } else {
            User::create($userData);
        }
    }

    /**
     * Revoke credential assignment
     */
    public function revokeCredential($id)
    {
        try {
            $credential = \App\Models\GeneratedCredential::findOrFail($id);

            // Deactivate the user account based on role
            $this->deactivateUser($credential);

            $credential->update([
                'is_assigned' => false,
                'assigned_at' => null,
                'assigned_to_user_id' => null,
                'assigned_by_admin_id' => null,
            ]);

            // Log the activity
            $this->logActivity(
                'revoke_credential',
                'generated_credentials',
                $credential->id,
                ['credential_id' => $credential->credential_id]
            );

            return response()->json([
                'success' => true,
                'message' => 'Credential assignment revoked and user account deactivated'
            ]);
        } catch (\Exception $e) {
            \Log::error('Failed to revoke credential: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to revoke credential',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Deactivate user account when credential is revoked
     */
    private function deactivateUser($credential)
    {
        if (!$credential->assigned_to_user_id) {
            return;
        }

        switch ($credential->role) {
            case 'student':
                User::where('student_id', $credential->assigned_to_user_id)
                    ->update(['is_active' => false]);
                break;
            case 'coordinator':
            case 'admin':
            case 'attendance_officer':
                User::where('employee_id', $credential->assigned_to_user_id)
                    ->update(['is_active' => false]);
                break;
            case 'hti':
                \App\Models\CompanyUser::where('employee_id', $credential->assigned_to_user_id)
                    ->update(['is_active' => false]);
                break;
        }
    }

    /**
     * Delete credentials
     */
    public function deleteCredential($id)
    {
        try {
            $credential = \App\Models\GeneratedCredential::findOrFail($id);

            if ($credential->is_assigned) {
                return response()->json([
                    'success' => false,
                    'message' => 'Cannot delete assigned credential'
                ], 400);
            }

            $credentialId = $credential->credential_id;
            $credential->delete();

            // Log the activity
            $this->logActivity(
                'delete_credential',
                'generated_credentials',
                $id,
                ['credential_id' => $credentialId]
            );

            return response()->json([
                'success' => true,
                'message' => 'Credential deleted successfully'
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to delete credential',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get credential statistics
     */
    public function getCredentialStats()
    {
        try {
            $stats = [
                'total_by_role' => \App\Models\GeneratedCredential::select('role', DB::raw('count(*) as count'))
                    ->groupBy('role')
                    ->pluck('count', 'role')
                    ->toArray(),
                'assigned_by_role' => \App\Models\GeneratedCredential::where('is_assigned', true)
                    ->select('role', DB::raw('count(*) as count'))
                    ->groupBy('role')
                    ->pluck('count', 'role')
                    ->toArray(),
                'available_by_role' => \App\Models\GeneratedCredential::where('is_assigned', false)
                    ->where('is_active', true)
                    ->select('role', DB::raw('count(*) as count'))
                    ->groupBy('role')
                    ->pluck('count', 'role')
                    ->toArray(),
                'total_generated' => \App\Models\GeneratedCredential::count(),
                'total_assigned' => \App\Models\GeneratedCredential::where('is_assigned', true)->count(),
                'total_available' => \App\Models\GeneratedCredential::where('is_assigned', false)->where('is_active', true)->count(),
            ];

            return response()->json([
                'success' => true,
                'stats' => $stats
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch statistics',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get all students created through the signup page
     */
    public function getSignupStudents()
    {
        try {
            // Read from the signup credentials storage file
            $storagePath = storage_path('app/signup_credentials.json');
            $signupCredentials = [];

            if (file_exists($storagePath)) {
                $fileContents = file_get_contents($storagePath);
                $signupCredentials = json_decode($fileContents, true) ?? [];
            }

            // Also get the actual users from database that match these credentials
            $studentIds = array_column($signupCredentials, 'student_id');
            $dbStudents = User::whereIn('student_id', $studentIds)
                ->select('id', 'name', 'student_id', 'email', 'department', 'year_section', 'course', 'gender', 'is_enrolled', 'created_at')
                ->get()
                ->keyBy('student_id');

            // Merge signup data with database data
            $mergedData = [];
            foreach ($signupCredentials as $credential) {
                $dbStudent = $dbStudents->get($credential['student_id']);
                if ($dbStudent) {
                    $mergedData[] = array_merge($credential, [
                        'user_id' => $dbStudent->id,
                        'is_enrolled' => $dbStudent->is_enrolled,
                        'created_at' => $dbStudent->created_at,
                    ]);
                } else {
                    $mergedData[] = $credential;
                }
            }

            return response()->json($mergedData);
        } catch (\Exception $e) {
            return response()->json([
                'error' => 'Failed to fetch signup students: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Update student password
     */
    public function updateStudentPassword(Request $request, $id)
    {
        try {
            $validated = $request->validate([
                'password' => 'required|string|min:6'
            ]);

            $student = User::findOrFail($id);

            // Verify the user is a student
            if (!in_array($student->role, ['student']) && !in_array($student->user_type, ['student', 'ojt', 'intern'])) {
                return response()->json([
                    'success' => false,
                    'message' => 'User is not a student'
                ], 400);
            }

            // Update password
            $student->password = Hash::make($validated['password']);
            $student->save();

            // Log the activity
            $this->logActivity(
                'update_student_password',
                'users',
                $id,
                ['student_id' => $student->student_id, 'name' => $student->name]
            );

            return response()->json([
                'success' => true,
                'message' => 'Password updated successfully'
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to update password',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get all HTI signup credentials pending verification
     */
    public function getHTISignups()
    {
        try {
            $accounts = \Database\Seeders\VerifiedCompanyAccounts::getAllAccounts();
            
            // Enrich with database status if company exists
            foreach ($accounts as &$account) {
                $companyExists = \App\Models\Company::where('company_code', $account['company_code'] ?? '')->exists();
                $account['company_exists'] = $companyExists;
            }
            
            $stats = \Database\Seeders\VerifiedCompanyAccounts::getStats();
            
            return response()->json([
                'success' => true,
                'signups' => $accounts,
                'stats' => $stats
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch HTI signups',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get HTI signup statistics
     */
    public function getHTISignupStats()
    {
        try {
            $stats = \Database\Seeders\VerifiedCompanyAccounts::getStats();
            
            return response()->json([
                'success' => true,
                'stats' => $stats
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch statistics',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Verify an HTI signup
     */
    public function verifyHTISignup(Request $request, $id)
    {
        try {
            $adminId = Auth::id() ?? 1;
            
            // Get the account data first
            $account = \Database\Seeders\VerifiedCompanyAccounts::getAccountById($id);
            
            if (!$account) {
                return response()->json([
                    'success' => false,
                    'message' => 'Account not found'
                ], 404);
            }
            
            // Update the account status
            $updated = \Database\Seeders\VerifiedCompanyAccounts::updateVerificationStatus(
                $id,
                'verified',
                $adminId
            );
            
            if (!$updated) {
                return response()->json([
                    'success' => false,
                    'message' => 'Failed to verify signup'
                ], 500);
            }
            
            // Create the Company and CompanyUser records
            $company = \App\Models\Company::where('company_code', $account['company_code'])->first();
            
            if (!$company) {
                // Create the Company
                $company = \App\Models\Company::create([
                    'name' => $account['company_name'],
                    'company_code' => $account['company_code'],
                    'email' => $account['email'],
                    'password' => Hash::make($account['password_plain'] ?? $account['company_code']),
                    'contact_person' => $account['contact_person'] ?? null,
                    'contact_position' => $account['contact_position'] ?? null,
                    'contact_phone' => $account['contact_phone'] ?? null,
                    'contact_email' => $account['email'],
                    'industry' => $account['industry'] ?? 'General',
                    'address' => $account['address'] ?? null,
                    'description' => $account['description'] ?? null,
                    'total_slots' => $account['total_slots'] ?? 5,
                    'filled_slots' => 0,
                    'available_slots' => $account['total_slots'] ?? 5,
                    'is_active' => true,
                    'is_verified' => true,
                    'email_verified_at' => now(),
                ]);
                
                // Create the primary CompanyUser (admin role for the company)
                \App\Models\CompanyUser::create([
                    'company_id' => $company->id,
                    'username' => $account['company_code'],
                    'email' => $account['email'],
                    'password' => Hash::make($account['password_plain'] ?? $account['company_code']),
                    'first_name' => explode(' ', $account['contact_person'] ?? 'Admin')[0],
                    'last_name' => explode(' ', $account['contact_person'] ?? 'User')[1] ?? '',
                    'position' => $account['contact_position'] ?? 'Administrator',
                    'department' => 'Management',
                    'phone' => $account['contact_phone'] ?? null,
                    'role' => 'admin',
                    'is_active' => true,
                    'can_review_applications' => true,
                    'can_hire' => true,
                    'email_verified_at' => now(),
                ]);
            }
            
            // Log the activity
            $this->logActivity(
                'verify_hti_signup',
                'hti_signups',
                $id,
                ['company_name' => $account['company_name'], 'company_code' => $account['company_code']]
            );
            
            return response()->json([
                'success' => true,
                'message' => 'HTI signup verified successfully. Company account created.',
                'company_id' => $company->id
            ]);
        } catch (\Exception $e) {
            \Log::error('Failed to verify HTI signup: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to verify signup',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Update an HTI signup account
     */
    public function updateHTISignup(Request $request, $id)
    {
        try {
            $validated = $request->validate([
                'company_name' => 'required|string|min:3|max:255',
                'company_code' => 'required|string|min:5|max:50',
                'email' => 'required|email|max:255',
                'industry' => 'required|string|max:255',
                'address' => 'required|string|min:10|max:500',
                'contact_person' => 'required|string|min:3|max:255',
                'contact_position' => 'required|string|min:3|max:100',
                'contact_phone' => 'required|string|min:10|max:20',
                'total_slots' => 'required|integer|min:1|max:100',
                'description' => 'nullable|string|max:1000',
            ]);
            
            // Get the existing account
            $existingAccount = \Database\Seeders\VerifiedCompanyAccounts::getAccountById($id);
            
            if (!$existingAccount) {
                return response()->json([
                    'success' => false,
                    'message' => 'Account not found'
                ], 404);
            }
            
            // Check if company code changed and if new code already exists (excluding current account)
            if ($validated['company_code'] !== $existingAccount['company_code']) {
                if (\Database\Seeders\VerifiedCompanyAccounts::companyCodeExists($validated['company_code']) ||
                    \App\Models\Company::where('company_code', $validated['company_code'])->exists()) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Company code already exists'
                    ], 422);
                }
            }
            
            // Check if email changed and if new email already exists (excluding current account)
            if ($validated['email'] !== $existingAccount['email']) {
                if (\Database\Seeders\VerifiedCompanyAccounts::emailExists($validated['email']) ||
                    \App\Models\Company::where('email', $validated['email'])->exists()) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Email already exists'
                    ], 422);
                }
            }
            
            // Update the account
            $updated = \Database\Seeders\VerifiedCompanyAccounts::updateAccount($id, $validated);
            
            if (!$updated) {
                return response()->json([
                    'success' => false,
                    'message' => 'Failed to update account'
                ], 500);
            }
            
            // If account is already verified, also update the Company record in database
            if ($existingAccount['verification_status'] === 'verified') {
                $company = \App\Models\Company::where('company_code', $existingAccount['company_code'])->first();
                if ($company) {
                    $company->update([
                        'name' => $validated['company_name'],
                        'company_code' => $validated['company_code'],
                        'email' => $validated['email'],
                        'industry' => $validated['industry'],
                        'address' => $validated['address'],
                        'contact_person' => $validated['contact_person'],
                        'contact_position' => $validated['contact_position'],
                        'contact_phone' => $validated['contact_phone'],
                        'total_slots' => $validated['total_slots'],
                        'available_slots' => $validated['total_slots'] - $company->filled_slots,
                        'description' => $validated['description'] ?? null,
                    ]);
                    
                    // Update associated CompanyUser
                    $companyUser = \App\Models\CompanyUser::where('company_id', $company->id)->first();
                    if ($companyUser) {
                        $companyUser->update([
                            'email' => $validated['email'],
                            'username' => $validated['company_code'],
                            'first_name' => explode(' ', $validated['contact_person'])[0],
                            'last_name' => explode(' ', $validated['contact_person'])[1] ?? '',
                            'position' => $validated['contact_position'],
                            'phone' => $validated['contact_phone'],
                        ]);
                    }
                }
            }
            
            // Log the activity
            $this->logActivity(
                'update_hti_signup',
                'hti_signups',
                $id,
                [
                    'company_name' => $validated['company_name'],
                    'company_code' => $validated['company_code']
                ]
            );
            
            return response()->json([
                'success' => true,
                'message' => 'Account updated successfully'
            ]);
        } catch (\Exception $e) {
            \Log::error('Failed to update HTI signup: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to update account',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Reject an HTI signup
     */
    public function rejectHTISignup(Request $request, $id)
    {
        try {
            $validated = $request->validate([
                'reason' => 'nullable|string|max:500'
            ]);
            
            $adminId = Auth::id() ?? 1;
            $reason = $validated['reason'] ?? 'Application did not meet requirements';
            
            // Get the account data first
            $account = \Database\Seeders\VerifiedCompanyAccounts::getAccountById($id);
            
            if (!$account) {
                return response()->json([
                    'success' => false,
                    'message' => 'Account not found'
                ], 404);
            }
            
            // Update the account status
            $updated = \Database\Seeders\VerifiedCompanyAccounts::updateVerificationStatus(
                $id,
                'rejected',
                $adminId,
                $reason
            );
            
            if (!$updated) {
                return response()->json([
                    'success' => false,
                    'message' => 'Failed to reject signup'
                ], 500);
            }
            
            // Log the activity
            $this->logActivity(
                'reject_hti_signup',
                'hti_signups',
                $id,
                [
                    'company_name' => $account['company_name'] ?? 'Unknown',
                    'company_code' => $account['company_code'] ?? 'Unknown',
                    'reason' => $reason
                ]
            );
            
            return response()->json([
                'success' => true,
                'message' => 'HTI signup rejected successfully'
            ]);
        } catch (\Exception $e) {
            \Log::error('Failed to reject HTI signup: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to reject signup',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Delete an HTI signup
     */
    public function deleteHTISignup($id)
    {
        try {
            // Get account for logging
            $account = \Database\Seeders\VerifiedCompanyAccounts::getAccountById($id);
            
            // Delete the account
            $deleted = \Database\Seeders\VerifiedCompanyAccounts::deleteAccount($id);
            
            if (!$deleted) {
                return response()->json([
                    'success' => false,
                    'message' => 'Account not found or could not be deleted'
                ], 404);
            }
            
            // Log the activity
            if ($account) {
                $this->logActivity(
                    'delete_hti_signup',
                    'hti_signups',
                    $id,
                    [
                        'company_name' => $account['company_name'] ?? 'Unknown',
                        'company_code' => $account['company_code'] ?? 'Unknown'
                    ]
                );
            }
            
            return response()->json([
                'success' => true,
                'message' => 'HTI signup deleted successfully'
            ]);
        } catch (\Exception $e) {
            \Log::error('Failed to delete HTI signup: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to delete signup',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get all password reset requests
     */
    public function getPasswordResetRequests()
    {
        try {
            $requests = \Database\Seeders\PasswordResetRequests::getAllRequests();
            $stats = \Database\Seeders\PasswordResetRequests::getStats();
            
            return response()->json([
                'success' => true,
                'requests' => $requests,
                'stats' => $stats
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch password reset requests',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Verify a password reset request
     */
    public function verifyPasswordResetRequest($id)
    {
        try {
            $adminId = Auth::id() ?? 1;
            
            // Get the request
            $request = \Database\Seeders\PasswordResetRequests::getRequestById($id);
            
            if (!$request) {
                return response()->json([
                    'success' => false,
                    'message' => 'Request not found'
                ], 404);
            }
            
            if ($request['status'] !== 'pending') {
                return response()->json([
                    'success' => false,
                    'message' => 'Request is not pending'
                ], 400);
            }
            
            // Update status to verified
            $updated = \Database\Seeders\PasswordResetRequests::updateStatus($id, 'verified', $adminId);
            
            if (!$updated) {
                return response()->json([
                    'success' => false,
                    'message' => 'Failed to verify request'
                ], 500);
            }
            
            // Get updated request with token
            $updatedRequest = \Database\Seeders\PasswordResetRequests::getRequestById($id);
            
            // Generate reset link
            $resetLink = url('/reset-password?token=' . $updatedRequest['reset_token']);
            
            // Log the activity
            $this->logActivity(
                'verify_password_reset',
                'password_reset_requests',
                $id,
                [
                    'email' => $request['email'],
                    'role' => $request['role']
                ]
            );
            
            return response()->json([
                'success' => true,
                'message' => 'Password reset request verified successfully',
                'reset_link' => $resetLink,
                'reset_token' => $updatedRequest['reset_token']
            ]);
        } catch (\Exception $e) {
            \Log::error('Failed to verify password reset request: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to verify request',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Reject a password reset request
     */
    public function rejectPasswordResetRequest(Request $request, $id)
    {
        try {
            $validated = $request->validate([
                'reason' => 'nullable|string|max:500'
            ]);
            
            $adminId = Auth::id() ?? 1;
            $reason = $validated['reason'] ?? 'Request denied';
            
            // Get the request
            $resetRequest = \Database\Seeders\PasswordResetRequests::getRequestById($id);
            
            if (!$resetRequest) {
                return response()->json([
                    'success' => false,
                    'message' => 'Request not found'
                ], 404);
            }
            
            // Update status to rejected
            $updated = \Database\Seeders\PasswordResetRequests::updateStatus($id, 'rejected', $adminId, $reason);
            
            if (!$updated) {
                return response()->json([
                    'success' => false,
                    'message' => 'Failed to reject request'
                ], 500);
            }
            
            // Log the activity
            $this->logActivity(
                'reject_password_reset',
                'password_reset_requests',
                $id,
                [
                    'email' => $resetRequest['email'],
                    'role' => $resetRequest['role'],
                    'reason' => $reason
                ]
            );
            
            return response()->json([
                'success' => true,
                'message' => 'Password reset request rejected successfully'
            ]);
        } catch (\Exception $e) {
            \Log::error('Failed to reject password reset request: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to reject request',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Delete a password reset request
     */
    public function deletePasswordResetRequest($id)
    {
        try {
            // Get request for logging
            $request = \Database\Seeders\PasswordResetRequests::getRequestById($id);
            
            // Delete the request
            $deleted = \Database\Seeders\PasswordResetRequests::deleteRequest($id);
            
            if (!$deleted) {
                return response()->json([
                    'success' => false,
                    'message' => 'Request not found or could not be deleted'
                ], 404);
            }
            
            // Log the activity
            if ($request) {
                $this->logActivity(
                    'delete_password_reset_request',
                    'password_reset_requests',
                    $id,
                    [
                        'email' => $request['email'],
                        'role' => $request['role']
                    ]
                );
            }
            
            return response()->json([
                'success' => true,
                'message' => 'Password reset request deleted successfully'
            ]);
        } catch (\Exception $e) {
            \Log::error('Failed to delete password reset request: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to delete request',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get all verified HTI companies with their plaintext passwords
     * For admin use only - allows viewing credentials of verified companies
     */
    public function getVerifiedCompaniesWithPasswords()
    {
        try {
            // Get verified accounts from storage
            $verifiedAccounts = \Database\Seeders\VerifiedCompanyAccounts::getAccountsByStatus('verified');
            
            // Get companies from database with their user info
            $companies = [];
            foreach ($verifiedAccounts as $account) {
                $company = \App\Models\Company::where('company_code', $account['company_code'] ?? '')->first();
                $companyUser = null;
                if ($company) {
                    $companyUser = \App\Models\CompanyUser::where('company_id', $company->id)
                        ->where('role', 'admin')
                        ->first();
                }
                
                $companies[] = [
                    'id' => $account['id'] ?? null,
                    'company_id' => $company?->id,
                    'company_name' => $account['company_name'] ?? 'N/A',
                    'company_code' => $account['company_code'] ?? 'N/A',
                    'email' => $account['email'] ?? 'N/A',
                    'password_plain' => $account['password_plain'] ?? 'N/A',
                    'contact_person' => $account['contact_person'] ?? 'N/A',
                    'contact_position' => $account['contact_position'] ?? 'N/A',
                    'contact_phone' => $account['contact_phone'] ?? 'N/A',
                    'industry' => $account['industry'] ?? 'N/A',
                    'address' => $account['address'] ?? 'N/A',
                    'total_slots' => $account['total_slots'] ?? 0,
                    'verified_at' => $account['verified_at'] ?? null,
                    'verified_by' => $account['verified_by'] ?? null,
                    'is_active' => $company?->is_active ?? false,
                    'database_exists' => $company !== null,
                ];
            }
            
            // Log this sensitive access
            $this->logActivity(
                'view_company_passwords',
                'hti_companies',
                0,
                [
                    'accessed_by' => Auth::id() ?? 'unknown',
                    'count' => count($companies),
                    'ip' => request()->ip()
                ]
            );
            
            return response()->json([
                'success' => true,
                'companies' => $companies,
                'total_count' => count($companies),
                'warning' => 'This is sensitive information. Handle with care.'
            ]);
        } catch (\Exception $e) {
            \Log::error('Failed to fetch verified company passwords: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch company passwords',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get all coordinator signup credentials pending verification
     */
    public function getCoordinatorSignups()
    {
        try {
            $credentials = \Database\Seeders\CoordinatorSignUpCreds::getCredentials();
            
            // Enrich with database existence check
            foreach ($credentials as &$credential) {
                $credential['database_exists'] = User::where('employee_id', $credential['employee_id'] ?? '')->exists();
            }
            
            return response()->json([
                'success' => true,
                'signups' => $credentials,
                'stats' => \Database\Seeders\CoordinatorSignUpCreds::getStats()
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch coordinator signups',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get coordinator signup statistics
     */
    public function getCoordinatorSignupStats()
    {
        try {
            $stats = \Database\Seeders\CoordinatorSignUpCreds::getStats();
            
            return response()->json([
                'success' => true,
                'stats' => $stats
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch coordinator signup stats',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Verify a coordinator signup
     */
    public function verifyCoordinatorSignup(Request $request, $id)
    {
        try {
            $adminId = Auth::id() ?? 1;
            
            // Get the credential data
            $credential = \Database\Seeders\CoordinatorSignUpCreds::getCredentialById($id);
            
            if (!$credential) {
                return response()->json([
                    'success' => false,
                    'message' => 'Signup not found'
                ], 404);
            }
            
            // Check if already verified or rejected
            $currentStatus = $credential['verification_status'] ?? 'pending';
            if ($currentStatus === 'verified') {
                return response()->json([
                    'success' => false,
                    'message' => 'This signup is already verified'
                ], 400);
            }
            if ($currentStatus === 'rejected') {
                return response()->json([
                    'success' => false,
                    'message' => 'This signup has been rejected and cannot be verified'
                ], 400);
            }
            
            // Check if coordinator already exists
            if (User::where('employee_id', $credential['employee_id'])->exists()) {
                return response()->json([
                    'success' => false,
                    'message' => 'A coordinator with this Employee ID already exists in the database'
                ], 400);
            }
            
            // Update the verification status in storage
            $updated = \Database\Seeders\CoordinatorSignUpCreds::updateVerificationStatus($id, 'verified', $adminId);
            
            if (!$updated) {
                return response()->json([
                    'success' => false,
                    'message' => 'Failed to verify signup'
                ], 500);
            }
            
            // Create the User
            $user = User::create([
                'name' => $credential['name'],
                'email' => $credential['email'],
                'password' => Hash::make($credential['password_plain'] ?? $credential['employee_id']),
                'role' => 'coordinator',
                'user_type' => 'coordinator',
                'employee_id' => $credential['employee_id'],
                'department' => $credential['department'],
                'phone' => $credential['phone'] ?? null,
                'is_active' => true,
                'verification_status' => 'verified',
                'verified_at' => now(),
                'is_enrolled' => true,
                'enrolled_at' => now(),
            ]);
            
            // Create the Coordinator record
            \App\Models\Coordinator::create([
                'user_id' => $user->id,
                'name' => $credential['name'],
                'email' => $credential['email'],
                'employee_id' => $credential['employee_id'],
                'department' => $credential['department'],
                'phone' => $credential['phone'] ?? null,
                'is_active' => true,
            ]);
            
            // Create the GeneratedCredential record
            GeneratedCredential::create([
                'credential_id' => $credential['employee_id'],
                'role' => 'coordinator',
                'password' => Hash::make($credential['password_plain'] ?? $credential['employee_id']),
                'name' => $credential['name'],
                'email' => $credential['email'],
                'department' => $credential['department'],
                'additional_info' => [
                    'department' => $credential['department'],
                    'employee_id' => $credential['employee_id'],
                    'phone' => $credential['phone'] ?? null,
                ],
                'is_active' => true,
                'is_assigned' => true,
                'assigned_at' => now(),
                'assigned_to_user_id' => $credential['employee_id'],
                'assigned_by_admin_id' => $adminId,
            ]);
            
            // Log the activity
            $this->logActivity(
                'verify_coordinator_signup',
                'coordinator_signups',
                $id,
                [
                    'name' => $credential['name'],
                    'employee_id' => $credential['employee_id'],
                    'department' => $credential['department']
                ]
            );
            
            return response()->json([
                'success' => true,
                'message' => 'Coordinator signup verified successfully. Account created.',
                'user_id' => $user->id
            ]);
        } catch (\Exception $e) {
            \Log::error('Failed to verify coordinator signup: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to verify signup',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Reject a coordinator signup
     */
    public function rejectCoordinatorSignup(Request $request, $id)
    {
        try {
            $validated = $request->validate([
                'reason' => 'nullable|string|max:500'
            ]);
            
            $adminId = Auth::id() ?? 1;
            $reason = $validated['reason'] ?? 'Application did not meet requirements';
            
            // Get the credential data first
            $credential = \Database\Seeders\CoordinatorSignUpCreds::getCredentialById($id);
            
            if (!$credential) {
                return response()->json([
                    'success' => false,
                    'message' => 'Signup not found'
                ], 404);
            }
            
            // Update the credential status
            $updated = \Database\Seeders\CoordinatorSignUpCreds::updateVerificationStatus(
                $id,
                'rejected',
                $adminId,
                $reason
            );
            
            if (!$updated) {
                return response()->json([
                    'success' => false,
                    'message' => 'Failed to reject signup'
                ], 500);
            }
            
            // Log the activity
            $this->logActivity(
                'reject_coordinator_signup',
                'coordinator_signups',
                $id,
                [
                    'name' => $credential['name'] ?? 'Unknown',
                    'employee_id' => $credential['employee_id'] ?? 'Unknown',
                    'reason' => $reason
                ]
            );
            
            return response()->json([
                'success' => true,
                'message' => 'Coordinator signup rejected successfully'
            ]);
        } catch (\Exception $e) {
            \Log::error('Failed to reject coordinator signup: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to reject signup',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Delete a coordinator signup
     */
    public function deleteCoordinatorSignup($id)
    {
        try {
            // Get credential for logging
            $credential = \Database\Seeders\CoordinatorSignUpCreds::getCredentialById($id);
            
            // Get existing credentials
            $credentials = \Database\Seeders\CoordinatorSignUpCreds::getCredentials();
            
            // Filter out the credential to delete
            $updatedCredentials = array_filter($credentials, function($cred) use ($id) {
                return ($cred['id'] ?? '') !== $id;
            });
            
            // Re-index array
            $updatedCredentials = array_values($updatedCredentials);
            
            // Save updated credentials
            $storagePath = storage_path('app/coordinator_signup_credentials.json');
            $saved = file_put_contents($storagePath, json_encode($updatedCredentials, JSON_PRETTY_PRINT)) !== false;
            
            if (!$saved) {
                return response()->json([
                    'success' => false,
                    'message' => 'Failed to delete signup'
                ], 500);
            }
            
            // Log the activity
            $this->logActivity(
                'delete_coordinator_signup',
                'coordinator_signups',
                $id,
                [
                    'name' => $credential['name'] ?? 'Unknown',
                    'employee_id' => $credential['employee_id'] ?? 'Unknown'
                ]
            );
            
            return response()->json([
                'success' => true,
                'message' => 'Coordinator signup deleted successfully'
            ]);
        } catch (\Exception $e) {
            \Log::error('Failed to delete coordinator signup: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to delete signup',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get all verified coordinators with their plaintext passwords
     * For admin use only - allows viewing credentials of verified coordinators
     */
    public function getVerifiedCoordinatorsWithPasswords()
    {
        try {
            // Get verified credentials from storage
            $verifiedCredentials = \Database\Seeders\CoordinatorSignUpCreds::getVerifiedCredentials();
            
            // Get coordinators from database with their user info
            $coordinators = [];
            foreach ($verifiedCredentials as $credential) {
                $user = User::where('employee_id', $credential['employee_id'] ?? '')->first();
                $coordinator = null;
                if ($user) {
                    $coordinator = \App\Models\Coordinator::where('user_id', $user->id)->first();
                }
                
                $coordinators[] = [
                    'id' => $credential['id'] ?? null,
                    'user_id' => $user?->id,
                    'name' => $credential['name'] ?? 'N/A',
                    'employee_id' => $credential['employee_id'] ?? 'N/A',
                    'email' => $credential['email'] ?? 'N/A',
                    'password_plain' => $credential['password_plain'] ?? 'N/A',
                    'department' => $credential['department'] ?? 'N/A',
                    'phone' => $credential['phone'] ?? 'N/A',
                    'verified_at' => $credential['verified_at'] ?? null,
                    'verified_by' => $credential['verified_by'] ?? null,
                    'is_active' => $user?->is_active ?? false,
                    'database_exists' => $user !== null,
                ];
            }
            
            // Log this sensitive access
            $this->logActivity(
                'view_coordinator_passwords',
                'coordinator_accounts',
                0,
                [
                    'accessed_by' => Auth::id() ?? 'unknown',
                    'count' => count($coordinators),
                    'ip' => request()->ip()
                ]
            );
            
            return response()->json([
                'success' => true,
                'coordinators' => $coordinators,
                'total_count' => count($coordinators),
                'warning' => 'This is sensitive information. Handle with care.'
            ]);
        } catch (\Exception $e) {
            \Log::error('Failed to fetch verified coordinator passwords: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch coordinator passwords',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Register RFID for a student (Admin only)
     */
    public function registerStudentRfid(Request $request, $id)
    {
        try {
            // Verify admin authentication
            $adminId = session('admin_id');
            if (!$adminId) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized - Admin access required'
                ], 401);
            }

            $validated = $request->validate([
                'rfid_tag' => 'required|string|max:50|unique:users,rfid_tag',
            ]);

            $student = User::where('id', $id)
                ->whereIn('user_type', ['student', 'ojt', 'intern'])
                ->first();

            if (!$student) {
                return response()->json([
                    'success' => false,
                    'message' => 'Student not found'
                ], 404);
            }

            // Update student RFID
            $student->rfid_tag = $validated['rfid_tag'];
            $student->rfid_registered = true;
            $student->rfid_registered_at = now();
            $student->save();

            // Log the activity
            $this->logActivity(
                'register_student_rfid',
                'student',
                $student->id,
                [
                    'student_id' => $student->student_id,
                    'student_name' => $student->name,
                    'rfid_tag' => $validated['rfid_tag'],
                    'admin_id' => $adminId
                ]
            );

            return response()->json([
                'success' => true,
                'message' => 'RFID registered successfully',
                'data' => [
                    'student_id' => $student->id,
                    'student_name' => $student->name,
                    'rfid_tag' => $student->rfid_tag,
                    'rfid_registered_at' => $student->rfid_registered_at->format('F d, Y g:i A'),
                ],
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Validation error',
                'errors' => $e->errors()
            ], 422);
        } catch (\Exception $e) {
            \Log::error('RFID Registration Error: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to register RFID',
                'error' => $e->getMessage(),
            ], 500);
        }
    }
}
