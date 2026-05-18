<?php

namespace App\Http\Controllers;

use App\Models\RfidRegistration;
use App\Models\User;
use App\Models\Company;
use App\Models\CompanyApplication;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Database\Seeders\SignUpCredentialsSeeder;

class RfidRegistrationController extends Controller
{
    /**
     * Get student IDs from SignUpCredentialsSeeder
     */
    private function getSignUpStudentIds(): array
    {
        return SignUpCredentialsSeeder::getCredentialsStudentIds();
    }
    /**
     * Display the RFID Registration Portal dashboard
     */
    public function index()
    {
        $signupStudentIds = $this->getSignUpStudentIds();
        
        $stats = [
            'total_registered' => RfidRegistration::whereIn('student_id', $signupStudentIds)->count(),
            // Count ALL linked RFIDs regardless of signup credentials (so approved students show up)
            'linked_to_company' => RfidRegistration::linkedToCompany()->count(),
            'pending_registration' => User::whereNull('rfid_tag')
                ->whereIn('user_type', ['student', 'ojt', 'intern'])
                ->whereIn('student_id', $signupStudentIds)
                ->count(),
        ];

        // Show recent registrations - include ALL linked RFIDs plus signup credentials registrations
        $recentRegistrations = RfidRegistration::with(['user', 'company'])
            ->where(function ($query) use ($signupStudentIds) {
                $query->whereIn('student_id', $signupStudentIds)
                      ->orWhere('status', 'linked_to_company');
            })
            ->orderBy('created_at', 'desc')
            ->limit(10)
            ->get();

        $companies = Company::where('is_active', true)->get();

        return view('rfid-registration.index', compact('stats', 'recentRegistrations', 'companies'));
    }

    /**
     * Get all RFID registrations (API)
     * Only for SignUpCredentials students (unless status is linked_to_company)
     */
    public function getAllRegistrations(Request $request)
    {
        $signupStudentIds = $this->getSignUpStudentIds();
        
        $query = RfidRegistration::with(['user', 'company']);

        // For Company Linked tab (status=linked_to_company), show ALL linked RFIDs
        // regardless of whether they are in signup credentials
        // This ensures approved students appear in the Admin's Company Linked feature
        if ($request->has('status') && $request->status === 'linked_to_company') {
            // Show ALL linked RFIDs - no signup credentials filter
            $query->where('status', 'linked_to_company');
        } else {
            // For Registered RFIDs tab, only show those WITH actual RFID tags
            // (exclude pending registrations without tags)
            $query->whereNotNull('rfid_tag')->where('rfid_tag', '!=', '');
            
            // Filter by signup credentials
            $query->whereIn('student_id', $signupStudentIds);
            
            // Filter by status (if specified and not linked_to_company)
            if ($request->has('status')) {
                $query->where('status', $request->status);
            }
        }

        // Filter by company
        if ($request->has('company_id')) {
            $query->where('company_id', $request->company_id);
        }

        // Search by student name or RFID
        if ($request->has('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('student_name', 'like', "%{$search}%")
                  ->orWhere('student_id', 'like', "%{$search}%")
                  ->orWhere('rfid_tag', 'like', "%{$search}%");
            });
        }

        $registrations = $query->orderBy('created_at', 'desc')->paginate(20);

