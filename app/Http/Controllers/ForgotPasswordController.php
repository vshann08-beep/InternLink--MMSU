<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Database\Seeders\PasswordResetRequests;
use App\Models\User;
use App\Models\Coordinator;
use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\AttendanceOfficer;
use Illuminate\Support\Facades\Hash;

class ForgotPasswordController extends Controller
{
    /**
     * Show forgot password form
     */
    public function showForgotPasswordForm(Request $request)
    {
        $role = $request->get('role', 'student');
        return view('auth.forgot-password', compact('role'));
    }

    /**
     * Process forgot password request
     */
    public function sendResetRequest(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'email' => 'required|email',
            'role' => 'required|string',
            'reason' => 'nullable|string|max:500',
        ], [
            'email.required' => 'Please enter your email address.',
            'email.email' => 'Please enter a valid email address.',
        ]);

        if ($validator->fails()) {
            return redirect()->back()
                ->withErrors($validator)
                ->withInput();
        }

        $email = $request->input('email');
        $role = $request->input('role');

        // Find user based on role
        $userData = $this->findUserByEmailAndRole($email, $role);

        if (!$userData) {
            return redirect()->back()
                ->withErrors(['email' => 'No account found with this email address for the selected role.'])
                ->withInput();
        }

        // Check if already has pending request
        if (PasswordResetRequests::hasPendingRequest($email, $role)) {
            return redirect()->back()
                ->withErrors(['email' => 'You already have a pending password reset request. Please wait for admin approval or contact support.'])
                ->withInput();
        }

        // Create password reset request
        $requestData = [
            'email' => $email,
            'role' => $role,
            'user_id' => $userData['id'] ?? null,
            'username' => $userData['username'] ?? '',
            'full_name' => $userData['full_name'] ?? '',
            'reason' => $request->input('reason', 'Forgot password'),
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ];

        $resetRequest = PasswordResetRequests::addRequest($requestData);

        if (empty($resetRequest)) {
            return redirect()->back()
                ->withErrors(['general' => 'Failed to submit request. Please try again.'])
                ->withInput();
        }

        return redirect()->route('forgot-password.success')
            ->with('message', 'Your password reset request has been submitted. An administrator will review and verify your request. You will be able to reset your password once approved.');
    }

    /**
     * Show success page after submitting request
     */
    public function showSuccessPage()
    {
        return view('auth.forgot-password-success');
    }

    /**
     * Show reset password form (requires valid token)
     */
    public function showResetForm(Request $request)
    {
        $token = $request->get('token');

        if (!$token) {
            return redirect()->route('login')
                ->with('error', 'Invalid or missing reset token.');
        }

        // Validate token
        $resetRequest = PasswordResetRequests::getRequestByToken($token);

        if (!$resetRequest) {
            return redirect()->route('login')
                ->with('error', 'Invalid reset token.');
        }

        if ($resetRequest['status'] !== 'verified') {
            return redirect()->route('login')
                ->with('error', 'This reset request has not been verified by an administrator yet.');
        }

        if ($resetRequest['status'] === 'completed') {
            return redirect()->route('login')
                ->with('error', 'This reset link has already been used.');
        }

        return view('auth.reset-password', [
            'token' => $token,
            'email' => $resetRequest['email'],
            'role' => $resetRequest['role']
        ]);
    }

    /**
     * Process password reset
     */
    public function resetPassword(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'token' => 'required|string',
            'password' => 'required|string|min:8|confirmed',
        ], [
            'password.required' => 'Please enter a new password.',
            'password.min' => 'Password must be at least 8 characters.',
            'password.confirmed' => 'Passwords do not match.',
        ]);

        if ($validator->fails()) {
            return redirect()->back()
                ->withErrors($validator)
                ->withInput();
        }

        $token = $request->input('token');

        // Validate token
        $resetRequest = PasswordResetRequests::getRequestByToken($token);

        if (!$resetRequest) {
            return redirect()->route('login')
                ->with('error', 'Invalid reset token.');
        }

        if ($resetRequest['status'] !== 'verified') {
            return redirect()->route('login')
                ->with('error', 'This reset request is not valid.');
        }

        // Update password in database
        $updated = $this->updateUserPassword(
            $resetRequest['email'],
            $resetRequest['role'],
            $request->input('password')
        );

        if (!$updated) {
            return redirect()->back()
                ->withErrors(['general' => 'Failed to update password. Please try again.']);
        }

        // Mark request as completed
        PasswordResetRequests::markCompleted($token);

        // Redirect to login with success message
        $loginRoute = $this->getLoginRouteByRole($resetRequest['role']);

        return redirect()->route($loginRoute)
            ->with('status', 'Your password has been reset successfully. Please login with your new password.');
    }

    /**
     * Find user by email and role
     */
    private function findUserByEmailAndRole(string $email, string $role): ?array
    {
        switch ($role) {
            case 'student':
                $user = User::where('email', $email)->first();
                if ($user) {
                    return [
                        'id' => $user->id,
                        'username' => $user->username,
                        'full_name' => $user->first_name . ' ' . $user->last_name,
                        'email' => $user->email,
                    ];
                }
                break;

            case 'coordinator':
                $coordinator = Coordinator::where('email', $email)->first();
                if ($coordinator) {
                    return [
                        'id' => $coordinator->id,
                        'username' => $coordinator->username,
                        'full_name' => $coordinator->first_name . ' ' . $coordinator->last_name,
                        'email' => $coordinator->email,
                    ];
                }
                break;

            case 'hti_company':
                $company = Company::where('email', $email)->first();
                if ($company) {
                    return [
                        'id' => $company->id,
                        'username' => $company->company_code,
                        'full_name' => $company->name,
                        'email' => $company->email,
                    ];
                }
                break;

            case 'hti_user':
                $companyUser = CompanyUser::where('email', $email)->first();
                if ($companyUser) {
                    return [
                        'id' => $companyUser->id,
                        'username' => $companyUser->username,
                        'full_name' => $companyUser->first_name . ' ' . $companyUser->last_name,
                        'email' => $companyUser->email,
                    ];
                }
                break;

            case 'attendance_officer':
                $officer = AttendanceOfficer::where('email', $email)->first();
                if ($officer) {
                    return [
                        'id' => $officer->id,
                        'username' => $officer->username,
                        'full_name' => $officer->first_name . ' ' . $officer->last_name,
                        'email' => $officer->email,
                    ];
                }
                break;
        }

        return null;
    }

    /**
     * Update user password
     */
    private function updateUserPassword(string $email, string $role, string $password): bool
    {
        $hashedPassword = Hash::make($password);

        switch ($role) {
            case 'student':
                $user = User::where('email', $email)->first();
                if ($user) {
                    $user->password = $hashedPassword;
                    return $user->save();
                }
                break;

            case 'coordinator':
                $coordinator = Coordinator::where('email', $email)->first();
                if ($coordinator) {
                    $coordinator->password = $hashedPassword;
                    return $coordinator->save();
                }
                break;

            case 'hti_company':
                $company = Company::where('email', $email)->first();
                if ($company) {
                    $company->password = $hashedPassword;
                    return $company->save();
                }
                break;

            case 'hti_user':
                $companyUser = CompanyUser::where('email', $email)->first();
                if ($companyUser) {
                    $companyUser->password = $hashedPassword;
                    return $companyUser->save();
                }
                break;

            case 'attendance_officer':
                $officer = AttendanceOfficer::where('email', $email)->first();
                if ($officer) {
                    $officer->password = $hashedPassword;
                    return $officer->save();
                }
                break;
        }

        return false;
    }

    /**
     * Get login route by role
     */
    private function getLoginRouteByRole(string $role): string
    {
        $routes = [
            'student' => 'login',
            'coordinator' => 'login',
            'hti_company' => 'hti.login',
            'hti_user' => 'hti.login',
            'attendance_officer' => 'attendance.login.form',
        ];

        return $routes[$role] ?? 'login';
    }
}
