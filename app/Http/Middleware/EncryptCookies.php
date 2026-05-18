<?php

namespace App\Http\Middleware;

use Illuminate\Http\Response;

class EncryptCookies
{
    /**
     * Handle an incoming request.
     */
    public function handle($request, \Closure $next)
    {
        return $next($request);
    }
}
