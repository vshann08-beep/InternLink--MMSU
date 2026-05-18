<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class CoordinatorAuth
{
    /**
     * Handle an incoming request.
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        // Check unified auth first
        if ($request->session()->get('authenticated', false)) {
            $authRole = $request->session()->get('auth_role');
            $authUser = $request->session()->get('auth_user');
            
            // Check if user has coordinator role
            if ($authRole === 'coordinator' && $authUser) {
                // Ensure backward-compatible session keys are set
                if (!$request->session()->get('coordinator_authenticated')) {
                    $request->session()->put([
                        'coordinator_authenticated' => true,
                        'coordinator_id' => $authUser['id'],
                        'coordinator_name' => $authUser['name'],
                        'coordinator_email' => $authUser['email'],
                    ]);
                }
                return $next($request);
            }
        }
        
        // Check legacy coordinator session
        if ($request->session()->get('coordinator_authenticated', false)) {
            return $next($request);
        }
        
        // Check if a User with coordinator role is authenticated via Laravel's auth
        if (auth()->check()) {
            $user = auth()->user();
            // If the authenticated user is a User model with coordinator role
            if ($user instanceof \App\Models\User && $user->role === 'coordinator') {
                // Set session variables for consistency
                $request->session()->put([
                    'coordinator_authenticated' => true,
                    'coordinator_id' => $user->id,
                    'coordinator_name' => $user->name,
                    'coordinator_email' => $user->email,
                ]);
                return $next($request);
            }
        }
        
        // For API requests, return JSON 401
        if ($request->expectsJson() || $request->is('api/*')) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized. Please log in as Coordinator.',
            ], 401);
        }
        
        // For web requests, redirect to unified login
        return redirect()->route('login')->with('error', 'Please log in as a coordinator');
    }
}
