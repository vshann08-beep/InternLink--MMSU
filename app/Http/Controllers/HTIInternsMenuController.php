<?php

namespace App\Http\Controllers;

use App\Models\Application;
use App\Models\Company;
use App\Models\CompanyIntern;
use App\Models\CompanyRecommendation;
use App\Models\StudentDocument;
use App\Models\StudentProgress;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Optimized HTI Interns Menu Controller
 * Features:
 * - Real-time data aggregation from all sources
 * - Smart caching with automatic invalidation
 * - Unified view of accepted interns and recommendations
 * - Optimized database queries
 */
class HTIInternsMenuController extends Controller
{
    /**
     * Get unified interns data - REAL TIME
     * Combines: Accepted Applications + Recommendations + CompanyInterns
     */
    public function getUnifiedInternsData(Request $request)
    {
        $companyId = $this->getCompanyId($request);
        
        if (!$companyId) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized - No company access',
            ], 401);
        }

        $startTime = microtime(true);
        
        try {
            $company = Company::find($companyId);
            $forceRefresh = $request->query('refresh', false);
            $lastSyncTimestamp = $request->query('last_sync', null);
            
            Log::info('HTI Interns Menu - Real-time data request', [
                'company_id' => $companyId,
                'company_name' => $company?->name,
                'force_refresh' => $forceRefresh,
                'last_sync' => $lastSyncTimestamp,
            ]);

            // Step 1: Auto-sync any orphaned applications (ensures data consistency)
            $syncedCount = $this->syncOrphanedApplicationsForCompany($company);
            
            // Step 2: Check if we have new data since last sync
            $hasNewData = $this->checkForNewData($companyId, $lastSyncTimestamp);
            
            // Step 3: Build cache key based on company and sync status
            $cacheKey = "hti_unified_interns:{$companyId}:v2";
            
            // Clear cache if forced or new data detected
            if ($forceRefresh || $hasNewData || $syncedCount > 0) {
                Cache::forget($cacheKey);
                Log::info('Cache cleared due to new data or force refresh', [
                    'reason' => $forceRefresh ? 'force' : ($hasNewData ? 'new_data' : 'sync'),
                ]);
            }
            
            // Step 4: Get unified data (cached for 15 seconds only - near real-time)
            $data = Cache::remember($cacheKey, 15, function () use ($companyId, $company) {
                return $this->aggregateInternsData($companyId, $company);
            });
            
            $executionTime = round((microtime(true) - $startTime) * 1000, 2);
            
            return response()->json([
                'success' => true,
                'data' => $data['data'],
                'summary' => $data['summary'],
                'metadata' => [
                    'company_name' => $company?->name ?? 'HTI Company',
                    'company_id' => $companyId,
                    'synced_orphaned' => $syncedCount,
                    'execution_time_ms' => $executionTime,
                    'from_cache' => !$forceRefresh && !$hasNewData && Cache::has($cacheKey),
                    'timestamp' => now()->toISOString(),
                ],
            ]);
            
        } catch (\Exception $e) {
            Log::error('HTI Unified Interns Error: ' . $e->getMessage(), [
                'company_id' => $companyId ?? null,
                'trace' => $e->getTraceAsString(),
            ]);
            
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch interns data',
                'error' => $e->getMessage(),
            ], 500);
        }
    }
    
    /**
     * Aggregate interns data from all sources
     */
    private function aggregateInternsData(int $companyId, ?Company $company): array
    {
        Log::info('Starting data aggregation', [
            'company_id' => $companyId,
            'company_name' => $company?->name,
        ]);
        
        // Get all sources in parallel using efficient queries
        $sources = [
            'company_interns' => $this->getCompanyInternsData($companyId),
            'recommendations' => $this->getRecommendationsData($companyId, $company?->name),
            'applications' => $this->getAcceptedApplicationsData($companyId, $company?->name),
        ];
        
        Log::info('Data sources retrieved', [
            'company_interns_count' => count($sources['company_interns']),
            'recommendations_count' => count($sources['recommendations']),
            'applications_count' => count($sources['applications']),
            'company_interns_ids' => collect($sources['company_interns'])->pluck('student_id')->toArray(),
            'recommendations_ids' => collect($sources['recommendations'])->pluck('student_id')->toArray(),
            'applications_ids' => collect($sources['applications'])->pluck('student_id')->toArray(),
        ]);
        
        // Merge and deduplicate by student_id
        $allInterns = collect([]);
        $processedStudentIds = [];
        
        // Priority 1: CompanyInterns (official records)
        foreach ($sources['company_interns'] as $intern) {
            $studentId = $intern['student_id'];
            if (!in_array($studentId, $processedStudentIds)) {
                $allInterns->push([
                    ...$intern,
                    'source' => 'company_intern',
                    'source_priority' => 1,
                ]);
                $processedStudentIds[] = $studentId;
            }
        }
        
        // Priority 2: Accepted Recommendations
        foreach ($sources['recommendations'] as $rec) {
            $studentId = $rec['student_id'];
            if (!in_array($studentId, $processedStudentIds)) {
                $allInterns->push([
                    ...$rec,
                    'source' => 'recommendation',
                    'source_priority' => 2,
                ]);
                $processedStudentIds[] = $studentId;
            }
        }
        
        // Priority 3: Accepted Applications (fallback)
        foreach ($sources['applications'] as $app) {
            $studentId = $app['student_id'];
            if (!in_array($studentId, $processedStudentIds)) {
                $allInterns->push([
                    ...$app,
                    'source' => 'application',
                    'source_priority' => 3,
                ]);
                $processedStudentIds[] = $studentId;
            }
        }
        
        // Sort by approved_at descending (newest first)
        $sortedInterns = $allInterns->sortByDesc('approved_at_timestamp')->values();
        
        // Calculate summary
        $summary = [
            'total' => $sortedInterns->count(),
            'active' => $sortedInterns->where('status', 'active')->count(),
            'completed' => $sortedInterns->where('status', 'completed')->count(),
            'terminated' => $sortedInterns->where('status', 'terminated')->count(),
            'from_recommendations' => $sortedInterns->where('source', 'recommendation')->count(),
            'from_applications' => $sortedInterns->where('source', 'application')->count(),
            'official_records' => $sortedInterns->where('source', 'company_intern')->count(),
        ];
        
        Log::info('Data aggregation complete', [
            'total_interns' => $summary['total'],
            'all_student_ids' => $sortedInterns->pluck('student_id')->toArray(),
            'summary' => $summary,
        ]);
        
        return [
            'data' => $sortedInterns->values()->toArray(),
            'summary' => $summary,
        ];
    }
    
    /**
     * Get company interns with optimized eager loading
     */
    private function getCompanyInternsData(int $companyId): array
    {
        return CompanyIntern::forCompany($companyId)
            ->with(['user', 'progress'])
            ->orderBy('approved_at', 'desc')
            ->get()
            ->map(function ($intern) {
                // Resync with latest User data before formatting
                $this->resyncInternWithUserData($intern);
                // Refresh to get updated data
                $intern->refresh();
                return $this->formatInternData($intern, 'company_intern');
            })
            ->toArray();
    }
    
    /**
     * Get accepted recommendations for this company
     */
    private function getRecommendationsData(int $companyId, ?string $companyName): array
    {
        if (!$companyName) {
            return [];
        }
        
        return CompanyRecommendation::where('company_id', $companyId)
            ->where('status', 'accepted')
            ->with(['student', 'coordinator'])
            ->orderBy('responded_at', 'desc')
            ->get()
            ->map(function ($rec) {
                // Use student's field_of_focus as position if recommendation position is empty
                $position = $rec->position;
                if (empty($position)) {
                    $fieldOfFocus = $rec->student?->field_of_focus;
                    // Handle array field_of_focus
                    if (is_array($fieldOfFocus) && !empty($fieldOfFocus)) {
                        $position = implode(', ', $fieldOfFocus);
                    } else {
                        $position = $fieldOfFocus ?: 'Intern';
                    }
                }
                
                return [
                    'id' => 'rec_' . $rec->id,
                    'student_id' => $rec->student_id,
                    'student_name' => $rec->student?->name ?? 'Unknown',
                    'student_email' => $rec->student?->email,
                    'student_phone' => $rec->student?->phone,
                    'position' => $position,
                    'department' => $rec->student?->department ?? 'General',
                    'status' => 'active',
                    'status_display' => 'Active (Via Recommendation)',
                    'status_color' => 'blue',
                    'approved_at' => $rec->responded_at?->format('F d, Y'),
                    'approved_at_timestamp' => $rec->responded_at?->timestamp,
                    'start_date' => $rec->student?->start_date?->format('F d, Y'),
                    'end_date' => $rec->student?->end_date?->format('F d, Y'),
                    'credentials' => [
                        'name' => $rec->student?->name,
                        'email' => $rec->student?->email,
                        'phone' => $rec->student?->phone,
                        'student_id' => $rec->student_id,
                        'department' => $rec->student?->department,
                        'course' => $rec->student?->course,
                        'gender' => $rec->student?->gender,
                        'field_of_focus' => is_array($rec->student?->field_of_focus) 
                            ? $rec->student->field_of_focus 
                            : ($rec->student?->field_of_focus ? [$rec->student->field_of_focus] : []),
                    ],
                    'recommendation_details' => [
                        'coordinator_name' => $rec->coordinator?->name,
                        'recommended_at' => $rec->created_at?->format('F d, Y'),
                        'message' => $rec->message,
                    ],
                    'progress' => [
                        'total_hours_worked' => 0,
                        'hours_required' => 486,
                        'completion_percentage' => 0,
                        'days_present' => 0,
                        'days_absent' => 0,
                    ],
                    'documents_count' => 0,
                    'verified_documents_count' => 0,
                ];
            })
            ->toArray();
    }
    
    /**
     * Get accepted applications for this company - STRICT MATCHING ONLY
     * Only returns students who ACTUALLY applied to THIS specific company
     */
    private function getAcceptedApplicationsData(int $companyId, ?string $companyName): array
    {
        if (!$companyName) {
            return [];
        }
        
        $companyNameLower = strtolower($companyName);
        
        // First, get all accepted applications
        $allAcceptedApps = Application::where('status', 'accepted')
            ->orderBy('updated_at', 'desc')
            ->get();
        
        // Filter applications that match this company - STRICT MATCHING ONLY
        // Only students who ACTUALLY applied to THIS company should be included
        $matchedApps = $allAcceptedApps->filter(function ($app) use ($companyName, $companyNameLower) {
            $appCompanyName = $app->company_name;
            $appCompanyNameLower = strtolower($appCompanyName);
            
            // Check 1: Exact match (case-insensitive) - PRIMARY MATCH
            if ($appCompanyNameLower === $companyNameLower) {
                return true;
            }
            
            // Check 2: Company ID match in application metadata (if available)
            $appMetadata = $app->metadata ?? [];
            if (is_array($appMetadata) && isset($appMetadata['company_id'])) {
                // Get company to verify
                $appCompanyId = $appMetadata['company_id'];
                $company = Company::find($appCompanyId);
                if ($company && strtolower($company->name) === $companyNameLower) {
                    return true;
                }
            }
            
            // Reject - student applied to a DIFFERENT company
            return false;
        });
        
        // Get existing student IDs to avoid duplicates
        $existingStudentIds = CompanyIntern::forCompany($companyId)
            ->pluck('student_id')
            ->toArray();
        
        return $matchedApps
            ->reject(function ($app) use ($existingStudentIds) {
                return in_array($app->student_id, $existingStudentIds);
            })
            ->map(function ($app) {
                $user = User::where('student_id', $app->student_id)->first();
                
                // Use student's field_of_focus as position if application position is empty
                $position = $app->position;
                if (empty($position)) {
                    $position = $user?->field_of_focus ?? 'Intern';
                }
                
                return [
                    'id' => 'app_' . $app->id,
                    'student_id' => $app->student_id,
                    'student_name' => $app->student_name,
                    'student_email' => $app->student_email,
                    'student_phone' => $user?->phone,
                    'position' => $position,
                    'department' => $user?->department ?? 'General',
                    'status' => 'active',
                    'status_display' => 'Active (Via Application)',
                    'status_color' => 'green',
                    'approved_at' => $app->updated_at?->format('F d, Y'),
                    'approved_at_timestamp' => $app->updated_at?->timestamp,
                    'start_date' => $user?->start_date?->format('F d, Y'),
                    'end_date' => $user?->end_date?->format('F d, Y'),
                    'credentials' => [
                        'name' => $app->student_name,
                        'email' => $app->student_email,
                        'phone' => $user?->phone,
                        'student_id' => $app->student_id,
                        'department' => $user?->department,
                        'course' => $user?->course,
                        'gender' => $user?->gender,
                        'field_of_focus' => $user?->field_of_focus,
                    ],
                    'application_details' => [
                        'notes' => $app->notes,
                        'applied_at' => $app->created_at?->format('F d, Y'),
                    ],
                    'progress' => [
                        'total_hours_worked' => 0,
                        'hours_required' => 486,
                        'completion_percentage' => 0,
                        'days_present' => 0,
                        'days_absent' => 0,
                    ],
                    'documents_count' => 0,
                    'verified_documents_count' => 0,
                ];
            })
            ->values()
            ->toArray();
    }
    
    /**
     * Format intern data consistently
     */
    private function formatInternData(CompanyIntern $intern, string $source): array
    {
        // Get live user data for accurate department and position
        $user = $intern->user;
        
        // Prioritize live User data for department (sync from enrollment)
        $department = $user?->department ?? $intern->department ?? 'General';
        
        // Use position from CompanyIntern, or fall back to field_of_focus, or 'Intern'
        $position = $intern->position;
        if (empty($position)) {
            $fieldOfFocus = $user?->field_of_focus;
            if (is_array($fieldOfFocus) && !empty($fieldOfFocus)) {
                $position = implode(', ', $fieldOfFocus);
            } else {
                $position = $fieldOfFocus ?: 'Intern';
            }
        }
        
        return [
            'id' => $intern->id,
            'student_id' => $intern->student_id,
            'student_name' => $intern->student_name,
            'student_email' => $intern->student_email,
            'student_phone' => $intern->student_phone,
            'position' => $position,
            'department' => $department,
            'status' => $intern->status,
            'status_display' => $intern->status_display_name,
            'status_color' => $intern->status_badge_color,
            'approved_at' => $intern->approved_at?->format('F d, Y'),
            'approved_at_timestamp' => $intern->approved_at?->timestamp,
            'start_date' => $intern->start_date?->format('F d, Y'),
            'end_date' => $intern->end_date?->format('F d, Y'),
            'rfid_registered' => $intern->rfid_registered,
            'rfid_tag' => $intern->rfid_tag,
            'performance_rating' => $intern->performance_rating,
            'credentials' => [
                'name' => $intern->student_name,
                'email' => $intern->student_email,
                'phone' => $intern->student_phone,
                'student_id' => $intern->student_id,
                'department' => $intern->user?->department ?? $intern->credentials_snapshot['department'] ?? null,
                'course' => $intern->user?->course ?? $intern->credentials_snapshot['course'] ?? null,
                'gender' => $intern->user?->gender ?? $intern->credentials_snapshot['gender'] ?? null,
                'field_of_focus' => is_array($intern->user?->field_of_focus) 
                    ? $intern->user->field_of_focus 
                    : ($intern->user?->field_of_focus 
                        ? [$intern->user->field_of_focus] 
                        : ($intern->credentials_snapshot['field_of_focus'] ?? [])),
            ],
            'progress' => [
                'total_hours_worked' => $intern->progress?->total_hours_worked ?? 0,
                'hours_required' => $intern->progress?->hours_required ?? 486,
                'completion_percentage' => $intern->progress?->completion_percentage ?? 0,
                'days_present' => $intern->progress?->days_present ?? 0,
                'days_absent' => $intern->progress?->days_absent ?? 0,
            ],
            'documents_count' => $intern->documents()->count(),
            'verified_documents_count' => $intern->documents()->where('status', 'verified')->count(),
            'source' => $source,
            'source_priority' => 1,
        ];
    }
    
    /**
     * Resync CompanyIntern record with fresh User data
     * Updates department and position if User data has changed
     */
    private function resyncInternWithUserData(CompanyIntern $intern): void
    {
        $user = $intern->user;
        if (!$user) {
            return;
        }
        
        $needsUpdate = false;
        $updates = [];
        
        // Check if department needs sync (prioritize User's department from enrollment)
        if ($user->department && $intern->department !== $user->department) {
            $updates['department'] = $user->department;
            $needsUpdate = true;
        }
        
        // Check if position needs sync (use field_of_focus if position is empty)
        if (empty($intern->position) && $user->field_of_focus) {
            $fieldOfFocus = $user->field_of_focus;
            if (is_array($fieldOfFocus) && !empty($fieldOfFocus)) {
                $updates['position'] = implode(', ', $fieldOfFocus);
            } else {
                $updates['position'] = $fieldOfFocus;
            }
            $needsUpdate = true;
        }
        
        // Update credentials_snapshot with latest User data
        $currentSnapshot = $intern->credentials_snapshot ?? [];
        $newSnapshot = array_merge($currentSnapshot, [
            'department' => $user->department,
            'course' => $user->course,
            'field_of_focus' => $user->field_of_focus,
            'gender' => $user->gender,
            'phone' => $user->phone,
        ]);
        
        if ($currentSnapshot !== $newSnapshot) {
            $updates['credentials_snapshot'] = $newSnapshot;
            $needsUpdate = true;
        }
        
        if ($needsUpdate) {
            $intern->update($updates);
            Log::info('Resynced CompanyIntern with User data', [
                'intern_id' => $intern->id,
                'student_id' => $intern->student_id,
                'updates' => array_keys($updates),
            ]);
        }
    }
    
    /**
     * Check if there are new records since last sync
     */
    private function checkForNewData(int $companyId, ?string $lastSyncTimestamp): bool
    {
        if (!$lastSyncTimestamp) {
            return true;
        }
        
        try {
            $lastSync = \Carbon\Carbon::parse($lastSyncTimestamp);
            
            // Check CompanyInterns
            $newInterns = CompanyIntern::forCompany($companyId)
                ->where('created_at', '>', $lastSync)
                ->exists();
            
            // Check Recommendations
            $newRecommendations = CompanyRecommendation::where('company_id', $companyId)
                ->where('responded_at', '>', $lastSync)
                ->where('status', 'accepted')
                ->exists();
            
            return $newInterns || $newRecommendations;
            
        } catch (\Exception $e) {
            return true; // If error, assume new data exists
        }
    }
    
    /**
     * Sync orphaned accepted applications AND recommendations to CompanyIntern records
     * IMPROVED: Better company name matching
     */
    private function syncOrphanedApplicationsForCompany(?Company $company): int
    {
        if (!$company) {
            return 0;
        }

        try {
            $syncedCount = 0;
            $companyNameLower = strtolower($company->name);
            
            // SYNC 1: Accepted Applications with improved matching
            // Get all accepted applications first
            $allAcceptedApps = Application::where('status', 'accepted')->get();
            
            // Filter applications that match this company - STRICT MATCHING ONLY
            // Only students who ACTUALLY applied to THIS company should be registered
            $acceptedApps = $allAcceptedApps->filter(function ($app) use ($company, $companyNameLower) {
                $appCompanyNameLower = strtolower($app->company_name);
                
                // Check 1: Exact match (case-insensitive) - PRIMARY MATCH
                if ($appCompanyNameLower === $companyNameLower) {
                    return true;
                }
                
                // Check 2: Company ID match in application metadata (if available)
                $appMetadata = $app->metadata ?? [];
                if (is_array($appMetadata) && isset($appMetadata['company_id'])) {
                    if ($appMetadata['company_id'] == $company->id) {
                        return true;
                    }
                }
                
                // Reject - student applied to a DIFFERENT company
                return false;
            });

            Log::info('Found accepted applications for sync', [
                'company_id' => $company->id,
                'company_name' => $company->name,
                'total_accepted_apps' => $allAcceptedApps->count(),
                'matched_apps' => $acceptedApps->count(),
            ]);

            foreach ($acceptedApps as $application) {
                $existingIntern = CompanyIntern::where('application_id', $application->id)
                    ->orWhere(function ($query) use ($application, $company) {
                        $query->where('student_id', $application->student_id)
                            ->where('company_id', $company->id);
                    })
                    ->first();

                if ($existingIntern) {
                    continue;
                }

                $user = User::where('student_id', $application->student_id)
                    ->orWhere('email', $application->student_email)
                    ->first();

                CompanyIntern::create([
                    'company_id' => $company->id,
                    'student_id' => $application->student_id,
                    'user_id' => $user?->id,
                    'application_id' => $application->id,
                    'approved_by' => 1,
                    'position' => $application->position ?: ($user?->field_of_focus ?: 'Intern'),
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
                        'field_of_focus' => $user?->field_of_focus,
                    ],
                ]);

                $syncedCount++;
                Log::info('Synced orphaned application to CompanyIntern', [
                    'application_id' => $application->id,
                    'student_id' => $application->student_id,
                    'company_id' => $company->id,
                ]);
            }
            
            // SYNC 2: Accepted Recommendations (without existing CompanyIntern)
            $acceptedRecs = CompanyRecommendation::where('company_id', $company->id)
                ->where('status', 'accepted')
                ->whereNotIn('student_id', function ($query) use ($company) {
                    $query->select('student_id')
                        ->from('company_interns')
                        ->where('company_id', $company->id);
                })
                ->with(['student'])
                ->get();
            
            foreach ($acceptedRecs as $recommendation) {
                $user = $recommendation->student;
                
                CompanyIntern::create([
                    'company_id' => $company->id,
                    'student_id' => $recommendation->student_id,
                    'user_id' => $user?->id,
                    'application_id' => null, // From recommendation, not application
                    'approved_by' => $recommendation->coordinator_id ?? 1,
                    'position' => $recommendation->position ?: ($user?->field_of_focus ?: 'Intern'),
                    'department' => $user?->department ?? 'General',
                    'student_email' => $user?->email ?? $recommendation->student?->email,
                    'student_phone' => $user?->phone,
                    'student_name' => $user?->name ?? 'Unknown',
                    'status' => 'active',
                    'approved_at' => $recommendation->responded_at ?? now(),
                    'start_date' => $user?->start_date ?? $recommendation->responded_at ?? now(),
                    'end_date' => $user?->end_date,
                    'credentials_snapshot' => [
                        'name' => $user?->name,
                        'email' => $user?->email,
                        'student_id' => $recommendation->student_id,
                        'department' => $user?->department,
                        'course' => $user?->course,
                        'gender' => $user?->gender,
                        'phone' => $user?->phone,
                        'field_of_focus' => $user?->field_of_focus,
                    ],
                ]);

                $syncedCount++;
                Log::info('Synced orphaned recommendation to CompanyIntern', [
                    'recommendation_id' => $recommendation->id,
                    'student_id' => $recommendation->student_id,
                    'company_id' => $company->id,
                ]);
            }

            if ($syncedCount > 0) {
                Cache::forget("hti_unified_interns:{$company->id}:v2");
                Log::info("Synced {$syncedCount} orphaned records total", [
                    'company_id' => $company->id,
                    'company_name' => $company->name,
                ]);
            }
            
            return $syncedCount;
            
        } catch (\Exception $e) {
            Log::error('Error syncing orphaned records: ' . $e->getMessage());
            return 0;
        }
    }
    
    /**
     * Debug endpoint to verify data sources for a company
     */
    public function debugDataSources(Request $request)
    {
        $companyId = $this->getCompanyId($request);
        
        if (!$companyId) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized - No company access',
                'auth_debug' => [
                    'auth_check' => auth()->check(),
                    'auth_user_class' => auth()->check() ? get_class(auth()->user()) : null,
                    'auth_id' => auth()->id(),
                ],
            ], 401);
        }

        try {
            $company = Company::find($companyId);
            
            // Get raw counts from all sources
            $companyInternsCount = CompanyIntern::forCompany($companyId)->count();
            $acceptedRecommendationsCount = CompanyRecommendation::where('company_id', $companyId)
                ->where('status', 'accepted')
                ->count();
            $acceptedRecommendations = CompanyRecommendation::where('company_id', $companyId)
                ->where('status', 'accepted')
                ->with(['student'])
                ->get(['id', 'student_id', 'status', 'responded_at', 'company_id']);
            
            // Check accepted applications with flexible matching
            $allAcceptedApps = Application::where('status', 'accepted')->get();
            
            $matchedApps = $allAcceptedApps->filter(function ($app) use ($company) {
                if (!$company?->name) return false;
                
                $appCompanyNameLower = strtolower($app->company_name);
                $companyNameLower = strtolower($company->name);
                
                // Check 1: Exact match (case-insensitive)
                if ($appCompanyNameLower === $companyNameLower) {
                    return true;
                }
                
                // Check 2: Application name contains company name
                if (str_contains($appCompanyNameLower, $companyNameLower)) {
                    return true;
                }
                
                // Check 3: Company name contains application name
                if (str_contains($companyNameLower, $appCompanyNameLower)) {
                    return true;
                }
                
                // Check 4: Word-by-word matching
                $appWords = array_filter(explode(' ', $appCompanyNameLower), fn($w) => strlen($w) > 3);
                $companyWords = array_filter(explode(' ', $companyNameLower), fn($w) => strlen($w) > 3);
                
                $matchedWords = 0;
                foreach ($appWords as $appWord) {
                    foreach ($companyWords as $companyWord) {
                        if (str_contains($appWord, $companyWord) || str_contains($companyWord, $appWord)) {
                            $matchedWords++;
                        }
                    }
                }
                
                return $matchedWords >= 2;
            });
            
            $acceptedAppsCount = $matchedApps->count();
            $matchedAppDetails = $matchedApps->map(fn($a) => ['id' => $a->id, 'student' => $a->student_name, 'company' => $a->company_name])->toArray();
            
            // Get student IDs from each source
            $companyInternStudentIds = CompanyIntern::forCompany($companyId)->pluck('student_id')->toArray();
            $recommendationStudentIds = $acceptedRecommendations->pluck('student_id')->toArray();
            
            return response()->json([
                'success' => true,
                'company' => [
                    'id' => $companyId,
                    'name' => $company?->name,
                    'company_code' => $company?->company_code,
                ],
                'auth_info' => [
                    'auth_check' => auth()->check(),
                    'auth_user_class' => auth()->check() ? get_class(auth()->user()) : null,
                    'auth_id' => auth()->id(),
                ],
                'sources' => [
                    'company_interns' => [
                        'count' => $companyInternsCount,
                        'student_ids' => $companyInternStudentIds,
                    ],
                    'accepted_recommendations' => [
                        'count' => $acceptedRecommendationsCount,
                        'student_ids' => $recommendationStudentIds,
                        'details' => $acceptedRecommendations->map(fn($r) => [
                            'id' => $r->id,
                            'student_id' => $r->student_id,
                            'student_name' => $r->student?->name,
                            'status' => $r->status,
                            'responded_at' => $r->responded_at,
                        ]),
                    ],
                    'accepted_applications' => [
                        'count' => $acceptedAppsCount,
                        'matched_applications' => $matchedAppDetails,
                    ],
                ],
                'missing_recommendations' => array_diff($recommendationStudentIds, $companyInternStudentIds),
            ]);
            
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Debug error: ' . $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ], 500);
        }
    }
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
            if ($user instanceof Company) {
                return $user->id;
            }
            // If the user has a company_id (for User model with HTI role)
            if (isset($user->company_id)) {
                return $user->company_id;
            }
        }
        
        // Try to get from default guard
        $companyId = auth()->id();
        if ($companyId && auth()->user() instanceof Company) {
            return $companyId;
        }
        
        return null;
    }
    
    /**
     * Get real-time updates (for polling)
     */
    public function getRealtimeUpdates(Request $request)
    {
        $companyId = $this->getCompanyId($request);
        
        if (!$companyId) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }
        
        $lastCheck = $request->query('last_check');
        
        try {
            $hasUpdates = $this->checkForNewData($companyId, $lastCheck);
            
            if ($hasUpdates) {
                // Return fresh data
                $data = $this->getUnifiedInternsData($request);
                return $data;
            }
            
            return response()->json([
                'success' => true,
                'has_updates' => false,
                'timestamp' => now()->toISOString(),
            ]);
            
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error checking for updates',
            ], 500);
        }
    }

    /**
     * Rate an intern's performance (1-5 stars)
     * Optimized: Single query update with cache invalidation
     */
    public function rateIntern(Request $request, $internId)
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
            'rating' => 'required|integer|min:1|max:5',
            'notes' => 'nullable|string|max:1000',
        ]);

        try {
            // Find and update in single query
            $intern = CompanyIntern::forCompany($companyId)
                ->where('id', $internId)
                ->first();
            
            if (!$intern) {
                return response()->json([
                    'success' => false,
                    'message' => 'Intern not found',
                ], 404);
            }
            
            // Update performance rating
            $intern->update([
                'performance_rating' => $validated['rating'],
                'evaluation_notes' => $validated['notes'] ?? $intern->evaluation_notes,
            ]);
            
            // Clear cache to reflect changes immediately
            Cache::forget("hti_unified_interns:{$companyId}:v2");
            
            // Create notification for student (async - don't wait)
            try {
                $ratingLabel = match($validated['rating']) {
                    1 => 'Poor - Needs significant improvement',
                    2 => 'Fair - Below expectations',
                    3 => 'Good - Meets expectations',
                    4 => 'Very Good - Exceeds expectations',
                    5 => 'Excellent - Outstanding performance',
                    default => 'Not rated'
                };
                
                // Get the student user to ensure we use the correct student_id
                // Try multiple lookup methods
                $studentUser = null;
                
                // Method 1: Lookup by intern's student_id
                $studentUser = \App\Models\User::where('student_id', $intern->student_id)->first();
                
                // Method 2: If not found and intern has user_id, lookup by that
                if (!$studentUser && $intern->user_id) {
                    $studentUser = \App\Models\User::find($intern->user_id);
                }
                
                // Method 3: Try looking up by email if available
                if (!$studentUser && $intern->student_email) {
                    $studentUser = \App\Models\User::where('email', $intern->student_email)->first();
                }
                
                // Determine the target student_id to use
                $targetStudentId = $studentUser?->student_id ?? $intern->student_id;
                
                Log::info('Creating performance rating notification', [
                    'intern_student_id' => $intern->student_id,
                    'intern_user_id' => $intern->user_id,
                    'intern_email' => $intern->student_email,
                    'user_student_id' => $studentUser?->student_id,
                    'user_ojt_id' => $studentUser?->ojt_intern_id,
                    'target_student_id' => $targetStudentId,
                    'user_found' => $studentUser ? 'yes' : 'no',
                ]);
                
                $notification = \App\Models\Notification::create([
                    'student_id' => $targetStudentId,
                    'title' => 'Performance Rating Updated',
                    'message' => "Your performance has been rated {$validated['rating']}/5: {$ratingLabel}",
                    'type' => 'performance_rated',
                    'notifiable_type' => CompanyIntern::class,
                    'notifiable_id' => $intern->id,
                    'data' => [
                        'rating' => $validated['rating'],
                        'rating_label' => $ratingLabel,
                        'notes' => $validated['notes'] ?? null,
                        'company_name' => Company::find($companyId)?->name ?? 'Company',
                    ],
                ]);
                
                Log::info('Performance rating notification created successfully', [
                    'notification_id' => $notification->id,
                    'student_id' => $targetStudentId,
                ]);
            } catch (\Exception $e) {
                Log::error('Failed to create rating notification: ' . $e->getMessage(), [
                    'exception' => $e,
                    'intern_id' => $internId,
                    'student_id' => $intern->student_id,
                ]);
            }
            
            Log::info('Intern performance rated', [
                'intern_id' => $internId,
                'student_id' => $intern->student_id,
                'rating' => $validated['rating'],
            ]);
            
            return response()->json([
                'success' => true,
                'message' => 'Performance rating updated successfully',
                'data' => [
                    'intern_id' => $intern->id,
                    'student_name' => $intern->student_name,
                    'rating' => $validated['rating'],
                    'rating_label' => $ratingLabel ?? 'Not rated',
                ],
            ]);
            
        } catch (\Exception $e) {
            Log::error('Error rating intern: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to update rating: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Remove an intern with reason and performance rating
     * Optimized: Transactions, notifications, and slot management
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
                DB::rollBack();
                return response()->json([
                    'success' => false,
                    'message' => 'Intern not found or already removed',
                ], 404);
            }
            
            // Prevent duplicate terminated records
            $existingTerminated = CompanyIntern::where('company_id', $companyId)
                ->where('student_id', $intern->student_id)
                ->where('status', 'terminated')
                ->where('id', '!=', $intern->id)
                ->first();
            
            if ($existingTerminated) {
                $existingTerminated->delete();
            }
            
            // Store removal metadata
            $metadata = $intern->metadata ?? [];
            $metadata['removed_at'] = now()->toISOString();
            $metadata['removed_by'] = $request->session()->get('hti_name') ?? 'HTI Admin';
            $metadata['removal_reason'] = $validated['reason'];
            $metadata['removal_rating'] = $validated['rating'];
            $metadata['removal_notes'] = $validated['notes'] ?? null;
            
            // Update intern record
            $intern->update([
                'status' => 'terminated',
                'performance_rating' => $validated['rating'],
                'evaluation_notes' => $validated['reason'] . ($validated['notes'] ? "\n\nNotes: " . $validated['notes'] : ""),
                'end_date' => now(),
                'metadata' => $metadata,
            ]);
            
            // Update associated application
            if ($intern->application_id) {
                Application::where('id', $intern->application_id)->update([
                    'status' => 'terminated',
                    'notes' => "Terminated by HTI on " . now()->format('F d, Y') . ". Reason: " . $validated['reason'],
                ]);
            }
            
            // Create notification for student with detailed info
            $ratingLabel = match($validated['rating']) {
                1 => 'Poor - Needs significant improvement',
                2 => 'Fair - Below expectations',
                3 => 'Good - Meets expectations',
                4 => 'Very Good - Exceeds expectations',
                5 => 'Excellent - Outstanding performance',
                default => 'Not rated'
            };
            
            $company = Company::find($companyId);
            
            try {
                \App\Models\Notification::create([
                    'student_id' => $intern->student_id,
                    'title' => 'Removed from Internship - ' . ($company?->name ?? 'Company'),
                    'message' => "You have been removed from your internship. Reason: " . $validated['reason'] . ". Rating: " . $validated['rating'] . "/5",
                    'type' => 'intern_removed',
                    'notifiable_type' => CompanyIntern::class,
                    'notifiable_id' => $intern->id,
                    'data' => [
                        'company_name' => $company?->name ?? 'Unknown Company',
                        'company_id' => $companyId,
                        'reason' => $validated['reason'],
                        'rating' => $validated['rating'],
                        'rating_label' => $ratingLabel,
                        'notes' => $validated['notes'] ?? null,
                        'removed_at' => now()->toISOString(),
                        'position' => $intern->position,
                        'start_date' => $intern->start_date?->format('F d, Y'),
                        'end_date' => now()->format('F d, Y'),
                    ],
                ]);
            } catch (\Exception $e) {
                Log::warning('Failed to create removal notification: ' . $e->getMessage());
            }
            
            // Increment available slots
            if ($company) {
                $newAvailable = min($company->total_slots, $company->available_slots + 1);
                $newFilled = max(0, $company->filled_slots - 1);
                
                $company->update([
                    'available_slots' => $newAvailable,
                    'filled_slots' => $newFilled,
                    'is_full' => false,
                ]);
            }
            
            // Clear cache
            Cache::forget("hti_unified_interns:{$companyId}:v2");
            
            DB::commit();
            
            Log::info('Intern removed by HTI', [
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
            Log::error('HTI Remove Intern Error: ' . $e->getMessage(), [
                'intern_id' => $internId,
                'company_id' => $companyId,
            ]);
            return response()->json([
                'success' => false,
                'message' => 'Failed to remove intern: ' . $e->getMessage(),
            ], 500);
        }
    }
}
