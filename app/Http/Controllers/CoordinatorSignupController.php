<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Database\Seeders\CoordinatorSignUpCreds;
use App\Models\User;
use App\Models\GeneratedCredential;

class CoordinatorSignupController extends Controller
{
    /**
     * Show the coordinator signup form.
     *
     * @return \Illuminate\View\View
     */
    public function showSignupForm()
    {
        return view('auth.coordinator-signup');
    }

    /**
     * Handle coordinator signup form submission.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\RedirectResponse
     */
    public function processSignup(Request $request)
    {
        // Validate the form data
        $validator = Validator::make($request->all(), [
            'name' => ['required', 'string', 'min:3', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255'],
            'employee_id' => ['required', 'string', 'min:5', 'max:50', 'regex:/^[A-Z0-9\-]+$/i'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
            'department' => ['required', 'string', 'in:Information Technology,Computer Science'],
            'phone' => ['required', 'string', 'min:10', 'max:20'],
            'terms' => ['required', 'accepted'],
        ], [
            'employee_id.regex' => 'Employee ID must only contain letters, numbers, and hyphens.',
            'department.in' => 'Please select a valid department (Information Technology or Computer Science).',
            'terms.accepted' => 'You must accept the terms and conditions.',
        ]);

        if ($validator->fails()) {
            return redirect()->back()
                ->withErrors($validator)
                ->withInput();
        }

        $employeeId = strtoupper($request->input('employee_id'));
        $email = $request->input('email');

        // Check if employee ID already exists in pending credentials
        if (CoordinatorSignUpCreds::employeeIdExists($employeeId)) {
            return redirect()->back()
                ->withErrors(['employee_id' => 'This Employee ID is already pending verification.'])
                ->withInput();
        }

        // Check if email already exists in pending credentials
        if (CoordinatorSignUpCreds::emailExists($email)) {
            return redirect()->back()
                ->withErrors(['email' => 'This email is already pending verification.'])
                ->withInput();
        }

        // Check if coordinator already exists in database
        if (User::where('employee_id', $employeeId)->exists()) {
            return redirect()->back()
                ->withErrors(['employee_id' => 'A coordinator with this Employee ID already exists.'])
                ->withInput();
        }

        if (User::where('email', $email)->exists()) {
            return redirect()->back()
                ->withErrors(['email' => 'A user with this email already exists.'])
                ->withInput();
        }

        // Check if employee ID exists in generated credentials
        if (GeneratedCredential::where('credential_id', $employeeId)->exists()) {
            return redirect()->back()
                ->withErrors(['employee_id' => 'This Employee ID is already registered in the system.'])
                ->withInput();
        }

        // Prepare credential data
        $credentialData = [
            'name' => $request->input('name'),
            'email' => $email,
            'employee_id' => $employeeId,
            'password_plain' => $request->input('password'),
            'department' => $request->input('department'),
            'phone' => $request->input('phone'),
        ];

        // Save to CoordinatorSignUpCreds seeder storage
        if (CoordinatorSignUpCreds::addCredential($credentialData)) {
            return redirect()->route('coordinator.signup.success')
                ->with('status', 'Your coordinator registration has been submitted successfully! An administrator will review and verify your account.');
        }

        return redirect()->back()
            ->withErrors(['general' => 'Failed to save your registration. Please try again.'])
            ->withInput();
    }

    /**
     * Show the signup success page.
     *
     * @return \Illuminate\View\View
     */
    public function showSuccessPage()
    {
        return view('auth.coordinator-signup-success');
    }

    /**
     * Check if an employee ID is available.
     * AJAX endpoint for form validation.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function checkEmployeeId(Request $request)
    {
        $employeeId = strtoupper($request->input('employee_id'));
        
        $existsInPending = CoordinatorSignUpCreds::employeeIdExists($employeeId);
        $existsInDatabase = User::where('employee_id', $employeeId)->exists();
        $existsInCredentials = GeneratedCredential::where('credential_id', $employeeId)->exists();
        
        return response()->json([
            'available' => !$existsInPending && !$existsInDatabase && !$existsInCredentials,
            'message' => $existsInPending 
                ? 'This Employee ID is already pending verification.' 
                : ($existsInDatabase || $existsInCredentials ? 'This Employee ID is already registered.' : 'Employee ID is available.')
        ]);
    }

    /**
     * Check if an email is available.
     * AJAX endpoint for form validation.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function checkEmail(Request $request)
    {
        $email = $request->input('email');
        
        $existsInPending = CoordinatorSignUpCreds::emailExists($email);
        $existsInDatabase = User::where('email', $email)->exists();
        
        return response()->json([
            'available' => !$existsInPending && !$existsInDatabase,
            'message' => $existsInPending 
                ? 'This email is already pending verification.' 
                : ($existsInDatabase ? 'This email is already registered.' : 'Email is available.')
        ]);
    }
}
