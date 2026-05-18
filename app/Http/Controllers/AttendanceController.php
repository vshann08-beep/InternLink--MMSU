<?php

namespace App\Http\Controllers;

use App\Models\AttendanceRecord;
use App\Models\Company;
use App\Models\CompanyApplication;
use App\Models\CompanyIntern;
use App\Models\RfidRegistration;
use App\Models\StudentEnrollment;
use App\Models\StudentProgress;
use App\Models\User;
use App\Services\FileStorageService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class AttendanceController extends Controller
{
    private $fileStorage;

    public function __construct(FileStorageService $fileStorage)
    {
        $this->fileStorage = $fileStorage;
    }

    /**
     * Check if the requesting user is authorized to view the specified student's data
     * Students can only view their own data; coordinators and admins can view any student's data
     */
    private function isAuthorizedStudent(Request $request, $requestedStudentId)
    {
        // Get the authenticated user's identifiers from session
        $sessionStudentId = $request->session()->get('student_id');
        $sessionUserId = $request->session()->get('user_id');
        $userRole = $request->session()->get('role');
        
        // Coordinators, HTI, and admins can view any student's data
        if (in_array($userRole, ['coordinator', 'hti', 'admin', 'attendance_officer'])) {
            return true;
        }
        
        // If no session, check auth guard
        if (!$sessionStudentId && !$sessionUserId) {
            $user = auth()->user();
            if ($user) {
                // Admins and coordinators can view any data
                if (in_array($user->role, ['coordinator', 'hti', 'admin', 'attendance_officer'])) {
                    return true;
                }
                // Students can only view their own data
                return $user->student_id === $requestedStudentId || 
                       $user->ojt_intern_id === $requestedStudentId ||
                       (string) $user->id === (string) $requestedStudentId;
            }
            return false;
        }
        
        // Students can only view their own data
        // Check if the requested student ID matches the session student ID
        if ($sessionStudentId === $requestedStudentId) {
            return true;
        }
        
        // Also check if the user ID matches (in case student_id is numeric user ID)
        if ($sessionUserId === $requestedStudentId) {
            return true;
        }
        
        // Check by looking up the user in the database
        if ($sessionUserId) {
            $user = User::find($sessionUserId);
            if ($user) {
                return $user->student_id === $requestedStudentId || 
                       $user->ojt_intern_id === $requestedStudentId;
            }
        }
        
        return false;
    }

    /**
     * Display the attendance dashboard (RFID Scanner Interface)
     * Handles both Attendance Officers and HTI Companies
     */
    public function dashboard(Request $request)
    {
        // Check if user is authenticated via session
        if (!$request->session()->get('attendance_authenticated', false)) {
            return redirect()->route('attendance.login')->with('error', 'Please log in first');
        }

        // Get role from session
        $role = $request->session()->get('attendance_role', 'attendance_officer');
        $today = now()->startOfDay();
        $tomorrow = now()->addDay()->startOfDay();

        // Handle HTI Company or Company User
        if (in_array($role, ['hti_company', 'hti_user'])) {
            $companyId = $request->session()->get('attendance_company_id');
            $companyCode = $request->session()->get('attendance_company_code');
            $companyName = $request->session()->get('attendance_company_name');
            $userName = $request->session()->get('attendance_name');
            $userEmail = $request->session()->get('attendance_email');

            // Build company user data
            $attendanceOfficer = [
                'id' => $request->session()->get('attendance_id'),
                'name' => $userName,
                'email' => $userEmail,
                'studentId' => $companyCode,
                'phone' => '',
                'department' => $companyName,
                'role' => $role,
                'isCompanyUser' => true,
                'companyId' => $companyId,
                'companyCode' => $companyCode,
            ];

            // Get company-specific attendance stats
            $companyStudentIds = CompanyIntern::where('company_id', $companyId)
                ->pluck('student_id')
                ->toArray();

            $checkIns = AttendanceRecord::where('type', 'check_in')
                ->whereBetween('recorded_at', [$today, $tomorrow])
                ->whereIn('student_id', $companyStudentIds)
                ->count();

            $checkOuts = AttendanceRecord::where('type', 'check_out')
                ->whereBetween('recorded_at', [$today, $tomorrow])
                ->whereIn('student_id', $companyStudentIds)
                ->count();

            $todayStats = [
                'check_ins' => $checkIns,
                'check_outs' => $checkOuts,
                'currently_working' => max(0, $checkIns - $checkOuts),
                'total_interns' => count($companyStudentIds),
            ];

            // Get recent scans for this company's interns only
            $recentScans = AttendanceRecord::whereBetween('recorded_at', [$today, $tomorrow])
                ->whereIn('student_id', $companyStudentIds)
                ->orderBy('recorded_at', 'desc')
                ->take(10)
                ->get()
                ->map(function ($record) {
                    return [
                        'id' => $record->id,
                        'student_name' => $record->student_name,
                        'student_id' => $record->student_id,
                        'type' => $record->type,
                        'time' => $record->formatted_time,
                        'date' => $record->formatted_date,
                    ];
                });
        } else {
            // Handle Attendance Officer (default)
            $officerId = $request->session()->get('attendance_id');
            $user = User::where('id', $officerId)
                        ->where('role', 'attendance_officer')
                        ->first();

            $attendanceOfficer = [
                'id' => $officerId,
                'name' => $user?->name ?? $request->session()->get('attendance_name', 'Attendance Officer'),
                'email' => $user?->email ?? $request->session()->get('attendance_email', ''),
                'studentId' => $user?->student_id ?? 'ATT-2026-001',
                'phone' => $user?->phone ?? '',
                'department' => $user?->department ?? 'Administration',
                'role' => 'attendance_officer',
                'isCompanyUser' => false,
            ];

            $checkIns = AttendanceRecord::where('type', 'check_in')
                ->whereBetween('recorded_at', [$today, $tomorrow])
                ->count();

            $checkOuts = AttendanceRecord::where('type', 'check_out')
                ->whereBetween('recorded_at', [$today, $tomorrow])
                ->count();

            $todayStats = [
                'check_ins' => $checkIns,
                'check_outs' => $checkOuts,
                'currently_working' => max(0, $checkIns - $checkOuts),
            ];

            $recentScans = AttendanceRecord::whereBetween('recorded_at', [$today, $tomorrow])
                ->orderBy('recorded_at', 'desc')
                ->take(10)
                ->get()
                ->map(function ($record) {
                    return [
                        'id' => $record->id,
                        'student_name' => $record->student_name,
                        'student_id' => $record->student_id,
                        'type' => $record->type,
                        'time' => $record->formatted_time,
                        'date' => $record->formatted_date,
                    ];
                });
        }

        return view('dashboards.rfid-attendance', compact('attendanceOfficer', 'todayStats', 'recentScans'));
    }

    /**
     * Display the company-specific RFID attendance dashboard
     * Each HTI company has a unique URL: /attendance/dashboard/company/{company_code}
     */
    public function companyDashboard(Request $request, $companyCode)
    {
        // Check authentication
        if (!$request->session()->get('attendance_authenticated', false)) {
            return redirect()->route('attendance.login')->with('error', 'Please log in first');
        }

        // Verify this is a company user
        $userRole = $request->session()->get('attendance_role');
        if (!in_array($userRole, ['hti_company', 'hti_user'])) {
            return redirect()->route('attendance.dashboard')
                ->with('error', 'Access denied. Company dashboard restricted.');
        }

        // Verify company code matches session
        $sessionCompanyCode = $request->session()->get('attendance_company_code');
        if ($sessionCompanyCode !== $companyCode) {
            Log::warning('Company code mismatch in RFID dashboard', [
                'requested' => $companyCode,
                'session' => $sessionCompanyCode,
            ]);
            return redirect()->route('attendance.dashboard.company', ['companyCode' => $sessionCompanyCode])
                ->with('error', 'Redirected to your company dashboard.');
        }

        // Get company data
        $companyId = $request->session()->get('attendance_company_id');
        $companyName = $request->session()->get('attendance_company_name');
        $userName = $request->session()->get('attendance_name');
        $userEmail = $request->session()->get('attendance_email');

        // Build company user data
        $companyUser = [
            'id' => $request->session()->get('attendance_id'),
            'name' => $userName,
            'email' => $userEmail,
            'role' => $userRole,
            'company_id' => $companyId,
            'company_code' => $companyCode,
            'company_name' => $companyName,
        ];

        // Get today's date range
        $today = now()->startOfDay();
        $tomorrow = now()->addDay()->startOfDay();

        // Get company-specific attendance stats (only for this company's interns)
        $companyStudentIds = CompanyIntern::where('company_id', $companyId)
            ->pluck('student_id')
            ->toArray();

        $checkIns = AttendanceRecord::where('type', 'check_in')
            ->whereBetween('recorded_at', [$today, $tomorrow])
            ->whereIn('student_id', $companyStudentIds)
            ->count();

        $checkOuts = AttendanceRecord::where('type', 'check_out')
            ->whereBetween('recorded_at', [$today, $tomorrow])
            ->whereIn('student_id', $companyStudentIds)
            ->count();

        $todayStats = [
            'check_ins' => $checkIns,
            'check_outs' => $checkOuts,
            'currently_working' => max(0, $checkIns - $checkOuts),
            'total_interns' => count($companyStudentIds),
        ];

        // Get recent scans for this company's interns only
        $recentScans = AttendanceRecord::whereBetween('recorded_at', [$today, $tomorrow])
            ->whereIn('student_id', $companyStudentIds)
            ->orderBy('recorded_at', 'desc')
            ->take(10)
            ->get()
            ->map(function ($record) {
                return [
                    'id' => $record->id,
                    'student_name' => $record->student_name,
                    'student_id' => $record->student_id,
                    'type' => $record->type,
                    'time' => $record->formatted_time,
                    'date' => $record->formatted_date,
                ];
            });

        // Log access for audit
        Log::info('Company RFID dashboard accessed', [
            'company_code' => $companyCode,
            'company_name' => $companyName,
            'user' => $userName,
            'ip' => $request->ip(),
        ]);

        // Convert companyUser format to attendanceOfficer format for the new view
        $attendanceOfficer = [
            'id' => $companyUser['id'],
            'name' => $companyUser['name'],
            'email' => $companyUser['email'] ?? '',
            'studentId' => $companyCode,
            'phone' => '',
            'department' => $companyUser['company_name'],
            'role' => $companyUser['role'],
            'isCompanyUser' => true,
            'companyId' => $companyUser['company_id'],
            'companyCode' => $companyCode,
        ];

        return view('dashboards.rfid-attendance', compact('attendanceOfficer', 'todayStats', 'recentScans'));
    }

    /**
     * HTI RFID Attendance - Dedicated route for HTI companies
     * Accessible via /hti/attendance for direct RFID scanner access
     */
    public function htiAttendance(Request $request)
    {
        // Check if user is authenticated via HTI session or attendance session
        $htiAuthenticated = $request->session()->get('hti_authenticated', false);
        $attendanceAuthenticated = $request->session()->get('attendance_authenticated', false);

        if (!$htiAuthenticated && !$attendanceAuthenticated) {
            return redirect()->route('attendance.login')
                ->with('error', 'Please log in to access the RFID Attendance System.');
        }

        // Get company data from either session
        $companyId = $request->session()->get('hti_company_id') ?? $request->session()->get('attendance_company_id');
        $companyCode = $request->session()->get('hti_code') ?? $request->session()->get('hti_company_code') ?? $request->session()->get('attendance_company_code');
        $companyName = $request->session()->get('hti_company_name') ?? $request->session()->get('attendance_company_name');
        $userName = $request->session()->get('hti_name') ?? $request->session()->get('attendance_name');
        $userEmail = $request->session()->get('hti_email') ?? $request->session()->get('attendance_email');

        // Ensure we have company data
        if (!$companyId || !$companyCode) {
            return redirect()->route('hti.dashboard')
                ->with('error', 'Company information not found. Please log in again.');
        }

        // Build attendance officer data for HTI
        $attendanceOfficer = [
            'id' => $request->session()->get('hti_id') ?? $request->session()->get('attendance_id'),
            'name' => $userName ?? 'HTI User',
            'email' => $userEmail ?? '',
            'studentId' => $companyCode,
            'phone' => '',
            'department' => $companyName ?? 'HTI Company',
            'role' => 'hti_company',
            'isCompanyUser' => true,
            'companyId' => $companyId,
            'companyCode' => $companyCode,
        ];

        // Get today's date range
        $today = now()->startOfDay();
        $tomorrow = now()->addDay()->startOfDay();

        // Get company-specific attendance stats (only for this company's interns)
        $companyStudentIds = CompanyIntern::where('company_id', $companyId)
            ->pluck('student_id')
            ->toArray();

        $checkIns = AttendanceRecord::where('type', 'check_in')
            ->whereBetween('recorded_at', [$today, $tomorrow])
            ->whereIn('student_id', $companyStudentIds)
            ->count();

        $checkOuts = AttendanceRecord::where('type', 'check_out')
            ->whereBetween('recorded_at', [$today, $tomorrow])
            ->whereIn('student_id', $companyStudentIds)
            ->count();

        $todayStats = [
            'check_ins' => $checkIns,
            'check_outs' => $checkOuts,
            'currently_working' => max(0, $checkIns - $checkOuts),
            'total_interns' => count($companyStudentIds),
        ];

        // Get recent scans for this company's interns only
        $recentScans = AttendanceRecord::whereBetween('recorded_at', [$today, $tomorrow])
            ->whereIn('student_id', $companyStudentIds)
            ->orderBy('recorded_at', 'desc')
            ->take(10)
            ->get()
            ->map(function ($record) {
                return [
                    'id' => $record->id,
                    'student_name' => $record->student_name,
                    'student_id' => $record->student_id,
                    'type' => $record->type,
                    'time' => $record->formatted_time,
                    'date' => $record->formatted_date,
                ];
            });

        // Log access for audit
        Log::info('HTI RFID Attendance accessed', [
            'company_code' => $companyCode,
            'company_name' => $companyName,
            'user' => $userName,
            'ip' => $request->ip(),
        ]);

        return view('dashboards.rfid-attendance', compact('attendanceOfficer', 'todayStats', 'recentScans'));
    }

    public function scanRfid(Request $request)
    {
        $rfidTag = $request->input('rfid_tag');
        $type = $request->input('type');
        $isManualEntry = false;
        $manualStudentId = null;

        // Check if this is a manual entry (format: MANUAL-student_id)
        if (str_starts_with($rfidTag, 'MANUAL-')) {
            $isManualEntry = true;
            $manualStudentId = substr($rfidTag, 7); // Remove 'MANUAL-' prefix
            Log::info('[RFID] Manual entry detected', ['student_id' => $manualStudentId]);
        }

        Log::info('[RFID] Scan initiated', [
            'rfid_tag' => $rfidTag,
            'type' => $type,
            'is_manual' => $isManualEntry,
            'ip' => $request->ip(),
        ]);

        // Manual validation
        if (empty($rfidTag)) {
            Log::warning('[RFID] Missing RFID tag');
            return response()->json([
                'success' => false,
                'message' => 'RFID tag is required.',
            ], 422);
        }

        if (!in_array($type, ['check_in', 'check_out'])) {
            Log::warning('[RFID] Invalid type', ['type' => $type]);
            return response()->json([
                'success' => false,
                'message' => 'Invalid scan type.',
            ], 422);
        }

        try {
            $student = null;
            $rfidSource = null;
            $actualRfidTag = $rfidTag; // Will be updated for manual entries

            // Handle manual entry - look up student by student_id and get their RFID
            if ($isManualEntry) {
                // Find student by student_id
                $student = User::where('student_id', $manualStudentId)
                    ->orWhere('id', $manualStudentId)
                    ->first();

                if ($student) {
                    Log::info('[RFID] Found student by manual student_id', [
                        'student_id' => $manualStudentId,
                        'user_id' => $student->id,
                    ]);

                    // Get the actual RFID tag from RfidRegistration
                    // Try student_id first, then user_id as fallback
                    $rfidRegistration = RfidRegistration::where('student_id', $student->student_id)
                        ->where('status', '!=', 'inactive')
                        ->first();

                    if (!$rfidRegistration && $student->id) {
                        $rfidRegistration = RfidRegistration::where('user_id', $student->id)
                            ->where('status', '!=', 'inactive')
                            ->first();
                    }

                    if ($rfidRegistration) {
                        $actualRfidTag = $rfidRegistration->rfid_tag;
                        $rfidSource = 'rfid_registration';
                        Log::info('[RFID] Found RFID registration for manual entry', [
                            'rfid_tag' => $actualRfidTag,
                            'student_id' => $student->student_id,
                            'user_id' => $student->id,
                        ]);
                    } elseif ($student->rfid_tag) {
                        $actualRfidTag = $student->rfid_tag;
                        $rfidSource = 'user';
                        Log::info('[RFID] Found RFID on user record for manual entry', [
                            'rfid_tag' => $actualRfidTag,
                        ]);
                    } else {
                        Log::warning('[RFID] Student found but no RFID registered', [
                            'student_id' => $manualStudentId,
                        ]);
                        return response()->json([
                            'success' => false,
                            'message' => 'RFID tag not registered. Please contact your coordinator.',
                        ], 404);
                    }
                } else {
                    Log::warning('[RFID] Student not found for manual entry', [
                        'student_id' => $manualStudentId,
                    ]);
                    return response()->json([
                        'success' => false,
                        'message' => 'Student not found. Please check the Student ID.',
                    ], 404);
                }
            } else {
                // Normal RFID scan - check multiple sources
                // 1. First check User model (traditional location)
                $student = User::where('rfid_tag', $rfidTag)->first();
                if ($student) {
                    $rfidSource = 'user';
                    Log::info('[RFID] Found student via User.rfid_tag', ['rfid_tag' => $rfidTag]);
                }

                // 2. If not found, check CompanyIntern model (RFID linked to company)
                if (!$student) {
                    $companyIntern = CompanyIntern::where('rfid_tag', $rfidTag)
                        ->where('status', 'active')
                        ->first();
                    if ($companyIntern && $companyIntern->user) {
                        $student = $companyIntern->user;
                        $rfidSource = 'company_intern';
                        Log::info('[RFID] Found student via CompanyIntern.rfid_tag', [
                            'rfid_tag' => $rfidTag,
                            'company_id' => $companyIntern->company_id,
                        ]);
                    }
                }

                // 3. If still not found, check RfidRegistration model
                if (!$student) {
                    $rfidRegistration = RfidRegistration::where('rfid_tag', $rfidTag)
                        ->where('status', '!=', 'inactive')
                        ->first();
                    if ($rfidRegistration && $rfidRegistration->user) {
                        $student = $rfidRegistration->user;
                        $rfidSource = 'rfid_registration';
                        Log::info('[RFID] Found student via RfidRegistration', [
                            'rfid_tag' => $rfidTag,
                            'company_id' => $rfidRegistration->company_id,
                        ]);
                    }
                }
            }

            if (!$student) {
                Log::warning('[RFID] RFID not found in any source', ['rfid_tag' => $rfidTag]);
                return response()->json([
                    'success' => false,
                    'message' => 'RFID tag not registered. Please contact your coordinator.',
                ], 404);
            }

            Log::info('[RFID] Student found', [
                'student_id' => $student->id,
                'name' => $student->name,
                'is_active' => $student->is_active,
            ]);

            // Check if student is active
            if (!$student->is_active) {
                return response()->json([
                    'success' => false,
                    'message' => 'Student account is inactive. Please contact your coordinator.',
                ], 403);
            }

            // COMPANY RESTRICTION: Get the scanner's company from session
            $scannerCompanyId = $request->session()->get('hti_company_id') 
                ?? $request->session()->get('attendance_company_id')
                ?? $request->input('company_id'); // Fallback for API calls

            // Get student's assigned company
            $studentCompanyIntern = CompanyIntern::where('user_id', $student->id)
                ->where('status', 'active')
                ->with('company')
                ->first();

            $studentCompanyId = null;
            $studentCompanyName = null;

            if ($studentCompanyIntern) {
                $studentCompanyId = $studentCompanyIntern->company_id;
                $studentCompanyName = $studentCompanyIntern->company?->name;
            } else {
                // Check CompanyApplication as fallback
                $studentApplication = CompanyApplication::where('user_id', $student->id)
                    ->where('status', 'accepted')
                    ->with('company')
                    ->first();
                
                if ($studentApplication) {
                    $studentCompanyId = $studentApplication->company_id;
                    $studentCompanyName = $studentApplication->company?->name;
                }
            }

            // Validate that scanner's company matches student's assigned company
            if ($scannerCompanyId && $studentCompanyId && $scannerCompanyId != $studentCompanyId) {
                $scannerCompany = Company::find($scannerCompanyId);
                Log::warning('[RFID] Company mismatch - scan rejected', [
                    'student_id' => $student->id,
                    'student_name' => $student->name,
                    'student_company_id' => $studentCompanyId,
                    'student_company_name' => $studentCompanyName,
                    'scanner_company_id' => $scannerCompanyId,
                    'scanner_company_name' => $scannerCompany?->name,
                ]);

                return response()->json([
                    'success' => false,
                    'message' => "Access denied. This student is assigned to '{$studentCompanyName}' and cannot scan at this location.",
                    'data' => [
                        'student_company_id' => $studentCompanyId,
                        'student_company_name' => $studentCompanyName,
                        'scanner_company_id' => $scannerCompanyId,
                    ]
                ], 403);
            }

            // AM/PM Period Restriction Check
            // Only apply for HTI companies that have enabled this feature
            $scannerCompanyId = $request->session()->get('hti_company_id') 
                ?? $request->session()->get('attendance_company_id');
            
            $periodCheck = $this->checkAmPmPeriodRestriction($scannerCompanyId, $type);
            
            if (!$periodCheck['allowed']) {
                Log::warning('[RFID] AM/PM period restriction - scan rejected', [
                    'student_id' => $student->id,
                    'type' => $type,
                    'reason' => $periodCheck['reason'],
                    'company_id' => $scannerCompanyId,
                ]);
                
                return response()->json([
                    'success' => false,
                    'message' => $periodCheck['reason'],
                    'data' => [
                        'restriction_type' => 'am_pm_period',
                        'current_period' => $periodCheck['current_period'],
                        'am_period' => $periodCheck['am_period'] ?? null,
                        'pm_period' => $periodCheck['pm_period'] ?? null,
                    ],
                ], 403);
            }

            // SHIFT TYPE RESTRICTION: Check if student is scanning during their assigned shift
            $shiftCheck = $this->checkShiftTypeRestriction($student);
            
            if (!$shiftCheck['allowed']) {
                Log::warning('[RFID] Shift type restriction - scan rejected', [
                    'student_id' => $student->id,
                    'student_name' => $student->name,
                    'assigned_shift' => $shiftCheck['assigned_shift'],
                    'current_time' => $shiftCheck['current_time'],
                    'reason' => $shiftCheck['reason'],
                ]);
                
                return response()->json([
                    'success' => false,
                    'message' => $shiftCheck['reason'],
                    'data' => [
                        'restriction_type' => 'shift_type',
                        'assigned_shift' => $shiftCheck['assigned_shift'],
                        'current_time' => $shiftCheck['current_time'],
                        'shift_start' => $shiftCheck['shift_start'],
                        'shift_end' => $shiftCheck['shift_end'],
                    ],
                ], 403);
            }

            $today = now()->startOfDay();
            $now = now();
            
            // Get the most recent attendance record for today
            $lastRecord = AttendanceRecord::where('rfid_tag', $actualRfidTag)
                ->whereDate('recorded_at', $today)
                ->orderBy('recorded_at', 'desc')
                ->first();
            
            Log::info('[RFID] Last record check', [
                'has_last_record' => !!$lastRecord,
                'last_type' => $lastRecord?->type,
            ]);
            
            // REMOVED: Restriction that prevented multiple scans
            // Students can now scan anytime they want - unlimited check-ins and check-outs
            // All scans are recorded and visible in HTI Attendance Menu

            // Find student's active company intern record
            $companyIntern = CompanyIntern::where('user_id', $student->id)
                ->where('status', 'active')
                ->with('company')
                ->first();
            
            Log::info('[RFID] Company intern lookup', [
                'found' => !!$companyIntern,
                'company_id' => $companyIntern?->company_id,
            ]);
            
            // Initialize company and shift variables
            $companyId = null;
            $companyName = null;
            $shiftType = 'day';
            $shiftStartTime = '08:00';
            $shiftEndTime = '17:00';
            $requiredDailyHours = 8.0;
            
            if ($companyIntern) {
                $companyId = $companyIntern->company_id;
                $companyName = $companyIntern->company?->name;
                $shiftType = $companyIntern->shift_type ?? 'day';
                $shiftStartTime = $companyIntern->shift_start_time?->format('H:i') ?? '08:00';
                $shiftEndTime = $companyIntern->shift_end_time?->format('H:i') ?? '17:00';
                $requiredDailyHours = $companyIntern->required_daily_hours ?? 8.0;
            } else {
                // Fallback to CompanyApplication
                $companyApplication = CompanyApplication::where('user_id', $student->id)
                    ->where('status', 'accepted')
                    ->with('company')
                    ->first();
                    
                if ($companyApplication) {
                    $companyId = $companyApplication->company_id;
                    $companyName = $companyApplication->company?->name;
                }
            }

            // Calculate hours worked if checking out
            $hoursWorkedToday = null;
            $statusLabel = null;
            $statusDetails = null;
            
            if ($type === 'check_out') {
                Log::info('[RFID] Processing check_out - looking for last check_in');
                
                // Find the most recent check-in record for today to calculate hours
                $lastCheckIn = AttendanceRecord::where('rfid_tag', $actualRfidTag)
                    ->where('type', 'check_in')
                    ->whereDate('recorded_at', $today)
                    ->orderBy('recorded_at', 'desc')
                    ->first();
                
                Log::info('[RFID] Last check_in search result', [
                    'found' => !!$lastCheckIn,
                    'rfid_tag' => $rfidTag,
                    'today' => $today->toDateString(),
                ]);
                
                if ($lastCheckIn) {
                    $checkInTime = $lastCheckIn->recorded_at;
                    // Ensure hours worked is never negative (can happen due to timezone issues)
                    $hoursWorkedToday = max(0, $now->diffInMinutes($checkInTime) / 60);
                    
                    Log::info('[RFID] Calculated hours worked', [
                        'hours' => $hoursWorkedToday,
                        'required' => $requiredDailyHours,
                        'check_in_time' => $checkInTime,
                        'check_out_time' => $now,
                        'has_company_intern' => !!$companyIntern,
                    ]);
                    
                    // Calculate undertime/overtime based on shift schedule
                    if ($companyIntern) {
                        $undertime = $companyIntern->calculateUndertime($hoursWorkedToday);
                        $overtime = $companyIntern->calculateOvertime($hoursWorkedToday);
                        
                        Log::info('[RFID] Undertime/overtime calculation', [
                            'is_undertime' => $undertime['is_undertime'] ?? false,
                            'is_overtime' => $overtime['is_overtime'] ?? false,
                        ]);
                        
                        if ($undertime['is_undertime']) {
                            $statusLabel = 'undertime';
                            $statusDetails = [
                                'hours_short' => $undertime['hours_short'],
                                'required_hours' => $undertime['required_hours'],
                            ];
                        } elseif ($overtime['is_overtime']) {
                            $statusLabel = 'overtime';
                            $statusDetails = [
                                'hours_excess' => $overtime['hours_excess'],
                                'required_hours' => $overtime['required_hours'],
                            ];
                        } else {
                            $statusLabel = 'complete';
                        }
                    } else {
                        // No company intern record - still set a default status
                        if ($hoursWorkedToday < $requiredDailyHours) {
                            $statusLabel = 'undertime';
                            $statusDetails = [
                                'hours_short' => round($requiredDailyHours - $hoursWorkedToday, 2),
                                'required_hours' => $requiredDailyHours,
                            ];
                        } elseif ($hoursWorkedToday > $requiredDailyHours) {
                            $statusLabel = 'overtime';
                            $statusDetails = [
                                'hours_excess' => round($hoursWorkedToday - $requiredDailyHours, 2),
                                'required_hours' => $requiredDailyHours,
                            ];
                        } else {
                            $statusLabel = 'complete';
                        }
                        Log::info('[RFID] Status calculated without company intern', [
                            'status' => $statusLabel,
                        ]);
                    }
                } else {
                    Log::warning('[RFID] No check_in found for today - cannot calculate hours', [
                        'rfid_tag' => $rfidTag,
                        'today' => $today->toDateString(),
                    ]);
                }
            }

            // DUPLICATE DETECTION: Check for existing records today
            $existingCheckIn = AttendanceRecord::where('rfid_tag', $actualRfidTag)
                ->where('type', 'check_in')
                ->whereDate('recorded_at', $today)
                ->first();
            
            $existingCheckOut = AttendanceRecord::where('rfid_tag', $actualRfidTag)
                ->where('type', 'check_out')
                ->whereDate('recorded_at', $today)
                ->orderBy('recorded_at', 'desc')
                ->first();

            // For check_in: Skip if already exists (only first check_in is recorded)
            if ($type === 'check_in' && $existingCheckIn) {
                Log::info('[RFID] Duplicate check_in detected - skipping', [
                    'student_id' => $student->student_id ?? $student->id,
                    'existing_check_in' => $existingCheckIn->recorded_at->toDateTimeString(),
                ]);
                
                return response()->json([
                    'success' => true,
                    'message' => 'First check-in already recorded at ' . $existingCheckIn->recorded_at->format('g:i A'),
                    'data' => [
                        'id' => $existingCheckIn->id,
                        'student_name' => $student->name,
                        'student_id' => $student->student_id ?? $student->id,
                        'type' => 'check_in',
                        'time' => $existingCheckIn->formatted_time,
                        'date' => $existingCheckIn->formatted_date,
                        'profile_picture' => $student->profile_picture ?? null,
                        'department' => $student->department ?? null,
                        'course' => $student->course ?? null,
                        'year_section' => $student->year_section ?? null,
                        'email' => $student->email,
                        'company_name' => $companyName,
                        'company_id' => $companyId,
                        'hours_worked' => null,
                        'status_label' => null,
                        'status_details' => null,
                        'shift_type' => $shiftType,
                        'required_hours' => $requiredDailyHours,
                        'is_duplicate' => true,
                        'first_check_in_time' => $existingCheckIn->recorded_at->format('g:i A'),
                    ],
                ], 200);
            }

            // For check_out: Update existing or create new (last check_out is recorded)
            if ($type === 'check_out' && $existingCheckOut) {
                Log::info('[RFID] Updating existing check_out to latest time', [
                    'student_id' => $student->student_id ?? $student->id,
                    'old_time' => $existingCheckOut->recorded_at->toDateTimeString(),
                    'new_time' => $now->toDateTimeString(),
                ]);
                
                // Update the existing check_out record with new time
                $existingCheckOut->update([
                    'recorded_at' => $now,
                    'hours_worked' => $hoursWorkedToday,
                    'status_label' => $statusLabel,
                    'status_details' => $statusDetails ? json_encode($statusDetails) : null,
                    'recorded_by' => $request->session()->get('attendance_name', 'System'),
                ]);
                
                $record = $existingCheckOut->fresh();
                $isUpdated = true;
            } else {
                // Create new record (first check_out or any check_in that passed the duplicate check)
                Log::info('[RFID] Creating attendance record', [
                    'student_id' => $student->student_id ?? $student->id,
                    'company_id' => $companyId,
                    'type' => $type,
                ]);

                $record = AttendanceRecord::create([
                    'student_id' => $student->student_id ?? $student->id,
                    'student_name' => $student->name,
                    'student_email' => $student->email,
                    'rfid_tag' => $actualRfidTag,
                    'type' => $type,
                    'recorded_at' => $now,
                    'recorded_by' => $request->session()->get('attendance_name', 'System'),
                    'recorded_by_role' => 'attendance_officer',
                    'device_id' => $request->input('device_id'),
                    'location' => $request->input('location'),
                    'latitude' => $request->input('latitude'),
                    'longitude' => $request->input('longitude'),
                    'company_id' => $companyId,
                    'company_name' => $companyName,
                    'shift_type' => $shiftType,
                    'shift_start_time' => $shiftStartTime,
                    'shift_end_time' => $shiftEndTime,
                    'required_daily_hours' => $requiredDailyHours,
                    'hours_worked' => $hoursWorkedToday,
                    'status_label' => $statusLabel,
                    'status_details' => $statusDetails ? json_encode($statusDetails) : null,
                ]);
                
                $isUpdated = false;
            }

            Log::info('[RFID] Attendance recorded successfully', [
                'record_id' => $record->id,
                'student_id' => $student->student_id ?? $student->id,
                'type' => $type,
                'hours_worked' => $hoursWorkedToday,
                'status_label' => $statusLabel,
            ]);

            // Build response message based on whether record was updated or created
            $message = $isUpdated 
                ? "Updated check-out time to {$record->formatted_time}"
                : "Successfully recorded {$this->getActionText($type)}";
            
            $responseData = [
                'success' => true,
                'message' => $message,
                'data' => [
                    'id' => $record->id,
                    'student_name' => $student->name,
                    'student_id' => $student->student_id ?? $student->id,
                    'type' => $type,
                    'time' => $record->formatted_time,
                    'date' => $record->formatted_date,
                    'profile_picture' => $student->profile_picture ?? null,
                    'department' => $student->department ?? null,
                    'course' => $student->course ?? null,
                    'year_section' => $student->year_section ?? null,
                    'email' => $student->email,
                    'company_name' => $companyName,
                    'company_id' => $companyId,
                    'hours_worked' => $hoursWorkedToday ? round($hoursWorkedToday, 2) : null,
                    'status_label' => $statusLabel,
                    'status_details' => $statusDetails,
                    'shift_type' => $shiftType,
                    'required_hours' => $requiredDailyHours,
                    'is_updated' => $isUpdated ?? false,
                ],
            ];

            Log::info('[RFID] Sending response', [
                'success' => true,
                'type' => $type,
                'has_hours_worked' => $hoursWorkedToday !== null,
                'has_status_label' => $statusLabel !== null,
            ]);

            return response()->json($responseData);

        } catch (\Exception $e) {
            Log::error('[RFID] Exception during scan', [
                'rfid_tag' => $rfidTag ?? 'unknown',
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'trace' => $e->getTraceAsString(),
            ]);
            
            return response()->json([
                'success' => false,
                'message' => 'Failed to record attendance: ' . $e->getMessage(),
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /**
     * Get today's attendance statistics
     */
    public function getTodayStats()
    {
        try {
            $today = now()->startOfDay();
            $tomorrow = now()->addDay()->startOfDay();

            $checkIns = AttendanceRecord::where('type', 'check_in')
                ->whereBetween('recorded_at', [$today, $tomorrow])
                ->count();

            $checkOuts = AttendanceRecord::where('type', 'check_out')
                ->whereBetween('recorded_at', [$today, $tomorrow])
                ->count();

            $currentlyWorking = $checkIns - $checkOuts;

            $stats = [
                'check_ins' => $checkIns,
                'check_outs' => $checkOuts,
                'currently_working' => max(0, $currentlyWorking),
            ];

            return response()->json($stats);
        } catch (\Exception $e) {
            Log::error('Error getting today stats: ' . $e->getMessage());
            return response()->json([
                'check_ins' => 0,
                'check_outs' => 0,
                'currently_working' => 0,
            ]);
        }
    }

    /**
     * Get recent scans for today
     */
    public function getRecentScans($limit = 10)
    {
        try {
            $today = now()->startOfDay();
            $tomorrow = now()->addDay()->startOfDay();

            $records = AttendanceRecord::whereBetween('recorded_at', [$today, $tomorrow])
                ->orderBy('recorded_at', 'desc')
                ->take($limit)
                ->get()
                ->map(function ($record) {
                    return [
                        'id' => $record->id,
                        'student_name' => $record->student_name,
                        'student_id' => $record->student_id,
                        'type' => $record->type,
                        'time' => $record->formatted_time,
                        'date' => $record->formatted_date,
                    ];
                });

            return response()->json($records);
        } catch (\Exception $e) {
            Log::error('Error getting recent scans: ' . $e->getMessage());
            return response()->json([]);
        }
    }

    /**
     * Get student attendance history
     * Secured: Students can only view their own records
     */
    public function getStudentAttendance(Request $request, $studentId)
    {
        try {
            // Authorization check: Students can only view their own records
            if (!$this->isAuthorizedStudent($request, $studentId)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized - You can only view your own attendance records',
                ], 403);
            }
            
            $records = AttendanceRecord::forStudent($studentId)
                ->orderBy('recorded_at', 'desc')
                ->get();

            return response()->json([
                'success' => true,
                'data' => $records->map(function ($record) {
                    return [
                        'id' => $record->id,
                        'type' => $record->type,
                        'date' => $record->formatted_date,
                        'time' => $record->formatted_time,
                        'recorded_at' => $record->recorded_at->toIso8601String(),
                        'formatted_time' => $record->formatted_time,
                        'formatted_date' => $record->formatted_date,
                        'location' => $record->location,
                        'recorded_by' => $record->recorded_by,
                    ];
                }),
            ]);
        } catch (\Exception $e) {
            \Log::error('Error fetching student attendance: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch attendance records',
            ], 500);
        }
    }

    /**
     * Get student progress
     * Secured: Students can only view their own progress
     */
    public function getStudentProgress(Request $request, $studentId)
    {
        try {
            // Authorization check: Students can only view their own progress
            if (!$this->isAuthorizedStudent($request, $studentId)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized - You can only view your own progress',
                ], 403);
            }
            
            // Find the user first
            $user = User::where('student_id', $studentId)->first();
            
            // Get or create progress record
            $progress = StudentProgress::where('student_id', $studentId)->first();

            if (!$progress) {
                // Return default values if no progress record exists
                $defaultRequiredHours = $user?->required_hours ?? 486;
                return response()->json([
                    'success' => true,
                    'data' => [
                        'student_id' => $studentId,
                        'student_name' => $user?->name ?? 'Unknown',
                        'total_hours_worked' => 0,
                        'hours_required' => $defaultRequiredHours,
                        'remaining_hours' => $defaultRequiredHours,
                        'days_present' => 0,
                        'completion_percentage' => 0,
                        'status' => 'not_started',
                        'start_date' => null,
                        'end_date' => null,
                    ],
                ]);
            }

            // Sync with user's required_hours for real-time updates from coordinator
            if ($user && $user->required_hours != $progress->hours_required) {
                $progress->hours_required = $user->required_hours;
                $progress->calculateCompletionPercentage();
                $progress->save();
            }

            return response()->json([
                'success' => true,
                'data' => [
                    'student_id' => $progress->student_id,
                    'student_name' => $progress->student_name,
                    'total_hours_worked' => $progress->total_hours_worked,
                    'hours_required' => $progress->hours_required,
                    'remaining_hours' => $progress->remaining_hours,
                    'days_present' => $progress->days_present,
                    'completion_percentage' => $progress->completion_percentage,
                    'status' => $progress->status,
                    'start_date' => $progress->start_date?->format('F d, Y'),
                    'end_date' => $progress->end_date?->format('F d, Y'),
                ],
            ]);
        } catch (\Exception $e) {
            \Log::error('Error fetching student progress: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch progress',
            ], 500);
        }
    }

    /**
     * Get student's today attendance status from RFID records
     * Optimized for real-time dashboard display
     * Secured: Students can only view their own attendance
     */
    public function getStudentTodayAttendance(Request $request, $studentId)
    {
        try {
            // Authorization check: Students can only view their own attendance
            if (!$this->isAuthorizedStudent($request, $studentId)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized - You can only view your own attendance',
                ], 403);
            }
            
            $today = now()->startOfDay();
            $tomorrow = now()->addDay()->startOfDay();

            // Get today's records for this student
            $records = AttendanceRecord::forStudent($studentId)
                ->whereBetween('recorded_at', [$today, $tomorrow])
                ->orderBy('recorded_at', 'asc')
                ->get();

            $checkIn = $records->where('type', 'check_in')->first();
            $checkOut = $records->where('type', 'check_out')->sortByDesc('recorded_at')->first();

            // Calculate hours worked today (ensure non-negative)
            $hoursWorked = 0;
            if ($checkIn && $checkOut) {
                $hoursWorked = max(0, $checkOut->recorded_at->diffInMinutes($checkIn->recorded_at) / 60);
            }

            // Determine current status
            $isClockedIn = $checkIn && !$checkOut;
            $isCompleted = $checkIn && $checkOut;
            $hasNotStarted = !$checkIn && !$checkOut;

            return response()->json([
                'success' => true,
                'data' => [
                    'student_id' => $studentId,
                    'date' => now()->format('Y-m-d'),
                    'is_clocked_in' => $isClockedIn,
                    'is_completed' => $isCompleted,
                    'has_not_started' => $hasNotStarted,
                    'check_in' => $checkIn ? [
                        'time' => $checkIn->formatted_time,
                        'recorded_at' => $checkIn->recorded_at->toIso8601String(),
                        'location' => $checkIn->location,
                    ] : null,
                    'check_out' => $checkOut ? [
                        'time' => $checkOut->formatted_time,
                        'recorded_at' => $checkOut->recorded_at->toIso8601String(),
                        'location' => $checkOut->location,
                        'hours_worked' => round($hoursWorked, 2),
                        'status_label' => $checkOut->status_label,
                    ] : null,
                    'total_hours_today' => round($hoursWorked, 2),
                    'records_count' => $records->count(),
                ],
            ]);
        } catch (\Exception $e) {
            \Log::error('Error fetching student today attendance: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch today attendance',
            ], 500);
        }
    }

    /**
     * Get student's own RFID attendance history
     * Fetches all attendance records for the authenticated student
     */
    public function getMyRfidAttendance(Request $request)
    {
        try {
            // Get student ID from session or auth
            $studentId = $request->session()->get('student_id') 
                ?? $request->session()->get('user_id')
                ?? auth()->id();

            if (!$studentId) {
                return response()->json([
                    'success' => false,
                    'message' => 'Not authenticated',
                ], 401);
            }

            // Get the user to find their RFID tag
            $user = User::where('student_id', $studentId)
                ->orWhere('id', $studentId)
                ->first();

            if (!$user) {
                return response()->json([
                    'success' => false,
                    'message' => 'Student not found',
                ], 404);
            }

            // Fetch attendance records for ONLY this authenticated student
            // Use ONLY the student's official student_id to ensure exclusivity
            $studentOfficialId = $user->student_id ?? $user->ojt_intern_id ?? $studentId;
            
            $records = AttendanceRecord::where('student_id', $studentOfficialId)
                ->orderBy('recorded_at', 'desc')
                ->limit(100) // Limit to last 100 records
                ->get()
                ->map(function ($record) {
                    return [
                        'id' => $record->id,
                        'type' => $record->type,
                        'date' => $record->formatted_date,
                        'time' => $record->formatted_time,
                        'recorded_at' => $record->recorded_at->toIso8601String(),
                        'company_name' => $record->company_name,
                        'location' => $record->location,
                        'hours_worked' => $record->hours_worked,
                        'status_label' => $record->status_label,
                    ];
                });

            // Group records by date for summary
            $groupedByDate = $records->groupBy('date')->map(function ($dayRecords) {
                $checkIn = $dayRecords->where('type', 'check_in')->first();
                $checkOut = $dayRecords->where('type', 'check_out')->sortByDesc('recorded_at')->first();
                
                $totalHours = 0;
                if ($checkIn && $checkOut) {
                    // Ensure non-negative hours (guard against existing bad data)
                    $totalHours = max(0, $checkOut['hours_worked'] ?? 0);
                }

                return [
                    'date' => $dayRecords->first()['date'],
                    'check_in' => $checkIn ? $checkIn['time'] : null,
                    'check_out' => $checkOut ? $checkOut['time'] : null,
                    'total_hours' => round($totalHours, 2),
                    'status' => $checkIn && $checkOut ? 'complete' : ($checkIn ? 'ongoing' : 'not_started'),
                    'records_count' => $dayRecords->count(),
                ];
            })->values();

            return response()->json([
                'success' => true,
                'data' => [
                    'student_id' => $studentOfficialId,
                    'student_name' => $user->name,
                    'rfid_tag' => $user->rfid_tag,
                    'has_rfid' => !empty($user->rfid_tag),
                    'records' => $records,
                    'summary_by_date' => $groupedByDate,
                    'total_records' => $records->count(),
                ],
            ]);
        } catch (\Exception $e) {
            \Log::error('Error fetching my RFID attendance: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch attendance records',
            ], 500);
        }
    }

    /**
     * Register RFID tag for student
     */
    public function registerRfid(Request $request)
    {
        $validated = $request->validate([
            'student_id' => 'required|string',
            'rfid_tag' => 'required|string|unique:users,rfid_tag',
        ]);

        try {
            $user = User::where('student_id', $validated['student_id'])
                ->orWhere('id', $validated['student_id'])
                ->first();

            if (!$user) {
                return response()->json([
                    'success' => false,
                    'message' => 'Student not found',
                ], 404);
            }

            $user->rfid_tag = $validated['rfid_tag'];
            $user->save();

            // Create or update student progress
            StudentProgress::updateOrCreate(
                ['student_id' => $validated['student_id']],
                [
                    'student_name' => $user->name,
                    'student_email' => $user->email,
                ]
            );

            return response()->json([
                'success' => true,
                'message' => 'RFID tag registered successfully',
                'data' => [
                    'student_name' => $user->name,
                    'student_id' => $validated['student_id'],
                    'rfid_tag' => $validated['rfid_tag'],
                ],
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to register RFID tag',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Get all students with their RFID tags
     */
    public function getStudentsWithRfid()
    {
        try {
            $students = User::whereNotNull('rfid_tag')
                ->get()
                ->map(function ($user) {
                    return [
                        'id' => $user->id,
                        'name' => $user->name,
                        'student_id' => $user->student_id,
                        'email' => $user->email,
                        'rfid_tag' => $user->rfid_tag,
                    ];
                });

            return response()->json([
                'success' => true,
                'data' => $students,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch students',
            ], 500);
        }
    }

    /**
     * Get student data by RFID tag
     * Retrieves comprehensive student information including profile picture,
     * department, course, and enrollment details based on RFID tag scan
     */
    public function getStudentByRfid(Request $request)
    {
        $validated = $request->validate([
            'rfid_tag' => 'required|string',
        ]);

        try {
            $rfidTag = $validated['rfid_tag'];
            $student = null;
            $rfidSource = null;
            
            // 1. First check User model
            $student = User::where('rfid_tag', $rfidTag)->first();
            if ($student) {
                $rfidSource = 'user';
            }
            
            // 2. Check CompanyIntern model (RFID linked to company)
            if (!$student) {
                $companyIntern = CompanyIntern::where('rfid_tag', $rfidTag)
                    ->where('status', 'active')
                    ->first();
                if ($companyIntern && $companyIntern->user) {
                    $student = $companyIntern->user;
                    $rfidSource = 'company_intern';
                }
            }
            
            // 3. Check RfidRegistration model
            if (!$student) {
                $rfidRegistration = RfidRegistration::where('rfid_tag', $rfidTag)
                    ->where('status', '!=', 'inactive')
                    ->first();
                if ($rfidRegistration && $rfidRegistration->user) {
                    $student = $rfidRegistration->user;
                    $rfidSource = 'rfid_registration';
                }
            }

            if (!$student) {
                return response()->json([
                    'success' => false,
                    'message' => 'RFID tag not registered. Please contact your coordinator.',
                ], 404);
            }

            if (!$student->is_active) {
                return response()->json([
                    'success' => false,
                    'message' => 'Student account is inactive. Please contact your coordinator.',
                ], 403);
            }

            // Get student's enrollment data with relationships
            $enrollment = StudentEnrollment::where('user_id', $student->id)
                ->with(['department', 'section'])
                ->first();

            // Find student's accepted company/HTI
            $companyApplication = CompanyApplication::where('user_id', $student->id)
                ->where('status', 'accepted')
                ->with('company')
                ->first();

            // Get today's attendance status
            $today = now()->startOfDay();
            $todayRecord = AttendanceRecord::where('rfid_tag', $validated['rfid_tag'])
                ->whereDate('recorded_at', $today)
                ->orderBy('recorded_at', 'desc')
                ->first();

            // Build profile picture URL
            $profilePictureUrl = null;
            if ($student->profile_picture) {
                if (filter_var($student->profile_picture, FILTER_VALIDATE_URL)) {
                    $profilePictureUrl = $student->profile_picture;
                } else {
                    $profilePictureUrl = asset('storage/' . $student->profile_picture);
                }
            }

            return response()->json([
                'success' => true,
                'message' => 'Student data retrieved successfully',
                'data' => [
                    'id' => $student->id,
                    'student_name' => $student->name,
                    'student_id' => $student->student_id,
                    'email' => $student->email,
                    'rfid_tag' => $student->rfid_tag,
                    'profile_picture' => $profilePictureUrl,
                    'department' => $enrollment?->department?->name ?? $student->department ?? null,
                    'course' => $student->course ?? null,
                    'year_section' => $enrollment?->section?->name ?? $student->year_section ?? null,
                    'user_type' => $student->user_type,
                    'phone' => $student->phone,
                    'address' => $student->address,
                    'enrollment' => $enrollment ? [
                        'department' => $enrollment->department?->name,
                        'section' => $enrollment->section?->name,
                        'enrolled_at' => $enrollment->enrolled_at?->format('F d, Y'),
                    ] : null,
                    'company' => $companyApplication ? [
                        'id' => $companyApplication->company_id,
                        'name' => $companyApplication->company?->name,
                        'position' => $companyApplication->position,
                    ] : null,
                    'today_status' => $todayRecord ? [
                        'type' => $todayRecord->type,
                        'time' => $todayRecord->formatted_time,
                        'date' => $todayRecord->formatted_date,
                    ] : null,
                    'can_check_in' => !$todayRecord || $todayRecord->type === 'check_out',
                    'can_check_out' => $todayRecord && $todayRecord->type === 'check_in',
                ],
            ]);

        } catch (\Exception $e) {
            \Log::error('Get student by RFID error: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to retrieve student data',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /**
     * Update student progress from attendance records
     */
    private function updateStudentProgress($studentId, $studentName, $studentEmail = null)
    {
        try {
            $progress = StudentProgress::firstOrCreate(
                ['student_id' => $studentId],
                [
                    'student_name' => $studentName,
                    'student_email' => $studentEmail,
                ]
            );

            $progress->updateFromAttendance();
        } catch (\Exception $e) {
            // Log error but don't fail the attendance recording
        }
    }

    /**
     * Fallback method for recording attendance
     */
    private function recordAttendanceFallback($data, $recordedBy)
    {
        // Implementation for file storage fallback
        return response()->json([
            'success' => true,
            'message' => 'Attendance recorded (fallback mode)',
            'data' => [
                'rfid_tag' => $data['rfid_tag'],
                'type' => $data['type'],
                'time' => now()->format('g:i A'),
            ],
        ]);
    }

    /**
     * Get action text for type
     */
    private function getActionText($type)
    {
        return $type === 'check_in' ? 'checked in' : 'checked out';
    }

    /**
     * Clear today's attendance records
     */
    public function clearTodayRecords()
    {
        try {
            $today = now()->startOfDay();
            $tomorrow = now()->addDay()->startOfDay();

            // Delete today's records
            $deleted = AttendanceRecord::whereBetween('recorded_at', [$today, $tomorrow])->delete();

            return response()->json([
                'success' => true,
                'message' => "Cleared {$deleted} attendance records for today",
                'deleted_count' => $deleted,
            ]);
        } catch (\Exception $e) {
            \Log::error('Clear attendance error: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to clear records',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Check if a student already has an attendance record for today
     * Used to prevent duplicate check-ins
     */
    public function checkExistingAttendance(Request $request)
    {
        try {
            $rfidTag = $request->query('rfid_tag');
            $type = $request->query('type', 'check_in');

            if (!$rfidTag) {
                return response()->json([
                    'success' => false,
                    'message' => 'RFID tag is required',
                ], 400);
            }

            // Find student by RFID tag
            $rfidRegistration = RfidRegistration::where('rfid_tag', $rfidTag)
                ->where('status', 'active')
                ->first();

            if (!$rfidRegistration) {
                // Try to find by manual entry prefix
                if (str_starts_with($rfidTag, 'MANUAL-')) {
                    $studentId = substr($rfidTag, 7);
                    $student = User::where('student_id', $studentId)
                        ->orWhere('id', $studentId)
                        ->first();
                } else {
                    return response()->json([
                        'success' => false,
                        'has_record' => false,
                        'message' => 'RFID tag not registered',
                    ]);
                }
            } else {
                $student = User::find($rfidRegistration->user_id);
            }

            if (!$student) {
                return response()->json([
                    'success' => false,
                    'has_record' => false,
                    'message' => 'Student not found',
                ]);
            }

            // Check for existing record today - by student_id only (not rfid_tag)
            $today = now()->startOfDay();
            $tomorrow = now()->endOfDay();
            $studentId = $student->student_id ?? $student->id;
            
            Log::info('[RFID] Checking existing attendance', [
                'student_id_used_for_query' => $studentId,
                'student->student_id' => $student->student_id,
                'student->id' => $student->id,
                'student_name' => $student->name,
                'type' => $type,
                'today_start' => $today->toDateTimeString(),
                'today_end' => $tomorrow->toDateTimeString(),
            ]);
            
            // Check all records for this student today for debugging
            $allRecordsToday = AttendanceRecord::where('student_id', $studentId)
                ->whereBetween('recorded_at', [$today, $tomorrow])
                ->orderBy('recorded_at', 'desc')
                ->get();
            
            Log::info('[RFID] All records for student today', [
                'count' => $allRecordsToday->count(),
                'records' => $allRecordsToday->map(fn($r) => ['id' => $r->id, 'type' => $r->type, 'time' => $r->recorded_at->format('Y-m-d H:i:s')])->toArray(),
            ]);
            
            $existingRecord = AttendanceRecord::where('student_id', $studentId)
                ->whereBetween('recorded_at', [$today, $tomorrow])
                ->where('type', $type)
                ->orderBy('recorded_at', 'desc')
                ->first();

            Log::info('[RFID] Existing record check result', [
                'found' => !!$existingRecord,
                'record_id' => $existingRecord?->id,
                'recorded_at' => $existingRecord?->recorded_at?->format('Y-m-d H:i:s'),
            ]);

            if ($existingRecord) {
                return response()->json([
                    'success' => true,
                    'has_record' => true,
                    'student_name' => $student->name,
                    'check_in_time' => $existingRecord->recorded_at->format('h:i A'),
                    'message' => 'Student already has a ' . $type . ' record for today',
                ]);
            }

            return response()->json([
                'success' => true,
                'has_record' => false,
                'student_name' => $student->name,
                'message' => 'No existing record found',
            ]);

        } catch (\Exception $e) {
            Log::error('Error checking existing attendance: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'has_record' => false,
                'message' => 'Error checking existing attendance',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Check if attendance is allowed based on AM/PM period settings
     * Returns array with [allowed => bool, reason => string|null, current_period => string|null]
     */
    private function checkAmPmPeriodRestriction($companyId, $type = 'check_in')
    {
        // If no company ID, allow attendance (system-wide or non-HTI scenarios)
        if (!$companyId) {
            return ['allowed' => true, 'reason' => null, 'current_period' => null];
        }

        try {
            $company = Company::find($companyId);
            if (!$company) {
                return ['allowed' => true, 'reason' => null, 'current_period' => null];
            }

            $metadata = $company->metadata ?? [];
            $settings = $metadata['attendance_settings'] ?? [];

            // Check if AM/PM periods are enabled
            $enableAmPm = $settings['enable_am_pm_periods'] ?? false;
            if (!$enableAmPm) {
                return ['allowed' => true, 'reason' => null, 'current_period' => null];
            }

            // Check-in restrictions only apply to check_in type
            $restrictCheckIn = $settings['restrict_check_in_by_period'] ?? true;
            if ($type !== 'check_in' || !$restrictCheckIn) {
                return ['allowed' => true, 'reason' => null, 'current_period' => null];
            }

            $now = now();
            $currentTime = $now->format('H:i');

            // Get period settings
            $amStart = $settings['am_start_time'] ?? '08:00';
            $amEnd = $settings['am_end_time'] ?? '12:00';
            $pmStart = $settings['pm_start_time'] ?? '13:00';
            $pmEnd = $settings['pm_end_time'] ?? '17:00';

            // Check if current time is within AM or PM period
            $isInAmPeriod = $currentTime >= $amStart && $currentTime <= $amEnd;
            $isInPmPeriod = $currentTime >= $pmStart && $currentTime <= $pmEnd;

            if (!$isInAmPeriod && !$isInPmPeriod) {
                // Outside of both periods
                $nextPeriod = $currentTime < $amStart ? "AM period ({$amStart} - {$amEnd})" : 
                             ($currentTime < $pmStart ? "PM period ({$pmStart} - {$pmEnd})" : 
                              "tomorrow's AM period ({$amStart} - {$amEnd})");
                
                return [
                    'allowed' => false,
                    'reason' => "Attendance is currently closed. Check-in is only allowed during AM ({$amStart}-{$amEnd}) or PM ({$pmStart}-{$pmEnd}) periods. Next available: {$nextPeriod}",
                    'current_period' => 'closed',
                    'am_period' => ['start' => $amStart, 'end' => $amEnd, 'active' => false],
                    'pm_period' => ['start' => $pmStart, 'end' => $pmEnd, 'active' => false],
                ];
            }

            $currentPeriod = $isInAmPeriod ? 'am' : 'pm';

            return [
                'allowed' => true,
                'reason' => null,
                'current_period' => $currentPeriod,
                'am_period' => ['start' => $amStart, 'end' => $amEnd, 'active' => $isInAmPeriod],
                'pm_period' => ['start' => $pmStart, 'end' => $pmEnd, 'active' => $isInPmPeriod],
            ];

        } catch (\Exception $e) {
            Log::error('[RFID] Error checking AM/PM period restriction', [
                'company_id' => $companyId,
                'error' => $e->getMessage(),
            ]);
            // In case of error, allow attendance to avoid blocking students
            return ['allowed' => true, 'reason' => null, 'current_period' => null];
        }
    }

    /**
     * Check if student's shift type matches the current time
     * Day shift (06:00-17:59), Night shift (18:00-05:59)
     * Returns array with [allowed => bool, reason => string|null, assigned_shift => string|null]
     */
    private function checkShiftTypeRestriction($student)
    {
        try {
            // Get student's assigned shift type from CompanyIntern
            $companyIntern = CompanyIntern::where('user_id', $student->id)
                ->where('status', 'active')
                ->first();

            // If no assignment or shift_type not set, default to 'day' and allow
            if (!$companyIntern || empty($companyIntern->shift_type)) {
                Log::info('[RFID] No shift type assigned, allowing scan', ['student_id' => $student->id]);
                return ['allowed' => true, 'reason' => null, 'assigned_shift' => 'day'];
            }

            $assignedShift = strtolower($companyIntern->shift_type); // 'day' or 'night'
            $shiftStartTime = $companyIntern->shift_start_time?->format('H:i') ?? ($assignedShift === 'night' ? '18:00' : '08:00');
            $shiftEndTime = $companyIntern->shift_end_time?->format('H:i') ?? ($assignedShift === 'night' ? '06:00' : '17:00');

            $now = now();
            $currentHour = (int) $now->format('H');
            $currentMinute = (int) $now->format('i');
            $currentTimeMinutes = ($currentHour * 60) + $currentMinute; // Convert to minutes for easier comparison
            
            $currentTime = sprintf('%02d:%02d', $currentHour, $currentMinute);

            Log::info('[RFID] Checking shift restriction', [
                'student_id' => $student->id,
                'assigned_shift' => $assignedShift,
                'current_time' => $currentTime,
                'shift_start' => $shiftStartTime,
                'shift_end' => $shiftEndTime,
            ]);

            // Convert shift times to minutes for comparison
            list($startHour, $startMin) = explode(':', $shiftStartTime);
            list($endHour, $endMin) = explode(':', $shiftEndTime);
            $shiftStartMinutes = ((int)$startHour * 60) + (int)$startMin;
            $shiftEndMinutes = ((int)$endHour * 60) + (int)$endMin;

            if ($assignedShift === 'day') {
                // Student assigned to DAY shift
                // Day: 06:00 - 17:59 (in minutes: 360 - 1079)
                $dayStartMinutes = 6 * 60;    // 06:00 = 360 minutes
                $dayEndMinutes = 17 * 60 + 59; // 17:59 = 1079 minutes

                $isWithinDayHours = ($currentTimeMinutes >= $dayStartMinutes && $currentTimeMinutes <= $dayEndMinutes);
                $isWithinCustomShift = ($currentTimeMinutes >= $shiftStartMinutes && $currentTimeMinutes <= $shiftEndMinutes);

                Log::info('[RFID] Day shift check', [
                    'current_minutes' => $currentTimeMinutes,
                    'day_range' => "{$dayStartMinutes}-{$dayEndMinutes}",
                    'custom_range' => "{$shiftStartMinutes}-{$shiftEndMinutes}",
                    'is_within_day' => $isWithinDayHours,
                    'is_within_custom' => $isWithinCustomShift,
                ]);

                if (!$isWithinDayHours && !$isWithinCustomShift) {
                    Log::warning('[RFID] Day shift student rejected - outside hours', [
                        'student_id' => $student->id,
                        'current_time' => $currentTime,
                    ]);
                    return [
                        'allowed' => false,
                        'reason' => "This student is assigned to DAY shift ({$shiftStartTime} - {$shiftEndTime}). Current time ({$currentTime}) is outside their assigned shift hours. Day shift students can only scan during 06:00 - 17:59.",
                        'assigned_shift' => 'day',
                        'current_time' => $currentTime,
                        'shift_start' => $shiftStartTime,
                        'shift_end' => $shiftEndTime,
                    ];
                }
            } elseif ($assignedShift === 'night') {
                // Student assigned to NIGHT shift
                // Night: 18:00 - 05:59
                $nightStartMinutes = 18 * 60;    // 18:00 = 1080 minutes
                $nightEndMinutes = (5 * 60 + 59) + (24 * 60); // 05:59 next day = 359 + 1440 = 1799 minutes (add 24h for comparison)
                
                // For night shift, add 24 hours to current time if it's after midnight to handle wrap-around
                $adjustedCurrentMinutes = $currentTimeMinutes;
                if ($currentTimeMinutes < (6 * 60)) { // If before 6 AM, treat as next day
                    $adjustedCurrentMinutes += (24 * 60);
                }

                $isWithinNightHours = ($adjustedCurrentMinutes >= $nightStartMinutes && $adjustedCurrentMinutes <= $nightEndMinutes);
                
                // Check custom shift times
                $customStart = $shiftStartMinutes;
                $customEnd = $shiftEndMinutes;
                if ($customEnd < $customStart) {
                    // Shift crosses midnight
                    $customEnd += (24 * 60);
                }
                if ($adjustedCurrentMinutes < (6 * 60)) {
                    $customStart += (24 * 60);
                    $customEnd += (24 * 60);
                }
                $isWithinCustomShift = ($adjustedCurrentMinutes >= $customStart && $adjustedCurrentMinutes <= $customEnd);

                Log::info('[RFID] Night shift check', [
                    'current_minutes' => $currentTimeMinutes,
                    'adjusted_minutes' => $adjustedCurrentMinutes,
                    'night_range' => "{$nightStartMinutes}-{$nightEndMinutes}",
                    'custom_range' => "{$customStart}-{$customEnd}",
                    'is_within_night' => $isWithinNightHours,
                    'is_within_custom' => $isWithinCustomShift,
                ]);

                if (!$isWithinNightHours && !$isWithinCustomShift) {
                    Log::warning('[RFID] Night shift student rejected - outside hours', [
                        'student_id' => $student->id,
                        'current_time' => $currentTime,
                    ]);
                    return [
                        'allowed' => false,
                        'reason' => "This student is assigned to NIGHT shift ({$shiftStartTime} - {$shiftEndTime}). Current time ({$currentTime}) is outside their assigned shift hours. Night shift students can only scan during 18:00 - 05:59.",
                        'assigned_shift' => 'night',
                        'current_time' => $currentTime,
                        'shift_start' => $shiftStartTime,
                        'shift_end' => $shiftEndTime,
                    ];
                }
            }

            // Shift check passed
            Log::info('[RFID] Shift check passed', [
                'student_id' => $student->id,
                'assigned_shift' => $assignedShift,
            ]);
            return [
                'allowed' => true,
                'reason' => null,
                'assigned_shift' => $assignedShift,
                'current_time' => $currentTime,
                'shift_start' => $shiftStartTime,
                'shift_end' => $shiftEndTime,
            ];

        } catch (\Exception $e) {
            Log::error('[RFID] Error checking shift type restriction', [
                'student_id' => $student->id,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            // In case of error, DON'T allow attendance - block to be safe
            return [
                'allowed' => false,
                'reason' => 'Error checking shift restriction. Please contact administrator.',
                'assigned_shift' => 'unknown',
            ];
        }
    }

    /**
     * Get the current period status for a company (for dashboard display)
     */
    public function getCurrentPeriodStatus(Request $request)
    {
        try {
            $companyId = $request->session()->get('hti_company_id') 
                ?? $request->session()->get('attendance_company_id');

            if (!$companyId) {
                return response()->json([
                    'success' => false,
                    'message' => 'No company session found',
                ], 401);
            }

            $restriction = $this->checkAmPmPeriodRestriction($companyId, 'check_in');

            // Get additional period settings for the response
            $company = Company::find($companyId);
            $metadata = $company?->metadata ?? [];
            $settings = $metadata['attendance_settings'] ?? [];
            $autoSwitch = $settings['auto_switch_period'] ?? true;

            return response()->json([
                'success' => true,
                'data' => [
                    'can_check_in' => $restriction['allowed'],
                    'can_check_out' => true, // Check-out is always allowed
                    'current_period' => $restriction['current_period'],
                    'restriction_reason' => $restriction['reason'],
                    'am_period' => $restriction['am_period'] ?? null,
                    'pm_period' => $restriction['pm_period'] ?? null,
                    'auto_switch' => $autoSwitch,
                ],
            ]);
        } catch (\Exception $e) {
            Log::error('Error getting period status: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to get period status',
            ], 500);
        }
    }

    /**
     * Manually toggle the current AM/PM period
     * Allows HTI users to switch between AM and PM periods
     */
    public function toggleAttendancePeriod(Request $request)
    {
        try {
            $companyId = $request->session()->get('hti_company_id') 
                ?? $request->session()->get('attendance_company_id');

            if (!$companyId) {
                return response()->json([
                    'success' => false,
                    'message' => 'No company session found',
                ], 401);
            }

            $validated = $request->validate([
                'period' => 'required|in:am,pm',
            ]);

            $company = Company::find($companyId);
            if (!$company) {
                return response()->json([
                    'success' => false,
                    'message' => 'Company not found',
                ], 404);
            }

            $metadata = $company->metadata ?? [];
            $settings = $metadata['attendance_settings'] ?? [];

            // Check if AM/PM periods are enabled
            if (!($settings['enable_am_pm_periods'] ?? false)) {
                return response()->json([
                    'success' => false,
                    'message' => 'AM/PM periods are not enabled. Please enable them in Attendance Settings.',
                ], 400);
            }

            // Update the current period
            $metadata['attendance_settings']['current_period'] = $validated['period'];
            // Disable auto-switch when manually toggled
            $metadata['attendance_settings']['auto_switch_period'] = false;
            
            $company->metadata = $metadata;
            $company->save();

            Log::info('[RFID] Period manually toggled', [
                'company_id' => $companyId,
                'new_period' => $validated['period'],
                'auto_switch_disabled' => true,
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Period switched to ' . ($validated['period'] === 'am' ? 'Morning (AM)' : 'Afternoon (PM)'),
                'data' => [
                    'current_period' => $validated['period'],
                    'auto_switch' => false,
                ],
            ]);
        } catch (\Exception $e) {
            Log::error('Error toggling period: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to toggle period',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Delete a specific attendance record
     * Students can only delete their own records
     */
    public function deleteAttendanceRecord(Request $request, $recordId)
    {
        try {
            // Authorization check
            $sessionStudentId = $request->session()->get('student_id');
            $userRole = $request->session()->get('role');
            
            // Find the record
            $record = AttendanceRecord::find($recordId);
            
            if (!$record) {
                return response()->json([
                    'success' => false,
                    'message' => 'Attendance record not found',
                ], 404);
            }
            
            // Check if user is authorized to delete this record
            // Students can only delete their own records
            // Coordinators, HTI, admin can delete any record
            if ($userRole === 'student' && $record->student_id !== $sessionStudentId) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized - You can only delete your own attendance records',
                ], 403);
            }
            
            // Store info for response
            $recordInfo = [
                'id' => $record->id,
                'student_id' => $record->student_id,
                'type' => $record->type,
                'date' => $record->recorded_at->format('Y-m-d'),
                'time' => $record->recorded_at->format('h:i A'),
            ];
            
            // Delete the record
            $record->delete();
            
            Log::info('[Attendance] Record deleted', [
                'record_id' => $recordId,
                'deleted_by' => $sessionStudentId ?? $userRole,
                'record_info' => $recordInfo,
            ]);
            
            return response()->json([
                'success' => true,
                'message' => 'Attendance record deleted successfully',
                'data' => $recordInfo,
            ]);
            
        } catch (\Exception $e) {
            Log::error('[Attendance] Error deleting record: ' . $e->getMessage(), [
                'record_id' => $recordId,
                'error' => $e->getMessage(),
            ]);
            
            return response()->json([
                'success' => false,
                'message' => 'Failed to delete attendance record',
                'error' => $e->getMessage(),
            ], 500);
        }
    }
}
