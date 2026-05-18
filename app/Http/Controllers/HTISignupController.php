<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Database\Seeders\CompanySignupCreds;
use Database\Seeders\VerifiedCompanyAccounts;
use App\Models\Company;

class HTISignupController extends Controller
{
    /**
     * Show the HTI signup form.
     *
     * @return \Illuminate\View\View
     */
    public function showSignupForm()
    {
        return view('auth.hti-signup');
    }

    /**
     * Handle HTI signup form submission.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\RedirectResponse
     */
    public function processSignup(Request $request)
    {
        // Validate the form data
        $validator = Validator::make($request->all(), [
            'company_name' => ['required', 'string', 'min:3', 'max:255'],
            'company_code' => ['required', 'string', 'min:5', 'max:50', 'regex:/^[A-Z0-9\-]+$/i'],
            'email' => ['required', 'string', 'email', 'max:255'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
            'contact_person' => ['required', 'string', 'min:3', 'max:255'],
            'contact_position' => ['required', 'string', 'min:3', 'max:100'],
            'contact_phone' => ['required', 'string', 'min:10', 'max:20'],
            'industry' => ['required', 'array', 'min:1'],
            'industry.*' => ['string', 'max:100'],
            'address' => ['required', 'string', 'min:10', 'max:500'],
            'description' => ['nullable', 'string', 'max:1000'],
            'total_slots' => ['required', 'integer', 'min:1', 'max:100'],
            'terms' => ['required', 'accepted'],
        ], [
            'company_code.regex' => 'Company code must only contain letters, numbers, and hyphens.',
            'terms.accepted' => 'You must accept the terms and conditions.',
        ]);

        if ($validator->fails()) {
            return redirect()->back()
                ->withErrors($validator)
                ->withInput();
        }

        $companyCode = strtoupper($request->input('company_code'));
        $email = $request->input('email');

        // Check if company code already exists in pending credentials
        if (CompanySignupCreds::companyCodeExists($companyCode) || VerifiedCompanyAccounts::companyCodeExists($companyCode)) {
            return redirect()->back()
                ->withErrors(['company_code' => 'This company code is already pending verification.'])
                ->withInput();
        }

        // Check if email already exists in pending credentials
        if (CompanySignupCreds::emailExists($email) || VerifiedCompanyAccounts::emailExists($email)) {
            return redirect()->back()
                ->withErrors(['email' => 'This email is already pending verification.'])
                ->withInput();
        }

        // Check if company already exists in database
        if (Company::where('company_code', $companyCode)->exists()) {
            return redirect()->back()
                ->withErrors(['company_code' => 'A company with this code already exists.'])
                ->withInput();
        }

        if (Company::where('email', $email)->exists()) {
            return redirect()->back()
                ->withErrors(['email' => 'A company with this email already exists.'])
                ->withInput();
        }

        // Prepare credential data
        $credentialData = [
            'company_name' => $request->input('company_name'),
            'company_code' => $companyCode,
            'email' => $email,
            'password_plain' => $request->input('password'),
            'contact_person' => $request->input('contact_person'),
            'contact_position' => $request->input('contact_position'),
            'contact_phone' => $request->input('contact_phone'),
            'industry' => implode(', ', $request->input('industry', [])),
            'address' => $request->input('address'),
            'description' => $request->input('description'),
            'total_slots' => $request->input('total_slots'),
        ];

        // Save to CompanySignupCreds seeder storage
        if (CompanySignupCreds::addCredential($credentialData)) {
            // Also save to VerifiedCompanyAccounts for admin verification tracking
            VerifiedCompanyAccounts::addAccount($credentialData);
            
            return redirect()->route('hti.signup.success')
                ->with('status', 'Your HTI registration has been submitted successfully! An administrator will review and verify your account.');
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
        return view('auth.hti-signup-success');
    }

    /**
     * Check if a company code is available.
     * AJAX endpoint for form validation.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function checkCompanyCode(Request $request)
    {
        $companyCode = strtoupper($request->input('company_code'));
        
        $existsInPending = CompanySignupCreds::companyCodeExists($companyCode) || VerifiedCompanyAccounts::companyCodeExists($companyCode);
        $existsInDatabase = Company::where('company_code', $companyCode)->exists();
        
        return response()->json([
            'available' => !$existsInPending && !$existsInDatabase,
            'message' => $existsInPending 
                ? 'This company code is already pending verification.' 
                : ($existsInDatabase ? 'This company code is already registered.' : 'Company code is available.')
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
        
        $existsInPending = CompanySignupCreds::emailExists($email) || VerifiedCompanyAccounts::emailExists($email);
        $existsInDatabase = Company::where('email', $email)->exists();
        
        return response()->json([
            'available' => !$existsInPending && !$existsInDatabase,
            'message' => $existsInPending 
                ? 'This email is already pending verification.' 
                : ($existsInDatabase ? 'This email is already registered.' : 'Email is available.')
        ]);
    }
}
