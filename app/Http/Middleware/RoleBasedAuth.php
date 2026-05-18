<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RoleBasedAuth
{
    /**
     * Handle an incoming request.
     * Validates user authentication and role authorization.
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     * @param  string  ...$roles  Allowed roles for this route
     */
    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        // Check if user is authenticated via unified session
        $isAuthenticated = $request->session()->get('authenticated', false)
            || auth()->check()
            || auth()->guard('web')->check();

        if (!$isAuthenticated) {
            return $this->unauthorizedResponse($request, 'Please log in to access this page.');
        }

        // Get user role from unified session or auth
        $userRole = $this->getUserRole($request);

        if (!$userRole) {
            return $this->unauthorizedResponse($request, 'Unable to determine user role.');
        }

        // If specific roles are required, check authorization
        if (!empty($roles)) {
            if (!in_array($userRole, $roles)) {
                return $this->forbiddenResponse($request, 'You do not have permission to access this page.');
            }
        }

        // Store current role in request for easy access in controllers
        $request->attributes->set('user_role', $userRole);
        $request->attributes->set('user_data', $this->getUserData($request));

        return $next($request);
    }

    /**
     * Get user role from session or authenticated user
     */
    private function getUserRole(Request $request): ?string
    {
        // First try unified session
        $role = $request->session()->get('auth_role');
        if ($role) {
            return $role;
        }

        // Check legacy session keys
        if ($request->session()->get('admin_authenticated')) {
            return 'admin';
        }
        if ($request->session()->get('coordinator_authenticated')) {
            return 'coordinator';
        }
        if ($request->session()->get('hti_authenticated')) {
            return 'hti';
        }
        if ($request->session()->get('attendance_authenticated')) {
            return 'attendance_officer';
        }

        // Check auth user if available
        if (auth()->check()) {
            $user = auth()->user();
            if ($user instanceof \App\Models\User) {
                return $user->role;
            }
            // For Company model (HTI)
            if ($user instanceof \App\Models\Company) {
                return 'hti';
            }
            // For CompanyUser model
            if ($user instanceof \App\Models\CompanyUser) {
                return 'hti';
            }
        }

        return null;
    }

    /**
     * Get user data from session or authenticated user
     */
    private function getUserData(Request $request): ?array
    {
        // Try unified session first
        $userData = $request->session()->get('auth_user');
        if ($userData) {
            return $userData;
        }

        // Build from legacy session data
        $role = $this->getUserRole($request);
        if (!$role) {
            return null;
        }

        // Map legacy session data to unified format
        $data = ['role' => $role];

        switch ($role) {
            case 'admin':
                $data['id'] = $request->session()->get('admin_id');
                $data['name'] = $request->session()->get('admin_name');
                $data['email'] = $request->session()->get('admin_email');
                break;

            case 'coordinator':
                $data['id'] = $request->session()->get('coordinator_id');
                $data['name'] = $request->session()->get('coordinator_name');
                $data['email'] = $request->session()->get('coordinator_email');
                break;

            case 'hti':
                $data['id'] = $request->session()->get('hti_id');
                $data['name'] = $request->session()->get('hti_name');
                $data['email'] = $request->session()->get('hti_email');
                $data['company_code'] = $request->session()->get('hti_code');
                break;

            case 'attendance_officer':
                $data['id'] = $request->session()->get('attendance_id');
                $data['name'] = $request->session()->get('attendance_name');
                $data['email'] = $request->session()->get('attendance_email');
                break;

            case 'student':
                $data['id'] = $request->session()->get('student_id');
                $data['name'] = $request->session()->get('student_name');
                $data['email'] = $request->session()->get('email');
                break;
        }

        return $data;
    }

    /**
     * Return unauthorized response
     */
    private function unauthorizedResponse(Request $request, string $message): Response
    {
        if ($request->expectsJson() || $request->is('api/*')) {
            return response()->json([
                'success' => false,
                'message' => $message,
                'code' => 'UNAUTHORIZED',
            ], 401);
        }

        return redirect()->route('login')
            ->with('error', $message);
    }

    /**
     * Return forbidden response
     */
    private function forbiddenResponse(Request $request, string $message): Response
    {
        if ($request->expectsJson() || $request->is('api/*')) {
            return response()->json([
                'success' => false,
                'message' => $message,
                'code' => 'FORBIDDEN',
            ], 403);
        }

        // Redirect to user's appropriate dashboard based on their role
        $userRole = $this->getUserRole($request);
        $redirectRoute = $this->getDashboardRoute($userRole);

        return redirect()->route($redirectRoute)
            ->with('error', $message);
    }

    /**
     * Get dashboard route for role
     */
    private function getDashboardRoute(?string $role): string
    {
        $routes = [
            'admin' => 'admin.dashboard',
            'coordinator' => 'coordinator.dashboard',
            'student' => 'student.dashboard',
            'hti' => 'hti.dashboard',
            'attendance_officer' => 'attendance.dashboard',
        ];

        return $routes[$role] ?? 'login';
    }
}
