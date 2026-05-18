<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class SessionValidation
{
    /**
     * Handle an incoming request.
     * Validates and revalidates user session on every request.
     * Prevents access with expired/invalid sessions.
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        // Skip validation for public routes
        if ($this->isPublicRoute($request)) {
            return $next($request);
        }

        // Check if session is authenticated
        $isAuthenticated = $this->validateSession($request);

        if (!$isAuthenticated) {
            // Clear invalid session data
            $this->clearInvalidSession($request);

            // Return appropriate response based on request type
            if ($request->expectsJson() || $request->is('api/*')) {
                return response()->json([
                    'success' => false,
                    'message' => 'Session expired or invalid. Please log in again.',
                    'code' => 'SESSION_INVALID',
                ], 401);
            }

            // Store intended URL for redirect after login
            if (!$request->is('login', 'admin/login', 'logout')) {
                session()->put('url.intended', $request->fullUrl());
            }

            return redirect()->route('login')
                ->with('error', 'Your session has expired. Please log in again.');
        }

        // Session is valid - extend session lifetime
        $this->extendSession($request);

        // Add cache control headers to prevent back button caching
        $response = $next($request);

        return $this->addSecurityHeaders($response);
    }

    /**
     * Validate the current session
     */
    private function validateSession(Request $request): bool
    {
        // Check Laravel's built-in authentication first
        if (Auth::check() || Auth::guard('web')->check()) {
            $user = Auth::user() ?? Auth::guard('web')->user();
            
            // Verify user is active (if method exists)
            if ($user && method_exists($user, 'isActive') && !$user->isActive()) {
                return false;
            }
            
            // Re-sync unified session if needed
            if (!$request->session()->get('authenticated', false) && $user) {
                $this->syncUnifiedSession($request, $user);
            }
            
            return true;
        }

        // Check unified session with user type awareness
        if ($request->session()->get('authenticated', false)) {
            $userRole = $request->session()->get('auth_role');
            $userId = $request->session()->get('auth_user.id');
            $userType = $request->session()->get('auth_user.type', 'user');

            if (!$userRole || !$userId) {
                return false;
            }

            // Route validation based on user type
            switch ($userType) {
                case 'company':
                case 'company_user':
                    // HTI users - validate via HTI session logic
                    return $this->validateHTIUserInDatabase($userId, $userType);
                    
                case 'user':
                default:
                    // Regular users (student, coordinator, admin, etc.)
                    return $this->validateUserInDatabase($userRole, $userId);
            }
        }

        // Check legacy session formats
        if ($request->session()->get('admin_authenticated')) {
            return $this->validateUserInDatabase('admin', $request->session()->get('admin_id'));
        }

        if ($request->session()->get('coordinator_authenticated')) {
            return $this->validateUserInDatabase('coordinator', $request->session()->get('coordinator_id'));
        }

        if ($request->session()->get('hti_authenticated')) {
            return $this->validateHTISession($request);
        }

        if ($request->session()->get('attendance_authenticated')) {
            return $this->validateAttendanceSession($request);
        }

        return false;
    }

    /**
     * Sync unified session from authenticated user
     */
    private function syncUnifiedSession(Request $request, $user): void
    {
        $role = null;
        $type = 'user';
        
        if ($user instanceof \App\Models\User) {
            $role = $user->role;
        } elseif ($user instanceof \App\Models\Company) {
            $role = 'hti';
            $type = 'company';
        } elseif ($user instanceof \App\Models\CompanyUser) {
            $role = 'hti';
            $type = 'company_user';
        }

        if ($role) {
            $request->session()->put([
                'authenticated' => true,
                'auth_role' => $role,
                'auth_user' => [
                    'id' => $user->id,
                    'name' => $user->name ?? $user->full_name ?? '',
                    'email' => $user->email,
                    'role' => $role,
                    'type' => $type,
                ],
            ]);
        }
    }

    /**
     * Validate HTI user (Company or CompanyUser) in database
     */
    private function validateHTIUserInDatabase($userId, string $userType): bool
    {
        if (!$userId) {
            return false;
        }

        try {
            if ($userType === 'company') {
                $company = \App\Models\Company::find($userId);
                return $company && $company->is_active && $company->is_verified;
            }

            if ($userType === 'company_user') {
                $companyUser = \App\Models\CompanyUser::find($userId);
                if (!$companyUser || !$companyUser->is_active) {
                    return false;
                }
                $company = $companyUser->company;
                return $company && $company->is_active && $company->is_verified;
            }

            return false;
        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * Validate user exists in database and is active
     */
    private function validateUserInDatabase(string $role, $userId): bool
    {
        if (!$userId) {
            return false;
        }

        try {
            $user = \App\Models\User::find($userId);
            
            if (!$user) {
                return false;
            }

            // Check if user role matches
            if ($user->role !== $role) {
                return false;
            }

            // Check if user is active (if the column exists)
            if (isset($user->is_active) && !$user->is_active) {
                return false;
            }

            return true;
        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * Validate HTI session
     */
    private function validateHTISession(Request $request): bool
    {
        $htiId = $request->session()->get('hti_id');
        
        if (!$htiId) {
            return false;
        }

        try {
            // Check Company model
            if (str_starts_with($htiId, 'company_')) {
                $companyId = str_replace('company_', '', $htiId);
                $company = \App\Models\Company::find($companyId);
                return $company && $company->is_active && $company->is_verified;
            }

            // Check CompanyUser model
            if (str_starts_with($htiId, 'companyuser_')) {
                $userId = str_replace('companyuser_', '', $htiId);
                $companyUser = \App\Models\CompanyUser::find($userId);
                if (!$companyUser || !$companyUser->is_active) {
                    return false;
                }
                $company = $companyUser->company;
                return $company && $company->is_active && $company->is_verified;
            }

            // Regular HTI user
            $user = \App\Models\User::find($htiId);
            return $user && $user->role === 'hti' && (!isset($user->is_active) || $user->is_active);
        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * Validate attendance officer session
     */
    private function validateAttendanceSession(Request $request): bool
    {
        $attendanceId = $request->session()->get('attendance_id');
        
        if (!$attendanceId) {
            return false;
        }

        try {
            // Check if it's a Company-based attendance session
            if (str_starts_with($attendanceId, 'company_')) {
                $companyId = str_replace('company_', '', $attendanceId);
                $company = \App\Models\Company::find($companyId);
                return $company && $company->is_active && $company->is_verified;
            }

            // Check if it's a CompanyUser-based attendance session
            if (str_starts_with($attendanceId, 'companyuser_')) {
                $userId = str_replace('companyuser_', '', $attendanceId);
                $companyUser = \App\Models\CompanyUser::find($userId);
                if (!$companyUser || !$companyUser->is_active) {
                    return false;
                }
                $company = $companyUser->company;
                return $company && $company->is_active && $company->is_verified;
            }

            // Regular User-based attendance officer
            $user = \App\Models\User::find($attendanceId);
            return $user && $user->role === 'attendance_officer' && (!isset($user->is_active) || $user->is_active);
        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * Clear invalid session data
     */
    private function clearInvalidSession(Request $request): void
    {
        Auth::logout();
        Auth::guard('web')->logout();
        
        $request->session()->invalidate();
        $request->session()->regenerateToken();
    }

    /**
     * Extend session lifetime on valid requests
     */
    private function extendSession(Request $request): void
    {
        // Update last activity timestamp
        $request->session()->put('last_activity', now()->timestamp);
        
        // Regenerate session ID periodically (every 30 minutes) to prevent session fixation
        $lastRegeneration = $request->session()->get('session_regenerated_at', 0);
        if (now()->timestamp - $lastRegeneration > 1800) {
            $request->session()->regenerate();
            $request->session()->put('session_regenerated_at', now()->timestamp);
        }
    }

    /**
     * Add security headers to prevent caching of authenticated pages
     */
    private function addSecurityHeaders(Response $response): Response
    {
        // Prevent browser caching of authenticated pages
        $response->headers->set('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0, post-check=0, pre-check=0');
        $response->headers->set('Pragma', 'no-cache');
        $response->headers->set('Expires', 'Sun, 01 Jan 2014 00:00:00 GMT');
        
        // Additional security headers
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        
        return $response;
    }

    /**
     * Check if the current route is public (doesn't require authentication)
     */
    private function isPublicRoute(Request $request): bool
    {
        $publicRoutes = [
            'login',
            'admin.login',
            'admin.login.process',
            'unified.login.process',
            'logout',
            'logout.get',
            'home',
            'register',
            'student.signup',
            'student.signup.process',
            'student.login',
            'coordinator.signup',
            'coordinator.signup.process',
            'coordinator.login',
            'hti.signup',
            'hti.signup.process',
            'hti.login',
            'attendance.login',
            'forgot-password.form',
            'forgot-password.send',
            'password.reset',
            'password.update',
            'student.pending.verification',
        ];

        $currentRoute = $request->route()?->getName();
        
        if (in_array($currentRoute, $publicRoutes)) {
            return true;
        }

        // Check for password reset routes
        if (str_contains($currentRoute ?? '', 'password')) {
            return true;
        }

        // Check URL patterns
        $publicPatterns = [
            'login',
            'logout',
            'signup',
            'register',
            'forgot-password',
            'reset-password',
            'password/reset',
            'pending-verification',
        ];

        foreach ($publicPatterns as $pattern) {
            if (str_contains($request->path(), $pattern)) {
                return true;
            }
        }

        return false;
    }
}
