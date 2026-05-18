<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use App\Models\User;
use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\GeneratedCredential;

class UnifiedLoginController extends Controller
{
    /**
     * Show the unified login form
     * Includes cache headers to prevent browser back button issues
     */
    public function showLoginForm()
    {
        // Get remembered username from cookie
        $rememberedUsername = request()->cookie('remembered_username', '');
        
        // Add cache headers to prevent browser from caching login page
        // This ensures authenticated users are redirected when clicking back
        return response()
            ->view('auth.unified-login', compact('rememberedUsername'))
            ->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0, post-check=0, pre-check=0')
            ->header('Pragma', 'no-cache')
            ->header('Expires', 'Sun, 01 Jan 2014 00:00:00 GMT');
    }

    /**
     * Handle unified login request
     * Authenticates users across all roles and redirects based on role
     */
    public function login(Request $request)
    {
        // Validate input
        $credentials = $request->validate([
            'username' => ['required', 'string', 'max:255'],
            'password' => ['required', 'string', 'min:1'],
        ], [
            'username.required' => 'Please enter your email, ID, or username.',
            'password.required' => 'Please enter your password.',
        ]);

        $usernameInput = $credentials['username'];
        $password = $credentials['password'];

        // Try authentication in order of likelihood
        // 1. Try User model (students, coordinators, admins, attendance_officers)
        $user = $this->authenticateUser($usernameInput, $password);
        if ($user) {
            return $this->handleUserLogin($request, $user);
        }

        // 2. Try Company model (HTI companies)
        $company = $this->authenticateCompany($usernameInput, $password);
        if ($company) {
            return $this->handleCompanyLogin($request, $company);
        }

        // 3. Try CompanyUser model (HTI company staff)
        $companyUser = $this->authenticateCompanyUser($usernameInput, $password);
        if ($companyUser) {
            return $this->handleCompanyUserLogin($request, $companyUser);
        }

        // 4. Try GeneratedCredential model (coordinators with generated credentials)
        $generatedCredential = $this->authenticateGeneratedCredential($usernameInput, $password);
        if ($generatedCredential) {
            return $this->handleGeneratedCredentialLogin($request, $generatedCredential);
        }

        // Authentication failed - return generic error (security best practice)
        return back()
            ->withInput($request->only('username'))
            ->withErrors(['credentials' => 'Invalid credentials. Please check your username and password.']);
    }

    /**
     * Authenticate against User model
     */
    private function authenticateUser(string $username, string $password): ?User
    {
        // Try email, student_id, employee_id, or ojt_intern_id
        $user = User::where('email', $username)
            ->orWhere('student_id', $username)
            ->orWhere('employee_id', strtoupper($username))
            ->orWhere('ojt_intern_id', $username)
            ->first();

        if ($user && Hash::check($password, $user->password)) {
            return $user;
        }

        return null;
    }

    /**
     * Authenticate against Company model (HTI)
     */
    private function authenticateCompany(string $username, string $password): ?Company
    {
        // Try company_code (uppercase) or email
        $company = Company::where('company_code', strtoupper($username))
            ->orWhere('email', $username)
            ->where('is_active', true)
            ->first();

        if ($company && Hash::check($password, $company->password)) {
            return $company;
        }

        return null;
    }

    /**
     * Authenticate against CompanyUser model
     */
    private function authenticateCompanyUser(string $username, string $password): ?CompanyUser
    {
        $companyUser = CompanyUser::where('username', strtoupper($username))
            ->orWhere('email', $username)
            ->where('is_active', true)
            ->first();

        if ($companyUser && Hash::check($password, $companyUser->password)) {
            return $companyUser;
        }

        return null;
    }

    /**
     * Authenticate against GeneratedCredential model
     */
    private function authenticateGeneratedCredential(string $username, string $password): ?GeneratedCredential
    {
        $credential = GeneratedCredential::where('credential_id', strtoupper($username))
            ->where('is_active', true)
            ->first();

        if ($credential && Hash::check($password, $credential->password)) {
            return $credential;
        }

        return null;
    }

