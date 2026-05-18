<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class NoCacheHeaders
{
    /**
     * Handle an incoming request.
     * Adds cache-control headers to prevent browser caching of sensitive pages.
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        // Add cache control headers to prevent caching
        $this->addCacheControlHeaders($response);

        // Add security headers
        $this->addSecurityHeaders($response);

        return $response;
    }

    /**
     * Add cache control headers to prevent browser caching
     */
    private function addCacheControlHeaders(Response $response): void
    {
        // Prevent all caching
        $response->headers->set('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0, post-check=0, pre-check=0');
        $response->headers->set('Pragma', 'no-cache');
        $response->headers->set('Expires', 'Sun, 01 Jan 2014 00:00:00 GMT');

        // Additional headers to prevent caching in modern browsers
        $response->headers->set('Vary', '*');
    }

    /**
     * Add security headers for additional protection
     */
    private function addSecurityHeaders(Response $response): void
    {
        // Prevent clickjacking
        $response->headers->set('X-Frame-Options', 'DENY');

        // Prevent MIME type sniffing
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        // Control referrer information
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');

        // Enable XSS protection (legacy browsers)
        $response->headers->set('X-XSS-Protection', '1; mode=block');

        // Content Security Policy (optional - customize as needed)
        // $response->headers->set('Content-Security-Policy', "default-src 'self'");
    }
}
