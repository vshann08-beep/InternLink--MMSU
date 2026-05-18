<?php

namespace App\Http\Middleware;

use App\Http\Controllers\UnifiedLoginController;
use App\Providers\RouteServiceProvider;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class RedirectIfAuthenticated
{
    /**
     * Handle an incoming request.
     * Redirects authenticated users to their appropriate dashboard.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \Closure(\Illuminate\Http\Request): (\Illuminate\Http\Response|\Illuminate\Http\RedirectResponse)  $next
     * @param  string|null  ...$guards
     * @return \Illuminate\Http\Response|\Illuminate\Http\RedirectResponse
     */
    public function handle(Request $request, Closure $next, ...$guards)
    {
        $guards = empty($guards) ? [null] : $guards;

        // Check standard Laravel authentication
        foreach ($guards as $guard) {
            if (Auth::guard($guard)->check()) {
                // Use role-based redirect if unified session exists
                if ($request->session()->get('authenticated', false)) {
                    $dashboardUrl = UnifiedLoginController::getDashboardUrl();
                    return redirect($dashboardUrl);
                }
                
                // Fallback to default home
                return redirect(RouteServiceProvider::HOME);
            }
        }

        // Check unified session (for users logged in via unified login)
        if ($request->session()->get('authenticated', false)) {
            $dashboardUrl = UnifiedLoginController::getDashboardUrl();
            return redirect($dashboardUrl);
        }

        // Check legacy session formats
        if ($request->session()->get('admin_authenticated')) {
            return redirect('/admin/dashboard');
        }
        if ($request->session()->get('coordinator_authenticated')) {
            return redirect('/coordinator/dashboard');
        }
        if ($request->session()->get('hti_authenticated')) {
            return redirect('/hti/dashboard');
        }
        if ($request->session()->get('attendance_authenticated')) {
            return redirect('/attendance/dashboard');
        }

        return $next($request);
    }
}
