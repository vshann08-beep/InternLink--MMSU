<?php

namespace App\Http\Middleware;

use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken as Middleware;

class VerifyCsrfToken extends Middleware
{
    /**
     * The URIs that should be excluded from CSRF verification.
     *
     * @var array<int, string>
     */
    protected $except = [
        '/coordinator/announcements',
        '/coordinator/applications/*',
        '/api/coordinator/recommendations',
        '/api/coordinator/recommendations/*',
        '/api/student/recommendations',
        '/api/student/recommendations/*',
        '/api/coordinator/form-folders',
        '/api/coordinator/form-folders/*',
        '/api/student/form-folders',
        '/api/attendance/*',
        '/api/hti/attendance-settings',
        '/api/hti/interns/*/attendance-settings',
        '/api/hti/interns/apply-global-attendance-settings',
        '/api/admin/hti-signups',
        '/api/admin/hti-signups/*',
        '/api/admin/coordinator-signups',
        '/api/admin/coordinator-signups/*',
        '/api/admin/password-reset-requests',
        '/api/admin/password-reset-requests/*',
        '/api/admin/credentials',
        '/api/admin/credentials/*',
    ];
}