    /**
     * Handle User model login (student, coordinator, admin, attendance_officer)
     */
    private function handleUserLogin(Request $request, User $user)
    {
        $role = $user->role;

        // Validate role is allowed
        $allowedRoles = ['student', 'coordinator', 'admin', 'attendance_officer', 'hti'];
        if (!in_array($role, $allowedRoles)) {
            return back()->withErrors(['credentials' => 'This account type cannot access the system.']);
        }

        // Block admin logins from unified login page - redirect to dedicated admin login
        if ($role === 'admin') {
            // Check if this request came from the admin login route
            if (!$request->is('admin/login') && !$request->routeIs('admin.login.process')) {
                return redirect()->route('admin.login')
                    ->with('error', 'Admin accounts must use the dedicated Admin Login page.')
                    ->withInput(['username' => $request->input('username')]);
            }
        }

        // Check if student account is pending approval (not yet activated by coordinator)
        // This check must come BEFORE the enrollment check
        if ($role === 'student' && !$user->is_active) {
            // Check if this is a brand new account (pending approval) vs a deactivated account
            if ($user->verification_status === 'pending' || $user->verified_at === null) {
                return back()->withErrors([
                    'credentials' => 'Your account is pending approval from your coordinator. Please wait for approval before logging in.'
                ]);
            }
            return back()->withErrors([
                'credentials' => 'Your account has been deactivated. Please contact your coordinator for assistance.'
            ]);
        }

        // Special handling for students who need enrollment
        if ($role === 'student' && !$user->is_enrolled) {
            $request->session()->put([
                'pre_enrollment' => true,
                'temp_user_id' => $user->id,
            ]);
            return redirect()->route('student.coordinator.selection');
        }

        // Check if student account is pending verification
        if ($role === 'student' && $user->status === User::STATUS_PENDING_VERIFICATION) {
            // Don't log in the user, just store their ID temporarily
            $request->session()->put([
                'pending_verification' => true,
                'temp_user_id' => $user->id,
                'temp_user_name' => $user->name,
                'temp_user_email' => $user->email,
            ]);
            return redirect()->route('student.pending.verification');
        }

        // Check if student account has been rejected
        if ($role === 'student' && $user->status === User::STATUS_REJECTED) {
            return back()->withErrors([
                'credentials' => 'Your account has been rejected. Reason: ' . ($user->verification_notes ?: 'Please contact your coordinator for more information.')
            ]);
        }

        // Login the user
        Auth::login($user, $request->boolean('remember'));
        $request->session()->regenerate();

        // Set unified session data
        $this->setUnifiedSession($request, [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'role' => $role,
            'type' => 'user',
            'user_type' => $user->user_type ?? 'student',
        ]);

        // Set role-specific session data
        $this->setRoleSpecificSession($request, $role, $user);

        // Redirect based on role
        return $this->redirectBasedOnRole($role, $request->boolean('remember'), $request);
    }

    /**
     * Handle Company model login (HTI companies)
     */
    private function handleCompanyLogin(Request $request, Company $company)
    {
        // Check if company is verified
        if (!$company->is_verified) {
            return back()->withErrors(['credentials' => 'Your company account is pending verification. Please contact the administrator.']);
        }

        Auth::guard('web')->login($company, $request->boolean('remember'));
        $request->session()->regenerate();

        // Set unified session data
        $this->setUnifiedSession($request, [
            'id' => $company->id,
            'name' => $company->name,
            'email' => $company->email,
            'role' => 'hti',
            'type' => 'company',
            'company_code' => $company->company_code,
        ]);

        // Set HTI-specific session data (for backward compatibility)
        $request->session()->put([
            'hti_authenticated' => true,
            'hti_name' => $company->name,
            'hti_email' => $company->email,
            'hti_code' => $company->company_code,
            'hti_id' => $company->id,
            'hti_company_id' => $company->id,
            'hti_role' => 'admin',
        ]);

        return $this->redirectBasedOnRole('hti', $request->boolean('remember'), $request);
    }

