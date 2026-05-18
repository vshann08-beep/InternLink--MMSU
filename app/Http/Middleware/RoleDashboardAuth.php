<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class RoleDashboardAuth
{
    /**
     * Handle an incoming request.
     * Validates that users can only access their own role-based dashboards.
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next, string $requiredRole): Response
    {
        // Get current user's role from various sources
        $userRole = $this->getUserRole($request);

        // If no role found, redirect to login
        if (!$userRole) {
            return redirect()->route('login')
                ->with('error', 'Please log in to access this page.');
        }

        // Check if user has the required role
        if ($userRole !== $requiredRole) {
            // Log the unauthorized access attempt
            \Log::warning('Unauthorized dashboard access attempt', [
                'user_role' => $userRole,
                'required_role' => $requiredRole,
                'ip' => $request->ip(),
                'url' => $request->fullUrl(),
            ]);

            // Redirect to their own dashboard with error message
            $dashboardUrl = $this->getDashboardUrlForRole($userRole);
            
            return redirect($dashboardUrl)
                ->with('error', 'You do not have permission to access that page. Redirected to your dashboard.');
        }

        return $next($request);
    }

    /**
     * Get the current user's role from session or auth
     */
    private function getUserRole(Request $request): ?string
    {
        // Check unified session first
        $role = $request->session()->get('auth_role');
        if ($role) {
            return $role;
        }

        // Check Laravel Auth
        if (Auth::check() || Auth::guard('web')->check()) {
            $user = Auth::user() ?? Auth::guard('web')->user();
            
            if ($user instanceof \App\Models\User) {
                return $user->role;
            }
            
            // HTI users (Company or CompanyUser)
            if ($user instanceof \App\Models\Company || $user instanceof \App\Models\CompanyUser) {
                return 'hti';
            }
        }

        // Check legacy session formats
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

        return null;
    }

    /**
     * Get dashboard URL for a specific role
     */
    private function getDashboardUrlForRole(string $role): string
    {
        $urls = [
            'admin' => '/admin/dashboard',
            'coordinator' => '/coordinator/dashboard',
            'student' => '/student/dashboard',
            'hti' => '/hti/dashboard',
            'attendance_officer' => '/attendance/dashboard',
        ];

        return $urls[$role] ?? '/login';
    }
}