        return response()->json([
            'success' => true,
            'data' => $registrations,
        ]);
    }

    /**
     * Get students without RFID registration (API)
     * Only SignUpCredentials students
     */
    public function getStudentsWithoutRfid(Request $request)
    {
        $signupStudentIds = $this->getSignUpStudentIds();
        
        // Only exclude students who have an actual RFID tag assigned
        // Students with pending registrations (no tag yet) should still appear as unregistered
        $registeredStudentIds = RfidRegistration::where('status', '!=', 'inactive')
            ->whereNotNull('rfid_tag')
            ->where('rfid_tag', '!=', '')
            ->pluck('student_id')
            ->toArray();

        $query = User::whereIn('user_type', ['student', 'ojt', 'intern'])
            ->whereIn('student_id', $signupStudentIds) // Only SignUpCredentials students
            ->whereNotIn('student_id', $registeredStudentIds)
            ->whereNull('rfid_tag');

        // Search filter
        if ($request->has('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('student_id', 'like', "%{$search}%");
            });
        }

        $students = $query->orderBy('name')->paginate(20);

        return response()->json([
            'success' => true,
            'data' => $students,
        ]);
    }

    /**
     * Register a new RFID
     */
    public function registerRfid(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'user_id' => 'required|exists:users,id',
            'rfid_tag' => 'required|string|unique:rfid_registrations,rfid_tag',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'errors' => $validator->errors(),
            ], 422);
        }

        $user = User::find($request->user_id);
        
        if (!$user->student_id) {
            return response()->json([
                'success' => false,
                'message' => 'User does not have a valid student ID.',
            ], 422);
        }

        try {
            $registration = RfidRegistration::registerRfid(
                $user->id,
                $user->student_id,
                $user->name,
                $request->rfid_tag,
                auth()->id()
            );

            // Also update user's rfid_tag field
            $user->update(['rfid_tag' => $request->rfid_tag]);

            return response()->json([
                'success' => true,
                'message' => 'RFID registered successfully.',
                'data' => $registration->load(['user', 'company']),
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * Update RFID registration
     */
    public function updateRfid(Request $request, $id)
    {
        $registration = RfidRegistration::findOrFail($id);

        $validator = Validator::make($request->all(), [
            'rfid_tag' => 'sometimes|string|unique:rfid_registrations,rfid_tag,' . $id,
            'status' => 'sometimes|in:registered,linked_to_company,inactive',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'errors' => $validator->errors(),
            ], 422);
        }

        $updateData = [];
        
        if ($request->has('rfid_tag')) {
            $updateData['rfid_tag'] = $request->rfid_tag;
            
            // Update user's rfid_tag as well
            if ($registration->user) {
                $registration->user->update(['rfid_tag' => $request->rfid_tag]);
            }
        }

        if ($request->has('status')) {
            $updateData['status'] = $request->status;
        }

        $registration->update($updateData);

        return response()->json([
            'success' => true,
            'message' => 'RFID registration updated successfully.',
            'data' => $registration->load(['user', 'company']),
        ]);
    }

    /**
     * Delete RFID registration
     */
    public function deleteRfid($id)
    {
        $registration = RfidRegistration::findOrFail($id);

        // Remove RFID from user record
        if ($registration->user) {
            $registration->user->update(['rfid_tag' => null]);
        }

        // Remove RFID from company_interns if linked
        if ($registration->company_id) {
            CompanyIntern::where('student_id', $registration->student_id)
                ->where('company_id', $registration->company_id)
                ->update([
                    'rfid_tag' => null,
                    'rfid_registered_at' => null,
                ]);
        }

        $registration->delete();

        return response()->json([
            'success' => true,
            'message' => 'RFID registration deleted successfully.',
        ]);
    }

    /**
     * Link RFID to company manually
     */
    public function linkToCompany(Request $request, $id)
    {
        $registration = RfidRegistration::findOrFail($id);

        $validator = Validator::make($request->all(), [
            'company_id' => 'required|exists:companies,id',
            'application_id' => 'nullable|exists:company_applications,id',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'errors' => $validator->errors(),
            ], 422);
        }

        $company = Company::find($request->company_id);

        try {
            $registration->linkToCompany(
                $company->id,
                $company->name,
                $request->application_id
            );

            return response()->json([
                'success' => true,
                'message' => 'RFID linked to company successfully.',
                'data' => $registration->load(['user', 'company']),
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * Unlink RFID from company
     */
    public function unlinkFromCompany($id)
    {
        $registration = RfidRegistration::findOrFail($id);

        if (!$registration->isLinkedToCompany()) {
            return response()->json([
                'success' => false,
                'message' => 'RFID is not linked to any company.',
            ], 422);
        }

        $registration->unlinkFromCompany();

        return response()->json([
            'success' => true,
            'message' => 'RFID unlinked from company successfully.',
            'data' => $registration->load(['user', 'company']),
        ]);
    }

    /**
     * Get RFID registrations by company
     */
    public function getByCompany($companyId)
    {
        $company = Company::findOrFail($companyId);
        
        $registrations = RfidRegistration::with('user')
            ->where('company_id', $companyId)
            ->where('status', 'linked_to_company')
            ->orderBy('student_name')
            ->get();

        return response()->json([
            'success' => true,
            'company' => $company,
            'data' => $registrations,
            'count' => $registrations->count(),
        ]);
    }

    /**
     * Get sync status - Shows which students have RFID synced to their companies
     */
    public function getSyncStatus()
    {
        // Get all company interns with their RFID status
        $companyInterns = \App\Models\CompanyIntern::with(['user', 'company'])
            ->where('status', 'active')
            ->get();

        $syncData = [];
        $unsyncedCount = 0;

        foreach ($companyInterns as $intern) {
            $rfidRegistration = RfidRegistration::where('student_id', $intern->student_id)
                ->where('status', '!=', 'inactive')
                ->first();

            $isSynced = $rfidRegistration && 
                       $rfidRegistration->company_id == $intern->company_id &&
                       $rfidRegistration->rfid_tag === $intern->rfid_tag;

            if (!$isSynced) {
                $unsyncedCount++;
            }

            $syncData[] = [
                'intern_id' => $intern->id,
                'student_id' => $intern->student_id,
                'student_name' => $intern->student_name,
                'company_id' => $intern->company_id,
                'company_name' => $intern->company?->name,
                'intern_rfid' => $intern->rfid_tag,
                'registration_rfid' => $rfidRegistration?->rfid_tag,
                'registration_company_id' => $rfidRegistration?->company_id,
                'is_synced' => $isSynced,
                'status' => $rfidRegistration?->status ?? 'no_registration',
            ];
        }

        return response()->json([
            'success' => true,
            'total_interns' => $companyInterns->count(),
            'unsynced_count' => $unsyncedCount,
            'synced_count' => $companyInterns->count() - $unsyncedCount,
            'data' => $syncData,
        ]);
    }

    /**
     * Sync RFID registrations with company interns
     * This is called automatically when an application is accepted
     */
    public function syncWithApplication($applicationId)
    {
        $application = CompanyApplication::with(['user', 'company'])->find($applicationId);
        
        if (!$application) {
            return response()->json([
                'success' => false,
                'message' => 'Application not found.',
            ], 404);
        }

        if ($application->status !== 'accepted') {
            return response()->json([
                'success' => false,
                'message' => 'Application is not accepted yet.',
            ], 422);
        }

        try {
            RfidRegistration::syncWithCompanyInterns(
                $application->user->student_id,
                $application->company_id,
                $application->id
            );

            return response()->json([
                'success' => true,
                'message' => 'RFID synced with company successfully.',
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * Bulk sync all unsynced RFIDs
     */
    public function bulkSync()
    {
        // Get ALL active company interns that need syncing
        $companyInterns = \App\Models\CompanyIntern::with(['user', 'company'])
            ->where('status', 'active')
            ->get();

        \Log::info("Bulk sync started: Found {$companyInterns->count()} active company interns");

        $syncedCount = 0;
        $errors = [];
        $createdCount = 0;

        foreach ($companyInterns as $intern) {
            try {
                \Log::info("Processing intern: {$intern->student_id} ({$intern->student_name}), RFID: " . ($intern->rfid_tag ?? 'null') . ", Company: " . ($intern->company?->name ?? 'null'));
                
                // Find ANY active RFID registration for this student
                $rfidRegistration = RfidRegistration::where('student_id', $intern->student_id)
                    ->where('status', '!=', 'inactive')
                    ->first();

                \Log::info("Existing RfidRegistration: " . ($rfidRegistration ? 'Found (ID: ' . $rfidRegistration->id . ')' : 'Not found'));

                // If no RFID registration exists but intern has an RFID tag, CREATE one
                if (!$rfidRegistration && !empty($intern->rfid_tag)) {
                    \Log::info("Attempting to create RfidRegistration for student {$intern->student_id}");
                    
                    // Try multiple methods to find the user
                    $user = null;
                    
                    // Method 1: Via loaded relationship
                    if ($intern->user) {
                        $user = $intern->user;
                        \Log::info("Found user via relationship: {$user->id}");
                    }
                    
                    // Method 2: Via user_id if set
                    if (!$user && $intern->user_id) {
                        $user = User::find($intern->user_id);
                        if ($user) {
                            \Log::info("Found user via user_id: {$user->id}");
                        }
                    }
                    
                    // Method 3: Via student_id lookup
                    if (!$user) {
                        $user = User::where('student_id', $intern->student_id)->first();
                        if ($user) {
                            \Log::info("Found user via student_id lookup: {$user->id}");
                        }
                    }
                    
                    \Log::info("Final user lookup result: " . ($user ? "Found (ID: {$user->id})" : "Not found"));
                    
                    if ($user) {
                        try {
                            // Check if RFID tag already exists in another registration
                            $existingRfid = RfidRegistration::where('rfid_tag', $intern->rfid_tag)
                                ->where('student_id', '!=', $intern->student_id)
                                ->first();
                            
                            if ($existingRfid) {
                                \Log::warning("RFID tag {$intern->rfid_tag} already registered to student {$existingRfid->student_id}, updating that record instead");
                                // Update the existing record to link to this company
                                $existingRfid->update([
                                    'student_id' => $intern->student_id,
                                    'user_id' => $user->id,
                                    'student_name' => $intern->student_name,
                                    'company_id' => $intern->company_id,
                                    'company_name' => $intern->company?->name,
                                    'application_id' => $intern->application_id,
                                    'status' => 'linked_to_company',
                                ]);
                                $syncedCount++;
                                continue;
                            }
                            
                            // Check if application_id exists in company_applications table
                            $applicationId = null;
                            if ($intern->application_id) {
                                $appExists = \App\Models\CompanyApplication::where('id', $intern->application_id)->exists();
                                if ($appExists) {
                                    $applicationId = $intern->application_id;
                                } else {
                                    \Log::warning("Application ID {$intern->application_id} not found in company_applications, setting to null");
                                }
                            }
                            
                            $data = [
                                'user_id' => $user->id,
                                'student_id' => $intern->student_id,
                                'student_name' => $intern->student_name,
                                'rfid_tag' => $intern->rfid_tag,
                                'rfid_registered_at' => $intern->rfid_registered_at ?? now(),
                                'company_id' => $intern->company_id,
                                'company_name' => $intern->company?->name,
                                'application_id' => $applicationId, // Now validated
                                'status' => 'linked_to_company',
                                'metadata' => [
                                    'created_from_company_intern' => true,
                                    'created_at' => now()->toDateTimeString(),
                                    'linked_at' => now()->toDateTimeString(),
                                ],
                                'registered_by' => auth()->id(),
                            ];
                            \Log::info("Creating RfidRegistration with data: " . json_encode($data));
                            
                            $rfidRegistration = RfidRegistration::create($data);
                            
                            $createdCount++;
                            $syncedCount++;
                            \Log::info("SUCCESS: Created RfidRegistration ID {$rfidRegistration->id} for student {$intern->student_id}");
                            continue;
                        } catch (\Illuminate\Database\QueryException $qe) {
                            \Log::error("Database error creating RfidRegistration: " . $qe->getMessage());
                            \Log::error("SQL: " . $qe->getSql());
                            \Log::error("Bindings: " . json_encode($qe->getBindings()));
                            throw $qe;
                        }
                    } else {
                        $errors[] = [
                            'student_id' => $intern->student_id,
                            'student_name' => $intern->student_name,
                            'error' => 'No user found for this student - cannot create RFID registration',
                        ];
                        \Log::warning("No user found for student {$intern->student_id}");
                        continue;
                    }
                }

                if ($rfidRegistration) {
                    // Check if already correctly synced
                    $isAlreadySynced = $rfidRegistration->company_id === $intern->company_id && 
                                       $rfidRegistration->rfid_tag === $intern->rfid_tag;

                    if ($isAlreadySynced) {
                        \Log::info("Student {$intern->student_id} already synced, skipping");
                        continue;
                    }

                    \Log::info("Updating existing RfidRegistration for student {$intern->student_id}");
                    
                    // First, update CompanyIntern with the RFID tag if it's empty or different
                    if (empty($intern->rfid_tag) || $intern->rfid_tag !== $rfidRegistration->rfid_tag) {
                        $intern->registerRfid($rfidRegistration->rfid_tag);
                    }

                    // Link RFID registration to this company
                    if ($rfidRegistration->company_id !== $intern->company_id) {
                        // Validate application_id exists in company_applications before using it
                        $applicationId = null;
                        if ($intern->application_id) {
                            $appExists = \App\Models\CompanyApplication::where('id', $intern->application_id)->exists();
                            if ($appExists) {
                                $applicationId = $intern->application_id;
                            }
                        }
                        
                        $rfidRegistration->linkToCompany(
                            $intern->company_id,
                            $intern->company?->name,
                            $applicationId
                        );
                    }

                    $syncedCount++;
                    \Log::info("SUCCESS: Synced student {$intern->student_id}");
                } else {
                    // No RFID registration and intern has no RFID tag
                    $errors[] = [
                        'student_id' => $intern->student_id,
                        'student_name' => $intern->student_name,
                        'error' => 'No RFID tag assigned to this student',
                    ];
                    \Log::info("No RFID tag for student {$intern->student_id}");
                }
            } catch (\Exception $e) {
                $errorMsg = $e->getMessage();
                $errors[] = [
                    'student_id' => $intern->student_id,
                    'student_name' => $intern->student_name,
                    'error' => $errorMsg,
                ];
                \Log::error("ERROR for student {$intern->student_id}: " . $errorMsg);
                \Log::error("Stack trace: " . $e->getTraceAsString());
            }
        }

        \Log::info("Bulk sync completed: Created: {$createdCount}, Synced: {$syncedCount}, Errors: " . count($errors));

        return response()->json([
            'success' => true,
            'synced_count' => $syncedCount,
            'created_count' => $createdCount,
            'error_count' => count($errors),
            'errors' => $errors,
        ]);
    }

    /**
     * Get RFID registration statistics
     */
    public function getStatistics()
    {
        $stats = [
            'total_registrations' => RfidRegistration::count(),
            'registered_only' => RfidRegistration::registered()->count(),
            'linked_to_company' => RfidRegistration::linkedToCompany()->count(),
            'inactive' => RfidRegistration::where('status', 'inactive')->count(),
            
            'by_company' => RfidRegistration::linkedToCompany()
                ->selectRaw('company_id, company_name, count(*) as count')
                ->groupBy('company_id', 'company_name')
                ->orderByDesc('count')
                ->get(),

            'recent_registrations' => RfidRegistration::with(['user', 'company'])
                ->orderBy('created_at', 'desc')
                ->limit(5)
                ->get(),
        ];

        return response()->json([
            'success' => true,
            'data' => $stats,
        ]);
    }
}