    /**
     * Handle CompanyUser model login (HTI company staff)
     */
    private function handleCompanyUserLogin(Request $request, CompanyUser $companyUser)
    {
        $company = $companyUser->company;

        if (!$company || !$company->is_active) {
            return back()->withErrors(['credentials' => 'Company account is inactive.']);
        }

        if (!$company->is_verified) {
            return back()->withErrors(['credentials' => 'Company account is pending verification.']);
        }

        Auth::guard('web')->login($companyUser, $request->boolean('remember'));
        $request->session()->regenerate();

        // Set unified session data
        $this->setUnifiedSession($request, [
            'id' => $companyUser->id,
            'name' => $companyUser->full_name,
            'email' => $companyUser->email,
            'role' => 'hti',
            'type' => 'company_user',
            'company_id' => $company->id,
            'company_name' => $company->name,
            'company_code' => $company->company_code,
            'user_role' => $companyUser->role,
        ]);

        // Set HTI-specific session data (for backward compatibility)
        $request->session()->put([
            'hti_authenticated' => true,
            'hti_name' => $companyUser->full_name,
            'hti_email' => $companyUser->email,
            'hti_company_name' => $company->name,
            'hti_company_code' => $company->company_code,
            'hti_company_id' => $company->id,
            'hti_role' => $companyUser->role,
            'hti_user_id' => $companyUser->id,
        ]);

        return $this->redirectBasedOnRole('hti', $request->boolean('remember'), $request);
    }

    /**
     * Handle GeneratedCredential login (coordinators with generated credentials)
     */
    private function handleGeneratedCredentialLogin(Request $request, GeneratedCredential $credential)
    {
        // Find or create the user
        $user = User::where('email', $credential->email)
            ->orWhere('employee_id', $credential->assigned_to_user_id)
            ->first();

        if (!$user) {
            // Create user if doesn't exist
            $user = User::create([
                'name' => $credential->name,
                'email' => $credential->email,
                'password' => $credential->password, // Already hashed
                'role' => 'coordinator',
                'employee_id' => $credential->assigned_to_user_id,
                'department' => $credential->department,
                'is_active' => true,
                'verification_status' => 'verified',
                'verified_at' => now(),
                'is_enrolled' => true,
                'enrolled_at' => now(),
            ]);
        }

        Auth::login($user, $request->boolean('remember'));
        $request->session()->regenerate();

        // Set unified session data
        $this->setUnifiedSession($request, [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'role' => 'coordinator',
            'type' => 'user',
        ]);

        // Set coordinator-specific session data
        $request->session()->put([
            'coordinator_authenticated' => true,
            'coordinator_id' => $user->id,
            'coordinator_name' => $user->name,
            'coordinator_email' => $user->email,
        ]);

        return $this->redirectBasedOnRole('coordinator', $request->boolean('remember'), $request);
    }

    /**
     * Set unified session data
     */
    private function setUnifiedSession(Request $request, array $data)
    {
        $request->session()->put('auth_user', $data);
        $request->session()->put('authenticated', true);
        $request->session()->put('auth_role', $data['role']);
    }

    /**
     * Set role-specific session data for backward compatibility
     */
    private function setRoleSpecificSession(Request $request, string $role, User $user)
    {
        switch ($role) {
            case 'student':
                $studentIdNumber = $user->student_id ?? $user->ojt_intern_id;
                $request->session()->put([
                    'user_id' => $user->id,                    // Database primary key (for lookups)
                    'student_db_id' => $user->id,            // Alias for clarity
                    'student_id' => $studentIdNumber,        // Actual student ID number (for display/APIs)
                    'student_id_number' => $studentIdNumber, // Alias
                    'student_name' => $user->name,
                    'email' => $user->email,
                    'user_type' => $user->user_type,
                    'section_id' => $user->section_id,
                    'department' => $user->department,
                    'course' => $user->course,
                    'coordinator_id' => $user->coordinator_id,
                    'coordinator_name' => $user->coordinator_name,
                    'is_enrolled' => $user->is_enrolled,
                ]);
                break;

            case 'coordinator':
                $request->session()->put([
                    'coordinator_authenticated' => true,
                    'coordinator_id' => $user->id,
                    'coordinator_name' => $user->name,
                    'coordinator_email' => $user->email,
                ]);
                break;

            case 'admin':
                $request->session()->put([
                    'admin_authenticated' => true,
                    'admin_id' => $user->id,
                    'admin_name' => $user->name,
                    'admin_email' => $user->email,
                    'admin_role' => 'admin',
                ]);
                break;

            case 'attendance_officer':
                $request->session()->put([
                    'attendance_authenticated' => true,
                    'attendance_id' => $user->id,
                    'attendance_name' => $user->name,
                    'attendance_email' => $user->email,
                    'attendance_role' => 'attendance_officer',
                    'attendance_company_id' => null,
                ]);
                break;
        }
    }

