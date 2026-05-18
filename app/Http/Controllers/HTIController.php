<?php

namespace App\Http\Controllers;

use App\Models\Application;
use App\Models\Company;
use App\Models\CompanyIntern;
use App\Models\StudentDocument;
use App\Models\StudentProgress;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;

class HTIController extends Controller
{
    /**
     * Get HTI dashboard stats - only for accepted interns
     */
    public function stats(Request $request)
    {
        $companyId = $this->getCompanyId($request);
        
        if (!$companyId) {
            return response()->json([
                'intern_count' => 0,
                'male_count' => 0,
                'female_count' => 0,
                'company_name' => 'Unknown',
            ], 401);
        }

        try {
            // Get company information
            $company = Company::find($companyId);
            
            // Sync orphaned applications first to ensure real-time count
            $this->syncOrphanedApplicationsForCompany($company);
            
            // Clear cache to get fresh data after sync
            Cache::forget("hti_company_interns:{$companyId}:all");
            Cache::forget("hti_company_interns:{$companyId}:active");
            
            // Get accepted interns from company_interns table (optimized)
            // Count ALL interns (not just active) for total count
            $interns = CompanyIntern::forCompany($companyId)
                ->with(['user', 'progress'])
                ->get();
            
            $internCount = $interns->count();
            
            // Calculate gender distribution
            $maleCount = 0;
            $femaleCount = 0;
            
            foreach ($interns as $intern) {
                if ($intern->user) {
                    if ($intern->user->gender === 'male') $maleCount++;
                    elseif ($intern->user->gender === 'female') $femaleCount++;
                }
            }

            // Get slot information
            $totalSlots = $company?->total_slots ?? 10;
            $availableSlots = $company?->available_slots ?? 10;
            $filledSlots = $totalSlots - $availableSlots;
            
            return response()->json([
                'success' => true,
                'intern_count' => $internCount,
                'male_count' => $maleCount,
                'female_count' => $femaleCount,
                'company_name' => $company?->name ?? 'HTI Company',
                'company_code' => $company?->company_code ?? '',
                'slots' => [
                    'total' => $totalSlots,
                    'available' => $availableSlots,
                    'filled' => $filledSlots,
                    'usage_percentage' => $totalSlots > 0 ? round(($filledSlots / $totalSlots) * 100, 1) : 0,
                ],
            ]);
        } catch (\Exception $e) {
            \Log::error('HTI Stats Error: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'intern_count' => 0,
                'male_count' => 0,
                'female_count' => 0,
                'company_name' => 'Error',
                'slots' => [
                    'total' => 0,
                    'available' => 0,
                    'filled' => 0,
                    'usage_percentage' => 0,
                ],
            ], 500);
        }
    }

    /**
     * Get all interns for the HTI company
     * This is the Interns Menu - showing only accepted interns for this specific company
     * OPTIMIZED: Now includes orphaned application sync and caching
     */
    public function getCompanyInterns(Request $request)
    {
        $companyId = $this->getCompanyId($request);
        
        if (!$companyId) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized - No company access',
            ], 401);
        }

        try {
            $company = Company::find($companyId);
            $status = $request->query('status', 'all');
            $forceRefresh = $request->query('refresh', false);
            
            \Log::info('HTI GetCompanyInterns called', [
                'company_id' => $companyId,
                'company_name' => $company?->name,
                'status_filter' => $status,
                'force_refresh' => $forceRefresh,
            ]);
            
            // First, sync any orphaned accepted applications to CompanyIntern records
            $this->syncOrphanedApplicationsForCompany($company);
            
            $cacheKey = "hti_company_interns:{$companyId}:{$status}";
            
            // Clear cache if force refresh requested
            if ($forceRefresh) {
                Cache::forget($cacheKey);
                \Log::info('Cache cleared for force refresh', ['cache_key' => $cacheKey]);
            }
            
            // Use caching for better performance (30 second cache)
            $interns = Cache::remember($cacheKey, 30, function () use ($companyId, $status) {
                \Log::info('Fetching interns from database (cache miss)', [
                    'company_id' => $companyId,
                    'status' => $status,
                ]);
                
                $query = CompanyIntern::forCompany($companyId)
                    ->with(['user', 'progress', 'documents'])
                    ->orderBy('approved_at', 'desc');
                
                if ($status !== 'all') {
                    $query->where('status', $status);
                }
                
                return $query->get()->map(function ($intern) {
                    return [
                        'id' => $intern->id,
                        'student_id' => $intern->student_id,
                        'student_name' => $intern->student_name,
                        'student_email' => $intern->student_email,
                        'student_phone' => $intern->student_phone,
                        'position' => $intern->position,
                        'department' => $intern->department,
                        'status' => $intern->status,
                        'status_display' => $intern->status_display_name,
                        'status_color' => $intern->status_badge_color,
                        'approved_at' => $intern->approved_at?->format('F d, Y'),
                        'start_date' => $intern->start_date?->format('F d, Y'),
                        'end_date' => $intern->end_date?->format('F d, Y'),
                        'rfid_registered' => $intern->rfid_registered,
                        'rfid_tag' => $intern->effective_rfid_tag ?? $intern->rfid_tag,
                        'performance_rating' => $intern->performance_rating,
                        
                        // Attendance/Shift settings
                        'shift_type' => $intern->shift_type,
                        'shift_start_time' => $intern->shift_start_time?->format('H:i'),
                        'shift_end_time' => $intern->shift_end_time?->format('H:i'),
                        'required_daily_hours' => $intern->required_daily_hours,
                        
                        // Complete credentials
                        'credentials' => [
                            'name' => $intern->student_name,
                            'email' => $intern->student_email,
                            'phone' => $intern->student_phone,
                            'student_id' => $intern->student_id,
                            'department' => $intern->user?->department ?? $intern->credentials_snapshot['department'] ?? null,
                            'course' => $intern->user?->course ?? $intern->credentials_snapshot['course'] ?? null,
                            'gender' => $intern->user?->gender ?? $intern->credentials_snapshot['gender'] ?? null,
                        ],
                        
                        // Progress data
                        'progress' => [
                            'total_hours_worked' => $intern->progress?->total_hours_worked ?? 0,
                            'hours_required' => $intern->progress?->hours_required ?? 486,
                            'completion_percentage' => $intern->progress?->completion_percentage ?? 0,
                            'days_present' => $intern->progress?->days_present ?? 0,
                            'days_absent' => $intern->progress?->days_absent ?? 0,
                        ],
                        
                        // Documents
                        'documents_count' => $intern->documents->count(),
                        'verified_documents_count' => $intern->documents->where('status', 'verified')->count(),
                    ];
                });
            });
            
            // Debug info - get actual counts from database
            $allInternsCount = CompanyIntern::forCompany($companyId)->count();
            $activeInternsCount = CompanyIntern::forCompany($companyId)->where('status', 'active')->count();
            
            \Log::info('HTI GetCompanyInterns response', [
                'company_id' => $companyId,
                'total_in_db' => $allInternsCount,
                'active_in_db' => $activeInternsCount,
                'returned_count' => $interns->count(),
                'from_cache' => !$forceRefresh && Cache::has($cacheKey),
            ]);
            
            return response()->json([
                'success' => true,
                'data' => $interns,
                'company_name' => $company?->name ?? 'HTI Company',
                'company_id' => $companyId,
                'debug' => [
                    'total_in_db' => $allInternsCount,
                    'active_in_db' => $activeInternsCount,
                    'status_filter' => $status,
                    'query_count' => $interns->count(),
                    'from_cache' => !$forceRefresh && Cache::has($cacheKey),
                ],
                'total_count' => $interns->count(),
                'active_count' => $interns->where('status', 'active')->count(),
                'completed_count' => $interns->where('status', 'completed')->count(),
            ]);
        } catch (\Exception $e) {
            \Log::error('HTI Get Interns Error: ' . $e->getMessage(), [
                'company_id' => $companyId ?? null,
                'trace' => $e->getTraceAsString(),
            ]);
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch interns',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Sync orphaned accepted applications for a specific company
     * This fixes cases where applications were accepted but CompanyIntern records weren't created
     */
    private function syncOrphanedApplicationsForCompany(?Company $company): void
    {
        if (!$company) {
            return;
        }

        try {
            // Log what we're searching for
            \Log::info('Starting sync for company', [
                'company_id' => $company->id,
                'company_name' => $company->name,
            ]);

            // Find all accepted applications that match this company name - STRICT MATCHING ONLY
            // Only students who ACTUALLY applied to THIS specific company should be synced
            $acceptedApps = Application::where('status', 'accepted')
                ->where(function ($query) use ($company) {
                    // Check 1: Exact match on company name (case-insensitive handled by DB collation)
                    $query->whereRaw('LOWER(company_name) = ?', [strtolower($company->name)]);
                })
                ->get();

            \Log::info('Found accepted applications for company', [
                'company_id' => $company->id,
                'company_name' => $company->name,
                'count' => $acceptedApps->count(),
                'applications' => $acceptedApps->map(fn($a) => ['id' => $a->id, 'student' => $a->student_name, 'company' => $a->company_name])->toArray(),
            ]);

            $syncedCount = 0;

            foreach ($acceptedApps as $application) {
                // Check if CompanyIntern already exists for this application
                $existingIntern = CompanyIntern::where('application_id', $application->id)
                    ->orWhere(function ($query) use ($application, $company) {
                        $query->where('student_id', $application->student_id)
                            ->where('company_id', $company->id);
                    })
                    ->first();

                if ($existingIntern) {
                    \Log::info('Skipping already synced intern', [
                        'application_id' => $application->id,
                        'student_id' => $application->student_id,
                        'existing_intern_id' => $existingIntern->id,
                    ]);
                    continue; // Already synced
                }

                // Find the user
                $user = User::where('student_id', $application->student_id)
                    ->orWhere('email', $application->student_email)
                    ->first();

                // Determine position
                $position = $application->position ?: ($user?->field_of_focus ?: 'Intern');

                // Create CompanyIntern record
                $companyIntern = CompanyIntern::create([
                    'company_id' => $company->id,
                    'student_id' => $application->student_id,
                    'user_id' => $user?->id,
                    'application_id' => $application->id,
                    'approved_by' => 1, // System sync
                    'position' => $position,
                    'department' => $user?->department ?? 'General',
                    'student_email' => $application->student_email,
                    'student_phone' => $user?->phone,
                    'student_name' => $application->student_name,
                    'status' => 'active',
                    'approved_at' => $application->updated_at ?? now(),
                    'start_date' => $user?->start_date ?? $application->updated_at ?? now(),
                    'end_date' => $user?->end_date,
                    'credentials_snapshot' => [
                        'name' => $application->student_name,
                        'email' => $application->student_email,
                        'student_id' => $application->student_id,
                        'department' => $user?->department,
                        'course' => $user?->course,
                        'gender' => $user?->gender,
                        'phone' => $user?->phone,
                    ],
                ]);

                $syncedCount++;

                \Log::info('Synced orphaned application to CompanyIntern', [
                    'application_id' => $application->id,
                    'company_intern_id' => $companyIntern->id,
                    'company_id' => $company->id,
                    'student_id' => $application->student_id,
                ]);
            }

            if ($syncedCount > 0) {
                \Log::info("Synced {$syncedCount} orphaned applications for company {$company->name}", [
                    'company_id' => $company->id,
                    'synced_count' => $syncedCount,
                ]);
                
                // Clear cache after syncing
                Cache::forget("hti_company_interns:{$company->id}:all");
                Cache::forget("hti_company_interns:{$company->id}:active");
            }
        } catch (\Exception $e) {
            \Log::error('Error syncing orphaned applications: ' . $e->getMessage(), [
                'company_id' => $company?->id,
                'trace' => $e->getTraceAsString(),
            ]);
        }
    }

    /**
     * Get a specific intern's complete details
     */
    public function getInternDetails(Request $request, $internId)
    {
        $companyId = $this->getCompanyId($request);
        
        if (!$companyId) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized',
            ], 401);
        }

        try {
            $intern = CompanyIntern::forCompany($companyId)
                ->where('id', $internId)
                ->with(['user.coordinator', 'progress', 'documents', 'approver'])
                ->firstOrFail();
            
            // Get all documents with details
            $documents = $intern->documents->map(function ($doc) {
                return [
                    'id' => $doc->id,
                    'document_type' => $doc->document_type,
                    'document_name' => $doc->document_name,
                    'description' => $doc->description,
                    'status' => $doc->status,
                    'status_display' => $doc->status_display_name,
                    'status_color' => $doc->status_badge_color,
                    'file_size' => $doc->formatted_file_size,
                    'uploaded_at' => $doc->created_at->format('F d, Y g:i A'),
                    'verified_at' => $doc->verified_at?->format('F d, Y g:i A'),
                    'verification_notes' => $doc->verification_notes,
                    'is_image' => $doc->is_image,
                    'is_pdf' => $doc->is_pdf,
                    'icon' => $doc->document_icon,
                ];
            });
            
            // Get attendance records
            $attendanceRecords = DB::table('attendance_records')
                ->where('student_id', $intern->student_id)
                ->orderBy('recorded_at', 'desc')
                ->take(30)
                ->get()
                ->map(function ($record) {
                    return [
                        'id' => $record->id,
                        'type' => $record->type,
                        'date' => date('F d, Y', strtotime($record->recorded_at)),
                        'time' => date('g:i A', strtotime($record->recorded_at)),
                        'location' => $record->location,
                    ];
                });
            
            return response()->json([
                'success' => true,
                'data' => [
                    'id' => $intern->id,
                    'student_id' => $intern->student_id,
                    'student_name' => $intern->student_name,
                    'student_email' => $intern->student_email,
                    'student_phone' => $intern->student_phone,
                    'position' => $intern->position,
                    'department' => $intern->department,
                    'notes' => $intern->notes,
                    'status' => $intern->status,
                    'approved_at' => $intern->approved_at?->format('F d, Y'),
                    'approved_by' => $intern->approver?->name ?? 'Unknown',
                    'start_date' => $intern->start_date?->format('F d, Y'),
                    'end_date' => $intern->end_date?->format('F d, Y'),
                    'duration_days' => $intern->duration_days,
                    'remaining_days' => $intern->remaining_days,
                    'progress_percentage' => $intern->progress_percentage,
                    'rfid_tag' => $intern->effective_rfid_tag ?? $intern->rfid_tag,
                    'rfid_registered' => $intern->rfid_registered,
                    'rfid_registered_at' => $intern->rfid_registered_at?->format('F d, Y g:i A'),
                    'performance_rating' => $intern->performance_rating,
                    'evaluation_notes' => $intern->evaluation_notes,
                    
                    // Complete credentials snapshot
                    'credentials' => $intern->credentials_snapshot ?? [
                        'name' => $intern->student_name,
                        'email' => $intern->student_email,
                        'phone' => $intern->student_phone,
                        'student_id' => $intern->student_id,
                    ],
                    
                    // Live credentials from user record
                    'live_credentials' => $intern->user ? [
                        'name' => $intern->user->name,
                        'email' => $intern->user->email,
                        'phone' => $intern->user->phone,
                        'student_id' => $intern->user->student_id ?? $intern->user->ojt_intern_id,
                        'department' => $intern->user->department,
                        'course' => $intern->user->course,
                        'gender' => $intern->user->gender,
                        'address' => $intern->user->address,
                        'supervisor_name' => $intern->user->supervisor_name,
                        'supervisor_contact' => $intern->user->supervisor_contact,
                    ] : null,
                    
                    // Progress
                    'progress' => $intern->progress ? [
                        'total_hours_worked' => $intern->progress->total_hours_worked,
                        'hours_required' => $intern->progress->hours_required,
                        'completion_percentage' => $intern->progress->completion_percentage,
                        'days_present' => $intern->progress->days_present,
                        'days_absent' => $intern->progress->days_absent,
                        'status' => $intern->progress->status,
                    ] : null,
                    
                    // Documents
                    'documents' => $documents,
                    'documents_summary' => [
                        'total' => $documents->count(),
                        'verified' => $documents->where('status', 'verified')->count(),
                        'pending' => $documents->where('status', 'pending')->count(),
                        'rejected' => $documents->where('status', 'rejected')->count(),
                    ],
                    
                    // Attendance
                    'attendance' => [
                        'recent_records' => $attendanceRecords,
                        'total_records' => $attendanceRecords->count(),
                    ],

                    // Coordinator Info
                    'coordinator_id' => $intern->user?->coordinator_id,
                    'coordinator_name' => $intern->user?->coordinator_name ?? ($intern->user?->coordinator?->name ?? null),
                ],
            ]);
        } catch (\Exception $e) {
            \Log::error('HTI Get Intern Details Error: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch intern details',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Get attendance records for HTI's interns with complete credentials
     * Updated: Now includes undertime/overtime status labels
     */
    public function getInternsAttendance(Request $request)
    {
        $companyId = $this->getCompanyId($request);
        
        if (!$companyId) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized',
            ], 401);
        }

        // Support both single date and date range
        $date = $request->query('date');
        $startDate = $request->query('start_date', $date ?? now()->format('Y-m-d'));
        $endDate = $request->query('end_date', $startDate);
        $studentId = $request->query('student_id');
        $type = $request->query('type');
        
        try {
            // Get all interns for this company with their user_ids
            $companyInterns = CompanyIntern::forCompany($companyId)
                ->active()
                ->get();
            
            // Get user_ids from company interns
            $userIds = $companyInterns->pluck('user_id')->filter()->toArray();
            
            // CRITICAL: Only get student_ids from User table
            // The company_interns.student_id column contains wrong values (user IDs instead of student IDs)
            $companyStudentIds = User::whereIn('id', $userIds)
                ->whereNotNull('student_id')
                ->pluck('student_id')
                ->toArray();
            
            \Log::info('[HTI Attendance] Company interns lookup', [
                'company_id' => $companyId,
                'interns_found' => $companyInterns->count(),
                'user_ids' => $userIds,
                'user_ids_count' => count($userIds),
                'company_student_ids' => $companyStudentIds,
                'company_student_ids_count' => count($companyStudentIds),
            ]);
            
            // Build query - get all attendance records in date range
            // Filter by: company_id matches (from new RFID scans) OR student_id matches company's interns
            $query = \DB::table('attendance_records')
                ->whereBetween('recorded_at', [$startDate . ' 00:00:00', $endDate . ' 23:59:59'])
                ->where(function ($q) use ($companyId, $companyStudentIds) {
                    // Records with this company_id (from new RFID scans) - ALWAYS check this
                    $q->where('company_id', $companyId);
                    // OR records where student_id matches company's interns (if we have any)
                    if (!empty($companyStudentIds)) {
                        $q->orWhereIn('student_id', $companyStudentIds);
                    }
                });
            
            // Log warning if no interns but still proceed to check company_id
            if (empty($companyStudentIds)) {
                \Log::warning('[HTI Attendance] No active interns found for company', [
                    'company_id' => $companyId,
                    'checking_by_company_id_only' => true,
                ]);
            }
            
            // Debug: Get total attendance records in date range (no filters)
            $totalInRange = \DB::table('attendance_records')
                ->whereBetween('recorded_at', [$startDate . ' 00:00:00', $endDate . ' 23:59:59'])
                ->count();
            
            // Debug: Get records by company_id breakdown
            $byCompanyId = \DB::table('attendance_records')
                ->whereBetween('recorded_at', [$startDate . ' 00:00:00', $endDate . ' 23:59:59'])
                ->selectRaw('company_id, COUNT(*) as count')
                ->groupBy('company_id')
                ->get();
            
            // Debug: Get records specifically for this company_id
            $recordsForThisCompany = \DB::table('attendance_records')
                ->whereBetween('recorded_at', [$startDate . ' 00:00:00', $endDate . ' 23:59:59'])
                ->where('company_id', $companyId)
                ->count();
            
            // Debug: Check if any records match our student IDs
            $matchingStudents = \DB::table('attendance_records')
                ->whereBetween('recorded_at', [$startDate . ' 00:00:00', $endDate . ' 23:59:59'])
                ->whereIn('student_id', $companyStudentIds)
                ->count();
            
            // Debug: Get sample attendance student_ids to compare formats
            $attendanceSampleIds = \DB::table('attendance_records')
                ->whereBetween('recorded_at', [$startDate . ' 00:00:00', $endDate . ' 23:59:59'])
                ->distinct()
                ->pluck('student_id')
                ->take(5)
                ->toArray();
            
            // Get SQL and bindings for debug
            $sql = $query->toSql();
            $bindings = $query->getBindings();
            
            \Log::info('[HTI Attendance] Query debug', [
                'company_id' => $companyId,
                'company_student_ids' => $companyStudentIds,
                'company_student_count' => count($companyStudentIds),
                'total_records_in_range' => $totalInRange,
                'by_company_id' => $byCompanyId->toArray(),
                'records_for_this_company' => $recordsForThisCompany,
                'matching_students_count' => $matchingStudents,
                'attendance_sample_ids' => $attendanceSampleIds,
                'date_range' => [$startDate, $endDate],
                'type_filter' => $type,
                'sql' => $sql,
                'bindings' => $bindings,
            ]);
            
            // Filter by type if specified
            if ($type && in_array($type, ['check_in', 'check_out'])) {
                $query->where('type', $type);
            }
            
            if ($studentId) {
                $query->where('student_id', $studentId);
            }
            
            $records = $query->orderBy('recorded_at', 'desc')
                ->get();
            
            \Log::info('[HTI Attendance] Records found', [
                'count' => $records->count(),
                'first_record' => $records->first() ? [
                    'id' => $records->first()->id,
                    'student_id' => $records->first()->student_id,
                    'company_id' => $records->first()->company_id,
                    'type' => $records->first()->type,
                    'recorded_at' => $records->first()->recorded_at,
                ] : null,
            ]);
            
            $records = $records->map(function ($record) use ($companyStudentIds, $companyId) {
                    // Get intern details with shift info
                    $intern = CompanyIntern::where('student_id', $record->student_id)
                        ->where('company_id', $companyId)
                        ->first();
                    
                    // Get user details
                    $user = User::where('student_id', $record->student_id)
                        ->orWhere('ojt_intern_id', $record->student_id)
                        ->first();
                    
                    // Determine status display
                    $statusLabel = $record->status_label ?? 'complete';
                    $statusDisplay = match($statusLabel) {
                        'undertime' => 'Undertime',
                        'overtime' => 'Overtime',
                        'complete' => 'Complete',
                        default => 'Present',
                    };
                    $statusColor = match($statusLabel) {
                        'undertime' => 'red',
                        'overtime' => 'blue',
                        'complete' => 'green',
                        default => 'gray',
                    };
                    
                    // Build status badge
                    $statusBadge = [
                        'label' => $statusDisplay,
                        'color' => $statusColor,
                        'hours_worked' => $record->hours_worked,
                        'required_hours' => $record->required_daily_hours ?? $intern?->required_daily_hours ?? 8.0,
                    ];
                    
                    // Add undertime/overtime details if applicable
                    if ($statusLabel === 'undertime' && $record->status_details) {
                        $details = json_decode($record->status_details, true);
                        $statusBadge['hours_short'] = $details['hours_short'] ?? null;
                    } elseif ($statusLabel === 'overtime' && $record->status_details) {
                        $details = json_decode($record->status_details, true);
                        $statusBadge['hours_excess'] = $details['hours_excess'] ?? null;
                    }
                    
                    // Parse status_details JSON
                    $statusDetails = null;
                    if ($record->status_details) {
                        $statusDetails = json_decode($record->status_details, true);
                    }
                    
                    return [
                        'id' => $record->id,
                        'student_id' => $record->student_id,
                        'student_name' => $record->student_name,
                        'student_email' => $record->student_email ?? $user?->email ?? $intern?->student_email,
                        'type' => $record->type,
                        'recorded_at' => $record->recorded_at,
                        'time' => date('g:i A', strtotime($record->recorded_at)),
                        'date' => date('F d, Y', strtotime($record->recorded_at)),
                        'location' => $record->location,
                        'status' => $record->status ?? 'present',
                        'rfid_tag' => $record->rfid_tag,
                        
                        // Hours and status
                        'hours_worked' => $record->hours_worked,
                        'status_label' => $statusLabel,
                        'status_details' => $statusDetails,
                        'status_badge' => $statusBadge,
                        
                        // Shift information
                        'shift_type' => $record->shift_type ?? $intern?->shift_type ?? 'day',
                        'shift_start_time' => $record->shift_start_time ?? $intern?->shift_start_time?->format('H:i') ?? '08:00',
                        'shift_end_time' => $record->shift_end_time ?? $intern?->shift_end_time?->format('H:i') ?? '17:00',
                        'required_daily_hours' => $record->required_daily_hours ?? $intern?->required_daily_hours ?? 8.0,
                        
                        // Department info
                        'department' => $user?->department ?? $intern?->department,
                        'course' => $user?->course ?? $intern?->course,
                        
                        // Complete credentials
                        'credentials' => [
                            'name' => $user?->name ?? $record->student_name,
                            'email' => $user?->email ?? $intern?->student_email,
                            'phone' => $user?->phone ?? $intern?->student_phone,
                            'department' => $user?->department ?? $intern?->department,
                            'position' => $intern?->position,
                            'rfid_registered' => !empty($intern?->rfid_tag),
                        ],
                        
                        // Document verification status
                        'documents_status' => $intern ? [
                            'total' => $intern->documents->count(),
                            'verified' => $intern->documents->where('status', 'verified')->count(),
                            'all_verified' => $intern->documents->count() > 0 && 
                                $intern->documents->where('status', 'verified')->count() === $intern->documents->count(),
                        ] : null,
                    ];
                });
            
            // Get summary statistics with undertime/overtime counts
            $presentCount = $records->where('type', 'check_in')->count();
            $outCount = $records->where('type', 'check_out')->count();
            $undertimeCount = $records->where('status_label', 'undertime')->count();
            $overtimeCount = $records->where('status_label', 'overtime')->count();
            $completeCount = $records->where('status_label', 'complete')->count();
            
            $response = [
                'success' => true,
                'data' => $records,
                'start_date' => $startDate,
                'end_date' => $endDate,
                'total_records' => $records->count(),
                'summary' => [
                    'present' => $presentCount,
                    'checked_out' => $outCount,
                    'unique_interns' => $records->unique('student_id')->count(),
                    'undertime_count' => $undertimeCount,
                    'overtime_count' => $overtimeCount,
                    'complete_count' => $completeCount,
                ],
                // Debug info for troubleshooting
                '_debug' => [
                    'company_id' => $companyId,
                    'user_ids' => $userIds,
                    'company_student_ids_count' => count($companyStudentIds),
                    'sample_student_ids' => array_slice($companyStudentIds, 0, 3),
                    'date_range' => [$startDate, $endDate],
                    'total_records_in_date_range' => $totalInRange,
                    'records_by_company_id' => $byCompanyId->toArray(),
                    'records_for_this_company' => $recordsForThisCompany,
                    'matching_students_in_range' => $matchingStudents,
                    'attendance_sample_student_ids' => $attendanceSampleIds,
                    'sql' => $sql,
                    // Helpful message if still no matches
                    'issue' => ($matchingStudents === 0 && $recordsForThisCompany === 0 && $totalInRange > 0)
                        ? 'No records match this company. Check if RFID scans are saving with correct company_id.'
                        : null,
                ],
            ];
            
            \Log::info('[HTI Attendance] Returning response', [
                'total_records' => $records->count(),
                'company_id' => $companyId,
            ]);
            
            return response()->json($response);
        } catch (\Exception $e) {
            \Log::error('HTI Attendance Error: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch attendance records',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Get attendance report with credentials for a date range
     */
    public function getAttendanceReport(Request $request)
    {
        $companyId = $this->getCompanyId($request);
        
        if (!$companyId) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $startDate = $request->query('start_date', now()->subDays(7)->format('Y-m-d'));
        $endDate = $request->query('end_date', now()->format('Y-m-d'));
        
        try {
            // Get all interns for this company
            $interns = CompanyIntern::forCompany($companyId)
                ->active()
                ->with(['user', 'progress'])
                ->get();
            
            $report = [];
            
            foreach ($interns as $intern) {
                // Get attendance for this date range
                $attendance = DB::table('attendance_records')
                    ->where('student_id', $intern->student_id)
                    ->whereBetween('recorded_at', [$startDate . ' 00:00:00', $endDate . ' 23:59:59'])
                    ->orderBy('recorded_at', 'asc')
                    ->get();
                
                // Calculate statistics
                $daysPresent = $attendance->where('type', 'in')->unique(function ($item) {
                    return date('Y-m-d', strtotime($item->recorded_at));
                })->count();
                
                $totalHours = 0;
                $checkIns = $attendance->where('type', 'in')->values();
                $checkOuts = $attendance->where('type', 'out')->values();
                
                for ($i = 0; $i < min($checkIns->count(), $checkOuts->count()); $i++) {
                    $checkIn = strtotime($checkIns[$i]->recorded_at);
                    $checkOut = strtotime($checkOuts[$i]->recorded_at);
                    $totalHours += ($checkOut - $checkIn) / 3600;
                }
                
                $report[] = [
                    'intern_id' => $intern->id,
                    'student_id' => $intern->student_id,
                    'student_name' => $intern->student_name,
                    'position' => $intern->position,
                    'department' => $intern->department,
                    
                    // Complete credentials
                    'credentials' => [
                        'email' => $intern->student_email,
                        'phone' => $intern->student_phone,
                        'rfid_tag' => $intern->effective_rfid_tag ?? $intern->rfid_tag,
                        'department' => $intern->user?->department ?? $intern->department,
                        'course' => $intern->user?->course,
                        'gender' => $intern->user?->gender,
                    ],
                    
                    // Attendance summary
                    'attendance_summary' => [
                        'days_present' => $daysPresent,
                        'total_hours' => round($totalHours, 2),
                        'records_count' => $attendance->count(),
                        'first_record' => $attendance->first()? date('F d, Y', strtotime($attendance->first()->recorded_at)) : null,
                        'last_record' => $attendance->last()? date('F d, Y', strtotime($attendance->last()->recorded_at)) : null,
                    ],
                    
                    // Documents status
                    'documents' => [
                        'total' => $intern->documents->count(),
                        'verified' => $intern->documents->where('status', 'verified')->count(),
                        'verification_complete' => $intern->documents->count() > 0 && 
                            $intern->documents->where('status', 'verified')->count() === $intern->documents->count(),
                    ],
                    
                    // Progress
                    'progress' => $intern->progress ? [
                        'total_hours_worked' => $intern->progress->total_hours_worked,
                        'hours_required' => $intern->progress->hours_required,
                        'completion_percentage' => $intern->progress->completion_percentage,
                        'overall_completion' => round(($intern->progress->total_hours_worked / $intern->progress->hours_required) * 100, 1),
                    ] : null,
                ];
            }
            
            return response()->json([
                'success' => true,
                'data' => $report,
                'date_range' => [
                    'start' => $startDate,
                    'end' => $endDate,
                ],
                'total_interns' => count($report),
                'company_id' => $companyId,
            ]);
        } catch (\Exception $e) {
            \Log::error('HTI Attendance Report Error: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to generate attendance report',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Register RFID for an intern
     */
    public function registerInternRfid(Request $request, $internId)
    {
        $companyId = $this->getCompanyId($request);
        
        if (!$companyId) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $validated = $request->validate([
            'rfid_tag' => 'required|string|max:50|unique:company_interns,rfid_tag',
        ]);

        try {
            $intern = CompanyIntern::forCompany($companyId)
                ->where('id', $internId)
                ->firstOrFail();
            
            $intern->registerRfid($validated['rfid_tag']);
            
            return response()->json([
                'success' => true,
                'message' => 'RFID registered successfully',
                'data' => [
                    'intern_id' => $intern->id,
                    'student_name' => $intern->student_name,
                    'rfid_tag' => $intern->rfid_tag,
                    'rfid_registered_at' => $intern->rfid_registered_at->format('F d, Y g:i A'),
                ],
            ]);
        } catch (\Exception $e) {
            \Log::error('RFID Registration Error: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to register RFID',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Get HTI Company Profile
     */
    public function getProfile(Request $request)
    {
        $companyId = $this->getCompanyId($request);
        
        if (!$companyId) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized',
            ], 401);
        }

        try {
            $company = Company::find($companyId);
            
            if (!$company) {
                return response()->json([
                    'success' => false,
                    'message' => 'Company not found',
                ], 404);
            }
            
            return response()->json([
                'success' => true,
                'data' => [
                    'id' => $company->id,
                    'name' => $company->name,
                    'email' => $company->email,
                    'company_code' => $company->company_code,
                    'industry' => $company->industry,
                    'address' => $company->address,
                    'phone' => $company->phone,
                    'description' => $company->description,
                    'is_active' => $company->is_active,
                    'total_slots' => $company->total_slots,
                    'available_slots' => $company->available_slots,
                    'created_at' => $company->created_at?->format('F d, Y'),
                ],
            ]);
        } catch (\Exception $e) {
            \Log::error('HTI Profile Error: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch profile',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Get the authenticated company ID from session or auth
     */
    private function getCompanyId(Request $request): ?int
    {
        // First, check if we have HTI session variables (legacy support)
        if ($request->session()->get('hti_authenticated', false)) {
            return $request->session()->get('hti_company_id') ?? 
                   $request->session()->get('hti_id');
        }
        
        // Check if a Company is authenticated via Laravel's auth
        if (auth()->check()) {
            $user = auth()->user();
            // If the authenticated user is a Company model
            if ($user instanceof \App\Models\Company) {
                return $user->id;
            }
            // If the user has a company_id (for User model with HTI role)
            if (isset($user->company_id)) {
                return $user->company_id;
            }
        }
        
        // Try to get from default guard
        $companyId = auth()->id();
        if ($companyId && auth()->user() instanceof \App\Models\Company) {
            return $companyId;
        }
        
        return null;
    }

    /**
     * Get ALL applied students to this company (pending, accepted, rejected)
     * This shows complete application history for the HTI company
     */
    public function getAllApplications(Request $request)
    {
        $companyId = $this->getCompanyId($request);
        
        if (!$companyId) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized - No company access',
            ], 401);
        }

        try {
            $company = Company::find($companyId);
            
            // Get company name
            $companyName = $company?->name ?? '';
            
            // Get ALL applications to this company from the applications table - STRICT MATCHING
            // Only students who ACTUALLY applied to THIS specific company should be included
            $applications = Application::where('status', 'accepted')
                ->whereRaw('LOWER(company_name) = ?', [strtolower($companyName)])
                ->orderBy('created_at', 'desc')
                ->get()
                ->map(function ($application) {
                    // Find associated user
                    $user = User::where('student_id', $application->student_id)->first();
                    
                    // Find associated company_intern record if accepted
                    $companyIntern = CompanyIntern::where('student_id', $application->student_id)
                        ->where('application_id', $application->id)
                        ->first();
                    
                    return [
                        'id' => $application->id,
                        'student_id' => $application->student_id,
                        'student_name' => $application->student_name,
                        'student_email' => $application->student_email,
                        'position' => $application->position,
                        'status' => $application->status,
                        'notes' => $application->notes,
                        'applied_at' => $application->created_at?->format('F d, Y'),
                        'applied_time' => $application->created_at?->format('g:i A'),
                        
                        // Status badge styling
                        'status_color' => match($application->status) {
                            'accepted' => 'green',
                            'pending' => 'yellow',
                            'rejected' => 'red',
                            default => 'gray',
                        },
                        'status_display' => match($application->status) {
                            'accepted' => 'Accepted',
                            'pending' => 'Pending Review',
                            'rejected' => 'Rejected',
                            default => ucfirst($application->status),
                        },
                        
                        // User details if available
                        'user' => $user ? [
                            'id' => $user->id,
                            'department' => $user->department,
                            'course' => $user->course,
                            'gender' => $user->gender,
                            'phone' => $user->phone,
                        ] : null,
                        
                        // Company intern details if accepted
                        'company_intern' => $companyIntern ? [
                            'id' => $companyIntern->id,
                            'rfid_registered' => $companyIntern->rfid_registered,
                            'rfid_tag' => $companyIntern->rfid_tag,
                            'start_date' => $companyIntern->start_date?->format('F d, Y'),
                            'end_date' => $companyIntern->end_date?->format('F d, Y'),
                        ] : null,
                    ];
                });
            
            return response()->json([
                'success' => true,
                'data' => $applications,
                'company_name' => $companyName,
                'company_id' => $companyId,
                'summary' => [
                    'total' => $applications->count(),
                    'accepted' => $applications->count(),
                ],
                'note' => 'This endpoint now only shows accepted applications that should appear in your Interns Menu',
            ]);
        } catch (\Exception $e) {
            \Log::error('HTI Get All Applications Error: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch applications',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Remove an intern from the company with reason and performance rating
     */
    public function removeIntern(Request $request, $internId)
    {
        $companyId = $this->getCompanyId($request);
        
        if (!$companyId) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized - No company access',
            ], 401);
        }

        // Validate request
        $validated = $request->validate([
            'reason' => 'required|string|min:10|max:500',
            'rating' => 'required|integer|min:1|max:5',
            'notes' => 'nullable|string|max:1000',
        ]);

        try {
            DB::beginTransaction();
            
            // Find the intern record
            $intern = CompanyIntern::forCompany($companyId)
                ->where('id', $internId)
                ->whereIn('status', ['active', 'on_leave'])
                ->first();
            
            if (!$intern) {
                return response()->json([
                    'success' => false,
                    'message' => 'Intern not found or already removed',
                ], 404);
            }
            
            // Check if there's already a terminated record for this student/company
            // Delete it to avoid unique constraint violation
            $existingTerminated = CompanyIntern::where('company_id', $companyId)
                ->where('student_id', $intern->student_id)
                ->where('status', 'terminated')
                ->where('id', '!=', $intern->id)
                ->first();
            
            if ($existingTerminated) {
                \Log::info('Deleting existing terminated record to avoid unique constraint', [
                    'old_intern_id' => $existingTerminated->id,
                    'new_intern_id' => $intern->id,
                    'student_id' => $intern->student_id,
                ]);
                $existingTerminated->delete();
            }
            
            // Store removal data in metadata (using existing column)
            $metadata = $intern->metadata ?? [];
            $metadata['removed_at'] = now()->toISOString();
            $metadata['removed_by'] = $request->session()->get('hti_name') ?? 'HTI Admin';
            $metadata['removal_reason'] = $validated['reason'];
            $metadata['removal_rating'] = $validated['rating'];
            $metadata['removal_notes'] = $validated['notes'] ?? null;
            $metadata['status_before_removal'] = $intern->status;
            
            // Update the company_interns record using existing columns
            $intern->update([
                'status' => 'terminated',
                'performance_rating' => $validated['rating'],
                'evaluation_notes' => $validated['reason'] . ($validated['notes'] ? "\n\nNotes: " . $validated['notes'] : ""),
                'end_date' => now(),
                'metadata' => $metadata,
            ]);
            
            // Update associated application if exists
            if ($intern->application_id) {
                Application::where('id', $intern->application_id)->update([
                    'status' => 'terminated',
                    'notes' => "Terminated by HTI on " . now()->format('F d, Y') . ". Reason: " . $validated['reason'],
                ]);
            }
            
            // Create notification for the student with detailed removal information
            try {
                $company = Company::find($companyId);
                $removalData = [
                    'company_name' => $company?->name ?? 'Unknown Company',
                    'company_id' => $companyId,
                    'reason' => $validated['reason'],
                    'rating' => $validated['rating'],
                    'rating_label' => match($validated['rating']) {
                        1 => 'Poor - Needs significant improvement',
                        2 => 'Fair - Below expectations',
                        3 => 'Good - Meets expectations',
                        4 => 'Very Good - Exceeds expectations',
                        5 => 'Excellent - Outstanding performance',
                        default => 'Not rated'
                    },
                    'notes' => $validated['notes'] ?? null,
                    'removed_at' => now()->toISOString(),
                    'removed_by' => $request->session()->get('hti_name') ?? 'HTI Admin',
                    'intern_id' => $intern->id,
                    'position' => $intern->position,
                    'department' => $intern->department,
                    'start_date' => $intern->start_date?->format('F d, Y'),
                    'end_date' => now()->format('F d, Y'),
                    'duration_days' => $intern->start_date ? $intern->start_date->diffInDays(now()) : 0,
                ];
                
                \App\Models\Notification::create([
                    'student_id' => $intern->student_id,
                    'title' => 'Removed from Internship - ' . ($company?->name ?? 'Company'),
                    'message' => "You have been removed from your internship at " . ($company?->name ?? 'the company') . ". Reason: " . $validated['reason'] . ". Performance rating: " . $validated['rating'] . "/5",
                    'type' => 'intern_removed',
                    'notifiable_type' => CompanyIntern::class,
                    'notifiable_id' => $intern->id,
                    'data' => $removalData,
                ]);
                
                \Log::info('Intern removal notification created', [
                    'student_id' => $intern->student_id,
                    'intern_id' => $internId,
                    'company_id' => $companyId,
                ]);
            } catch (\Exception $notifError) {
                \Log::warning('Failed to create notification: ' . $notifError->getMessage());
                // Continue even if notification fails
            }
            
            // Increment available slots
            try {
                $company = Company::find($companyId);
                if ($company) {
                    // Safely update slots - ensure we don't go negative
                    $newAvailable = min($company->total_slots, $company->available_slots + 1);
                    $newFilled = max(0, $company->filled_slots - 1);
                    
                    $company->update([
                        'available_slots' => $newAvailable,
                        'filled_slots' => $newFilled,
                        'is_full' => false
                    ]);
                }
            } catch (\Exception $slotError) {
                \Log::warning('Failed to update company slots: ' . $slotError->getMessage());
                // Continue even if slot update fails
            }
            
            DB::commit();
            
            \Log::info('Intern removed by HTI', [
                'intern_id' => $internId,
                'student_id' => $intern->student_id,
                'company_id' => $companyId,
                'reason' => $validated['reason'],
                'rating' => $validated['rating'],
            ]);
            
            return response()->json([
                'success' => true,
                'message' => 'Intern has been successfully removed',
                'data' => [
                    'intern_id' => $intern->id,
                    'student_name' => $intern->student_name,
                    'terminated_at' => now()->format('F d, Y g:i A'),
                    'performance_rating' => $validated['rating'],
                    'reason' => $validated['reason'],
                ],
            ]);
            
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error('HTI Remove Intern Error: ' . $e->getMessage(), [
                'intern_id' => $internId,
                'company_id' => $companyId,
                'trace' => $e->getTraceAsString()
            ]);
            return response()->json([
                'success' => false,
                'message' => 'Failed to remove intern: ' . $e->getMessage(),
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Set intern shift type and working hours
     */
    public function setInternShift(Request $request, $internId)
    {
        try {
            // Validate request
            $validated = $request->validate([
                'shift_type' => 'required|in:day,night',
                'start_time' => 'required|string|regex:/^([0-1]?[0-9]|2[0-3]):[0-5][0-9]$/',
                'end_time' => 'required|string|regex:/^([0-1]?[0-9]|2[0-3]):[0-5][0-9]$/',
                'required_hours' => 'nullable|numeric|min:1|max:24',
                'break_duration' => 'nullable|integer|min:0|max:180',
            ]);

            // Get HTI's company
            $companyId = $request->session()->get('hti_company_id');
            if (!$companyId) {
                return response()->json([
                    'success' => false,
                    'message' => 'No company associated with this HTI account'
                ], 403);
            }

            // Find the intern
            $intern = CompanyIntern::where('id', $internId)
                ->where('company_id', $companyId)
                ->first();

            if (!$intern) {
                return response()->json([
                    'success' => false,
                    'message' => 'Intern not found'
                ], 404);
            }

            // Calculate required hours if not provided
            $requiredHours = $validated['required_hours'] ?? 8.0;
            $breakDuration = $validated['break_duration'] ?? 60;

            // Update intern shift settings
            $intern->update([
                'shift_type' => $validated['shift_type'],
                'shift_start_time' => $validated['start_time'],
                'shift_end_time' => $validated['end_time'],
                'required_daily_hours' => $requiredHours,
                'working_hours' => [
                    'start_time' => $validated['start_time'],
                    'end_time' => $validated['end_time'],
                    'required_hours' => $requiredHours,
                    'break_duration' => $breakDuration,
                ],
            ]);

            \Log::info('Intern shift updated by HTI', [
                'intern_id' => $internId,
                'company_id' => $companyId,
                'shift_type' => $validated['shift_type'],
                'start_time' => $validated['start_time'],
                'end_time' => $validated['end_time'],
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Intern shift schedule updated successfully',
                'data' => [
                    'intern_id' => $intern->id,
                    'student_name' => $intern->student_name,
                    'shift_type' => $intern->shift_type,
                    'shift_display' => $intern->shift_display_name,
                    'start_time' => $validated['start_time'],
                    'end_time' => $validated['end_time'],
                    'required_hours' => $requiredHours,
                ],
            ]);

        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Validation failed',
                'errors' => $e->errors(),
            ], 422);
        } catch (\Exception $e) {
            \Log::error('HTI Set Intern Shift Error: ' . $e->getMessage(), [
                'intern_id' => $internId,
                'trace' => $e->getTraceAsString()
            ]);
            return response()->json([
                'success' => false,
                'message' => 'Failed to set intern shift: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Get intern attendance with undertime/overtime status
     */
    public function getInternAttendance(Request $request, $internId)
    {
        try {
            // Get HTI's company
            $companyId = $request->session()->get('hti_company_id');
            if (!$companyId) {
                return response()->json([
                    'success' => false,
                    'message' => 'No company associated with this HTI account'
                ], 403);
            }

            // Find the intern with working hours
            $intern = CompanyIntern::with(['user', 'attendanceRecords' => function($query) {
                $query->orderBy('date', 'desc')->limit(30);
            }])
            ->where('id', $internId)
            ->where('company_id', $companyId)
            ->first();

            if (!$intern) {
                return response()->json([
                    'success' => false,
                    'message' => 'Intern not found'
                ], 404);
            }

            // Process attendance records with undertime/overtime
            $attendanceData = $intern->attendanceRecords->map(function($record) use ($intern) {
                $hoursWorked = $record->total_hours ?? 0;
                $undertime = $intern->calculateUndertime($hoursWorked);
                $overtime = $intern->calculateOvertime($hoursWorked);
                
                $status = 'complete';
                $statusDetails = [];
                
                if ($undertime['is_undertime']) {
                    $status = 'undertime';
                    $statusDetails = [
                        'hours_short' => $undertime['hours_short'],
                        'required_hours' => $undertime['required_hours'],
                    ];
                } elseif ($overtime['is_overtime']) {
                    $status = 'overtime';
                    $statusDetails = [
                        'hours_excess' => $overtime['hours_excess'],
                        'required_hours' => $overtime['required_hours'],
                    ];
                }
                
                return [
                    'id' => $record->id,
                    'date' => $record->date,
                    'time_in' => $record->time_in,
                    'time_out' => $record->time_out,
                    'total_hours' => $hoursWorked,
                    'status' => $status,
                    'status_details' => $statusDetails,
                    'shift_type' => $intern->shift_type,
                    'required_hours' => $intern->required_daily_hours ?? 8.0,
                ];
            });

            // Calculate summary statistics
            $summary = [
                'total_days' => $attendanceData->count(),
                'complete_days' => $attendanceData->where('status', 'complete')->count(),
                'undertime_days' => $attendanceData->where('status', 'undertime')->count(),
                'overtime_days' => $attendanceData->where('status', 'overtime')->count(),
                'total_hours_worked' => $attendanceData->sum('total_hours'),
                'total_hours_short' => $attendanceData->where('status', 'undertime')->sum(function($item) {
                    return $item['status_details']['hours_short'] ?? 0;
                }),
                'total_hours_excess' => $attendanceData->where('status', 'overtime')->sum(function($item) {
                    return $item['status_details']['hours_excess'] ?? 0;
                }),
            ];

            return response()->json([
                'success' => true,
                'data' => [
                    'intern' => [
                        'id' => $intern->id,
                        'student_name' => $intern->student_name,
                        'student_id' => $intern->student_id,
                        'shift_type' => $intern->shift_type,
                        'shift_display' => $intern->shift_display_name,
                        'shift_start_time' => $intern->shift_start_time,
                        'shift_end_time' => $intern->shift_end_time,
                        'required_daily_hours' => $intern->required_daily_hours ?? 8.0,
                    ],
                    'attendance' => $attendanceData,
                    'summary' => $summary,
                ],
            ]);

        } catch (\Exception $e) {
            \Log::error('HTI Get Intern Attendance Error: ' . $e->getMessage(), [
                'intern_id' => $internId,
                'trace' => $e->getTraceAsString()
            ]);
            return response()->json([
                'success' => false,
                'message' => 'Failed to get intern attendance: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Get all interns attendance summary for HTI company
     */
    public function getCompanyAttendanceSummary(Request $request)
    {
        try {
            // Get HTI's company
            $companyId = $request->session()->get('hti_company_id');
            if (!$companyId) {
                return response()->json([
                    'success' => false,
                    'message' => 'No company associated with this HTI account'
                ], 403);
            }

            // Get date range from request (default to current month)
            $startDate = $request->input('start_date', now()->startOfMonth()->toDateString());
            $endDate = $request->input('end_date', now()->endOfMonth()->toDateString());

            // Get all active interns with attendance
            $interns = CompanyIntern::with(['attendanceRecords' => function($query) use ($startDate, $endDate) {
                $query->whereBetween('date', [$startDate, $endDate]);
            }])
            ->where('company_id', $companyId)
            ->where('status', 'active')
            ->get();

            $attendanceSummary = $interns->map(function($intern) use ($startDate, $endDate) {
                $records = $intern->attendanceRecords;
                
                $completeCount = 0;
                $undertimeCount = 0;
                $overtimeCount = 0;
                $totalHoursWorked = 0;
                $totalHoursShort = 0;
                $totalHoursExcess = 0;
                
                foreach ($records as $record) {
                    $hoursWorked = $record->total_hours ?? 0;
                    $totalHoursWorked += $hoursWorked;
                    
                    $undertime = $intern->calculateUndertime($hoursWorked);
                    $overtime = $intern->calculateOvertime($hoursWorked);
                    
                    if ($undertime['is_undertime']) {
                        $undertimeCount++;
                        $totalHoursShort += $undertime['hours_short'];
                    } elseif ($overtime['is_overtime']) {
                        $overtimeCount++;
                        $totalHoursExcess += $overtime['hours_excess'];
                    } else {
                        $completeCount++;
                    }
                }
                
                return [
                    'intern_id' => $intern->id,
                    'student_name' => $intern->student_name,
                    'student_id' => $intern->student_id,
                    'shift_type' => $intern->shift_type,
                    'shift_display' => $intern->shift_display_name,
                    'required_daily_hours' => $intern->required_daily_hours ?? 8.0,
                    'attendance_stats' => [
                        'total_days_present' => $records->count(),
                        'complete_days' => $completeCount,
                        'undertime_days' => $undertimeCount,
                        'overtime_days' => $overtimeCount,
                        'total_hours_worked' => round($totalHoursWorked, 2),
                        'total_hours_short' => round($totalHoursShort, 2),
                        'total_hours_excess' => round($totalHoursExcess, 2),
                    ],
                ];
            });

            // Calculate company-wide totals
            $companyTotals = [
                'total_interns' => $interns->count(),
                'day_shift_interns' => $interns->where('shift_type', 'day')->count(),
                'night_shift_interns' => $interns->where('shift_type', 'night')->count(),
                'total_days_recorded' => $attendanceSummary->sum('attendance_stats.total_days_present'),
                'total_complete_days' => $attendanceSummary->sum('attendance_stats.complete_days'),
                'total_undertime_days' => $attendanceSummary->sum('attendance_stats.undertime_days'),
                'total_overtime_days' => $attendanceSummary->sum('attendance_stats.overtime_days'),
                'total_hours_worked' => round($attendanceSummary->sum('attendance_stats.total_hours_worked'), 2),
                'total_hours_short' => round($attendanceSummary->sum('attendance_stats.total_hours_short'), 2),
                'total_hours_excess' => round($attendanceSummary->sum('attendance_stats.total_hours_excess'), 2),
            ];

            return response()->json([
                'success' => true,
                'data' => [
                    'period' => [
                        'start_date' => $startDate,
                        'end_date' => $endDate,
                    ],
                    'company_totals' => $companyTotals,
                    'interns' => $attendanceSummary,
                ],
            ]);

        } catch (\Exception $e) {
            \Log::error('HTI Get Company Attendance Summary Error: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString()
            ]);
            return response()->json([
                'success' => false,
                'message' => 'Failed to get attendance summary: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Manually trigger sync of orphaned applications for HTI company
     * This allows HTI to fix missing interns on demand
     */
    public function syncInterns(Request $request)
    {
        $companyId = $this->getCompanyId($request);
        
        if (!$companyId) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized - No company access',
            ], 401);
        }

        try {
            $company = Company::find($companyId);
            
            // Clear cache to ensure fresh data
            $cacheKey = "hti_company_interns:{$companyId}:all";
            Cache::forget($cacheKey);
            
            // Run the sync
            $this->syncOrphanedApplicationsForCompany($company);
            
            // Get updated count
            $internCount = CompanyIntern::forCompany($companyId)->count();
            
            return response()->json([
                'success' => true,
                'message' => 'Interns synchronized successfully',
                'company_name' => $company?->name ?? 'HTI Company',
                'company_id' => $companyId,
                'total_interns' => $internCount,
            ]);
        } catch (\Exception $e) {
            \Log::error('HTI Sync Interns Error: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to sync interns',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Get global attendance settings for HTI company
     */
    public function getAttendanceSettings(Request $request)
    {
        $companyId = $this->getCompanyId($request);
        
        if (!$companyId) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized',
            ], 401);
        }

        try {
            // Get settings from company metadata or use defaults
            $company = Company::find($companyId);
            $metadata = $company?->metadata ?? [];
            
            $settings = $metadata['attendance_settings'] ?? [
                'shift_type' => 'day',
                'shift_start_time' => '08:00',
                'shift_end_time' => '17:00',
                'required_daily_hours' => 8.0,
                'break_duration' => 60,
                'clock_in_grace' => 15,
                'clock_out_grace' => 15,
                // AM/PM Period Settings
                'enable_am_pm_periods' => false,
                'am_start_time' => '08:00',
                'am_end_time' => '12:00',
                'pm_start_time' => '13:00',
                'pm_end_time' => '17:00',
                'current_period' => 'am', // 'am' or 'pm'
                'auto_switch_period' => true, // automatically switch based on time
                'restrict_check_in_by_period' => true, // only allow check-in during current period
            ];
            
            return response()->json([
                'success' => true,
                'data' => $settings,
            ]);
        } catch (\Exception $e) {
            \Log::error('HTI Get Attendance Settings Error: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to get attendance settings',
            ], 500);
        }
    }

    /**
     * Save global attendance settings for HTI company
     */
    public function saveAttendanceSettings(Request $request)
    {
        $companyId = $this->getCompanyId($request);
        
        if (!$companyId) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized',
            ], 401);
        }

        $validated = $request->validate([
            'shift_type' => 'required|in:day,night',
            'shift_start_time' => 'required|string',
            'shift_end_time' => 'required|string',
            'required_daily_hours' => 'required|numeric|min:1|max:24',
            'break_duration' => 'required|integer|min:0|max:180',
            'clock_in_grace' => 'required|integer|min:0|max:120',
            'clock_out_grace' => 'required|integer|min:0|max:120',
            // AM/PM Period Settings
            'enable_am_pm_periods' => 'boolean',
            'am_start_time' => 'nullable|string',
            'am_end_time' => 'nullable|string',
            'pm_start_time' => 'nullable|string',
            'pm_end_time' => 'nullable|string',
            'current_period' => 'nullable|in:am,pm',
            'auto_switch_period' => 'boolean',
            'restrict_check_in_by_period' => 'boolean',
        ]);

        try {
            $company = Company::find($companyId);
            
            if (!$company) {
                return response()->json([
                    'success' => false,
                    'message' => 'Company not found',
                ], 404);
            }
            
            // Store settings in company metadata
            $metadata = $company->metadata ?? [];
            $metadata['attendance_settings'] = $validated;
            $company->metadata = $metadata;
            $company->save();
            
            // Clear cache
            Cache::forget("hti_company:{$companyId}:settings");
            
            return response()->json([
                'success' => true,
                'message' => 'Attendance settings saved successfully',
                'data' => $validated,
            ]);
        } catch (\Exception $e) {
            \Log::error('HTI Save Attendance Settings Error: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to save attendance settings',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Save attendance settings for specific intern
     */
    public function saveInternAttendanceSettings(Request $request, $internId)
    {
        $companyId = $this->getCompanyId($request);
        
        if (!$companyId) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized',
            ], 401);
        }

        $validated = $request->validate([
            'shift_type' => 'required|in:day,night',
            'shift_start_time' => 'required|string',
            'shift_end_time' => 'required|string',
            'required_daily_hours' => 'required|numeric|min:1|max:24',
        ]);

        try {
            $intern = CompanyIntern::forCompany($companyId)
                ->where('id', $internId)
                ->first();
            
            if (!$intern) {
                return response()->json([
                    'success' => false,
                    'message' => 'Intern not found',
                ], 404);
            }
            
            // Update intern shift settings
            $intern->shift_type = $validated['shift_type'];
            $intern->shift_start_time = $validated['shift_start_time'];
            $intern->shift_end_time = $validated['shift_end_time'];
            $intern->required_daily_hours = $validated['required_daily_hours'];
            
            // Update working_hours JSON
            $workingHours = $intern->working_hours ?? [];
            $workingHours['start_time'] = $validated['shift_start_time'];
            $workingHours['end_time'] = $validated['shift_end_time'];
            $workingHours['required_hours'] = $validated['required_daily_hours'];
            $intern->working_hours = $workingHours;
            
            $intern->save();
            
            // Clear cache to ensure fresh data on next load
            Cache::forget("hti_company_interns:{$companyId}:all");
            Cache::forget("hti_company_interns:{$companyId}:active");
            
            return response()->json([
                'success' => true,
                'message' => 'Intern attendance settings updated',
                'data' => [
                    'intern_id' => $intern->id,
                    'student_name' => $intern->student_name,
                    'settings' => $validated,
                ],
            ]);
        } catch (\Exception $e) {
            \Log::error('HTI Save Intern Attendance Settings Error: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to update intern settings',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Apply global attendance settings to all interns
     */
    public function applyGlobalAttendanceSettings(Request $request)
    {
        $companyId = $this->getCompanyId($request);
        
        if (!$companyId) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized',
            ], 401);
        }

        try {
            $company = Company::find($companyId);
            $metadata = $company?->metadata ?? [];
            $globalSettings = $metadata['attendance_settings'] ?? [
                'shift_type' => 'day',
                'shift_start_time' => '08:00',
                'shift_end_time' => '17:00',
                'required_daily_hours' => 8.0,
            ];
            
            // Get all active interns for this company
            $interns = CompanyIntern::forCompany($companyId)
                ->active()
                ->get();
            
            $updatedCount = 0;
            
            foreach ($interns as $intern) {
                $intern->shift_type = $globalSettings['shift_type'];
                $intern->shift_start_time = $globalSettings['shift_start_time'];
                $intern->shift_end_time = $globalSettings['shift_end_time'];
                $intern->required_daily_hours = $globalSettings['required_daily_hours'];
                
                // Update working_hours JSON
                $workingHours = $intern->working_hours ?? [];
                $workingHours['start_time'] = $globalSettings['shift_start_time'];
                $workingHours['end_time'] = $globalSettings['shift_end_time'];
                $workingHours['required_hours'] = $globalSettings['required_daily_hours'];
                $intern->working_hours = $workingHours;
                
                $intern->save();
                $updatedCount++;
            }
            
            return response()->json([
                'success' => true,
                'message' => 'Global settings applied to all interns',
                'updated_count' => $updatedCount,
            ]);
        } catch (\Exception $e) {
            \Log::error('HTI Apply Global Settings Error: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to apply global settings',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Get current AM/PM period status for the company
     * Used by RFID scanner to determine if attendance is allowed
     */
    public function getCurrentAttendancePeriod(Request $request)
    {
        $companyId = $this->getCompanyId($request);
        
        if (!$companyId) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized',
            ], 401);
        }

        try {
            $company = Company::find($companyId);
            $metadata = $company?->metadata ?? [];
            $settings = $metadata['attendance_settings'] ?? [];
            
            // Check if AM/PM periods are enabled
            $enableAmPm = $settings['enable_am_pm_periods'] ?? false;
            
            if (!$enableAmPm) {
                return response()->json([
                    'success' => true,
                    'data' => [
                        'enabled' => false,
                        'message' => 'AM/PM periods are not enabled. Attendance is allowed at any time.',
                        'current_period' => null,
                        'can_check_in' => true,
                        'can_check_out' => true,
                    ],
                ]);
            }
            
            $now = now();
            $currentTime = $now->format('H:i');
            
            // Get period settings
            $amStart = $settings['am_start_time'] ?? '08:00';
            $amEnd = $settings['am_end_time'] ?? '12:00';
            $pmStart = $settings['pm_start_time'] ?? '13:00';
            $pmEnd = $settings['pm_end_time'] ?? '17:00';
            $autoSwitch = $settings['auto_switch_period'] ?? true;
            $currentPeriod = $settings['current_period'] ?? 'am';
            $restrictCheckIn = $settings['restrict_check_in_by_period'] ?? true;
            
            // Determine current period based on time if auto-switch is enabled
            if ($autoSwitch) {
                if ($currentTime >= $amStart && $currentTime <= $amEnd) {
                    $currentPeriod = 'am';
                } elseif ($currentTime >= $pmStart && $currentTime <= $pmEnd) {
                    $currentPeriod = 'pm';
                } else {
                    // Outside of both periods - use last active period or default to AM
                    $currentPeriod = ($currentTime > $amEnd && $currentTime < $pmStart) ? 'transition' : ($currentTime > $pmEnd ? 'pm' : 'am');
                }
                
                // Update the current period in settings
                if ($currentPeriod !== 'transition' && $currentPeriod !== ($settings['current_period'] ?? 'am')) {
                    $metadata['attendance_settings']['current_period'] = $currentPeriod;
                    $company->metadata = $metadata;
                    $company->save();
                }
            }
            
            // Determine if check-in/check-out is allowed
            $isInAmPeriod = $currentTime >= $amStart && $currentTime <= $amEnd;
            $isInPmPeriod = $currentTime >= $pmStart && $currentTime <= $pmEnd;
            $isInAnyPeriod = $isInAmPeriod || $isInPmPeriod;
            
            $canCheckIn = !$restrictCheckIn || $isInAnyPeriod;
            $canCheckOut = true; // Check-out is always allowed
            
            return response()->json([
                'success' => true,
                'data' => [
                    'enabled' => true,
                    'current_period' => $currentPeriod,
                    'current_time' => $currentTime,
                    'am_period' => [
                        'start' => $amStart,
                        'end' => $amEnd,
                        'is_active' => $isInAmPeriod,
                    ],
                    'pm_period' => [
                        'start' => $pmStart,
                        'end' => $pmEnd,
                        'is_active' => $isInPmPeriod,
                    ],
                    'can_check_in' => $canCheckIn,
                    'can_check_out' => $canCheckOut,
                    'restrictions' => [
                        'check_in_restricted' => $restrictCheckIn,
                        'reason' => !$canCheckIn ? 'Current time is outside of allowed AM/PM periods' : null,
                    ],
                ],
            ]);
        } catch (\Exception $e) {
            \Log::error('HTI Get Current Period Error: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to get current period status',
                'error' => $e->getMessage(),
            ], 500);
        }
    }
}
