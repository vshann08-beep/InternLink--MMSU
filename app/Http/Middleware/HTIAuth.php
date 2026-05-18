<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class HTIAuth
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
            
            // Check if user has HTI role
            if ($authRole === 'hti' && $authUser) {
                // Ensure backward-compatible session keys are set
                if (!$request->session()->get('hti_authenticated')) {
                    $request->session()->put([
                        'hti_authenticated' => true,
                        'hti_id' => $authUser['id'],
                        'hti_company_id' => $authUser['id'] ?? $authUser['company_id'] ?? null,
                        'hti_name' => $authUser['name'],
                        'hti_email' => $authUser['email'],
                        'hti_code' => $authUser['company_code'] ?? null,
                        'hti_role' => $authUser['user_role'] ?? 'admin',
                    ]);
                }
                return $next($request);
            }
        }
        
        // Check legacy HTI session
        if ($request->session()->get('hti_authenticated', false)) {
            return $next($request);
        }
        
        // Check if a Company is authenticated via Laravel's auth
        if (auth()->check()) {
            $user = auth()->user();
            // If the authenticated user is a Company model
            if ($user instanceof \App\Models\Company) {
                // Set session variables for consistency
                $request->session()->put([
                    'hti_authenticated' => true,
                    'hti_company_id' => $user->id,
                    'hti_id' => $user->id,
                    'hti_name' => $user->name,
                    'hti_email' => $user->email,
                    'hti_code' => $user->company_code,
                ]);
                return $next($request);
            }
        }
        
        // For API requests, return JSON 401
        if ($request->expectsJson() || $request->is('api/*')) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized. Please log in as HTI.',
            ], 401);
        }
        
        // For web requests, redirect to unified login
        return redirect()->route('login')->with('error', 'Please log in as an HTI partner');
    }
}