    /**
     * Redirect user based on their role
     */
    private function redirectBasedOnRole(string $role, bool $remember, Request $request)
    {
        // Role to dashboard mapping
        $redirectRoutes = [
            'admin' => 'admin.dashboard',
            'coordinator' => 'coordinator.dashboard',
            'student' => 'student.dashboard',
            'hti' => 'hti.dashboard',
            'attendance_officer' => 'attendance.dashboard',
        ];

        $route = $redirectRoutes[$role] ?? 'login';

        $response = redirect()->intended(route($route));

        // Set remember username cookie if requested
        if ($remember) {
            $response->withCookie(cookie('remembered_username', $request->input('username'), 60 * 24 * 30)); // 30 days
        }

        return $response;
    }

    /**
     * Handle unified logout
     * Clears all session data and cookies to prevent back-button access
     */
    public function logout(Request $request)
    {
        // Clear Laravel authentication
        Auth::logout();
        Auth::guard('web')->logout();

        // Clear all session data
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        // Clear remember cookies
        $cookie = cookie()->forget('remembered_username');
        $cookie2 = cookie()->forget('XSRF-TOKEN');

        return redirect()->route('login')
            ->with('status', 'You have been logged out successfully.')
            ->withCookie($cookie)
            ->withCookie($cookie2)
            ->withHeaders([
                'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0, post-check=0, pre-check=0',
                'Pragma' => 'no-cache',
                'Expires' => 'Sun, 01 Jan 2014 00:00:00 GMT',
                'Clear-Site-Data' => '"cache", "cookies", "storage"', // Experimental header to clear browser data
            ]);
    }

    /**
     * Validate current session via API endpoint
     * Used by frontend to check session status
     */
    public function validateSession(Request $request)
    {
        $isAuthenticated = $request->session()->get('authenticated', false)
            || Auth::check()
            || Auth::guard('web')->check();

        if (!$isAuthenticated) {
            return response()->json([
                'success' => false,
                'authenticated' => false,
                'message' => 'Session expired or invalid',
            ], 401);
        }

        $userData = $this->getUserData();
        $role = session('auth_role');

        return response()->json([
            'success' => true,
            'authenticated' => true,
            'role' => $role,
            'user' => $userData,
            'dashboard_url' => $this->getDashboardUrl(),
        ]);
    }

    /**
     * Refresh session to prevent timeout
     * Called periodically by frontend to keep session alive
     */
    public function refreshSession(Request $request)
    {
        $isAuthenticated = $request->session()->get('authenticated', false)
            || Auth::check()
            || Auth::guard('web')->check();

        if (!$isAuthenticated) {
            return response()->json([
                'success' => false,
                'authenticated' => false,
                'message' => 'Session expired',
            ], 401);
        }

        // Extend session lifetime
        $request->session()->put('last_activity', now()->timestamp);

        // Regenerate session ID periodically for security
        $lastRegen = $request->session()->get('session_regenerated_at', 0);
        if (now()->timestamp - $lastRegen > 1800) { // 30 minutes
            $request->session()->regenerate();
            $request->session()->put('session_regenerated_at', now()->timestamp);
        }

        return response()->json([
            'success' => true,
            'authenticated' => true,
            'session_extended' => true,
        ]);
    }

    /**
     * Get dashboard URL for authenticated user
     * Used for redirects and navigation
     */
    public static function getDashboardUrl(): string
    {
        $role = session('auth_role', session('role'));

        $urls = [
            'admin' => '/admin/dashboard',
            'coordinator' => '/coordinator/dashboard',
            'student' => '/student/dashboard',
            'hti' => '/hti/dashboard',
            'attendance_officer' => '/attendance/dashboard',
        ];

        return $urls[$role] ?? '/login';
    }

    /**
     * Check if user has specific role
     */
    public static function hasRole(string $role): bool
    {
        return session('auth_role') === $role;
    }

    /**
     * Get current user data from unified session
     */
    public static function getUserData(): ?array
    {
        return session('auth_user');
    }
}
