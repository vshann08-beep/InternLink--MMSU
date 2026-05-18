<?php

namespace App\Http\Controllers;

use App\Models\Certificate;
use App\Models\Company;
use App\Models\User;
use App\Models\CompanyIntern;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Log;

class CertificateController extends Controller
{
    /**
     * Get all certificates uploaded by HTI
     */
    public function getHTICertificates(Request $request): JsonResponse
    {
        try {
            $htiId = $request->session()->get('hti_id') ?? auth()->id();

            $certificates = Certificate::with(['student:id,name,student_id,email'])
                ->where('hti_id', $htiId)
                ->orderBy('created_at', 'desc')
                ->get()
                ->map(function ($cert) {
                    return [
                        'id' => $cert->id,
                        'title' => $cert->title,
                        'description' => $cert->description,
                        'certificate_type' => $cert->certificate_type,
                        'type_label' => $cert->getTypeLabel(),
                        'file_name' => $cert->file_name,
                        'file_size' => $cert->formatted_size,
                        'file_type' => $cert->file_type,
                        'file_icon' => $cert->getFileIcon(),
                        'file_url' => $cert->file_url,
                        'student' => $cert->student,
                        'issued_at' => $cert->issued_at->format('M d, Y'),
                        'issued_at_iso' => $cert->issued_at->toIso8601String(),
                        'expires_at' => $cert->expires_at?->format('M d, Y'),
                        'is_downloadable' => $cert->is_downloadable,
                        'is_viewable' => $cert->is_viewable,
                        'status_badge' => $cert->status_badge,
                        'student_viewed_at' => $cert->student_viewed_at?->format('M d, Y h:i A'),
                        'student_downloaded_at' => $cert->student_downloaded_at?->format('M d, Y h:i A'),
                        'created_at' => $cert->created_at->format('M d, Y'),
                    ];
                });

            return response()->json([
                'success' => true,
                'data' => $certificates,
            ]);
        } catch (\Exception $e) {
            Log::error('Failed to fetch HTI certificates: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch certificates',
            ], 500);
        }
    }

    /**
     * Get interns assigned to HTI for certificate upload
     */
    public function getHTIInterns(Request $request): JsonResponse
    {
        try {
            // Get HTI ID from session (primary) or auth
            $htiId = $request->session()->get('hti_id');

            if (!$htiId) {
                // Try to get from auth if session fails
                $user = auth()->user();
                if ($user && $user->role === 'hti') {
                    $htiId = $user->id;
                }
            }

            if (!$htiId) {
                Log::error('HTI ID not found in session or auth');
                return response()->json([
                    'success' => false,
                    'message' => 'Authentication required',
                ], 401);
            }

            Log::info('Fetching interns for HTI ID: ' . $htiId);

            $interns = CompanyIntern::with(['user:id,name,student_id,email'])
                ->where('company_id', $htiId)
                ->where('status', 'active')
                ->get()
                ->pluck('user')
                ->filter()
                ->values()
                ->map(function ($student) {
                    return [
                        'id' => $student->id,
                        'name' => $student->name,
                        'student_id' => $student->student_id,
                        'email' => $student->email,
                        'course' => $student->course ?? 'N/A',
                    ];
                });

            return response()->json([
                'success' => true,
                'data' => $interns,
            ]);
        } catch (\Exception $e) {
            Log::error('Failed to fetch HTI interns: ' . $e->getMessage());
            Log::error($e->getTraceAsString());
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch interns: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Upload certificate for student(s)
     */
    public function upload(Request $request): JsonResponse
    {
        try {
            $htiId = $request->session()->get('hti_id') ?? auth()->id();

            // Debug: Log all received data
            Log::info('Certificate upload request received');
            Log::info('HTI ID: ' . $htiId);
            Log::info('Request all: ' . json_encode($request->all()));
            Log::info('Student IDs: ' . json_encode($request->student_ids));
            Log::info('Has file: ' . ($request->hasFile('certificate_file') ? 'yes' : 'no'));
            Log::info('File info: ' . ($request->hasFile('certificate_file') ? json_encode([
                'name' => $request->file('certificate_file')->getClientOriginalName(),
                'type' => $request->file('certificate_file')->getMimeType(),
                'size' => $request->file('certificate_file')->getSize(),
            ]) : 'no file'));

            $validator = Validator::make($request->all(), [
                'title' => 'required|string|max:255',
                'description' => 'nullable|string|max:1000',
                'certificate_type' => 'required|in:completion,appreciation,excellence,other',
                'student_ids' => 'required|array|min:1',
                'student_ids.*' => 'integer|exists:users,id',
                'certificate_file' => 'required|file|max:10240',
                'issued_at' => 'required|date',
                'expires_at' => 'nullable|date|after:issued_at',
                'is_downloadable' => 'nullable|in:true,false,1,0,on,off',
                'is_viewable' => 'nullable|in:true,false,1,0,on,off',
            ]);

            if ($validator->fails()) {
                Log::error('Certificate upload validation failed: ' . json_encode($validator->errors()));
                Log::error('Request data: ' . json_encode($request->except(['certificate_file'])));
                return response()->json([
                    'success' => false,
                    'message' => 'Validation failed',
                    'errors' => $validator->errors(),
                ], 422);
            }

            // Handle file upload
            $file = $request->file('certificate_file');

            // Validate file type manually
            $allowedTypes = ['application/pdf', 'image/jpeg', 'image/png', 'image/jpg'];
            $fileMimeType = $file->getMimeType();

            if (!in_array($fileMimeType, $allowedTypes)) {
                Log::error('Invalid file type: ' . $fileMimeType);
                return response()->json([
                    'success' => false,
                    'message' => 'Invalid file type. Only PDF and images (JPG, PNG) are allowed.',
                ], 422);
            }

            $fileName = time() . '_' . preg_replace('/[^a-zA-Z0-9._-]/', '_', $file->getClientOriginalName());
            $filePath = $file->storeAs('certificates/' . $htiId, $fileName, 'public');

            Log::info('File uploaded successfully: ' . $filePath . ' (type: ' . $fileMimeType . ')');

            $certificates = [];

            // Create certificate for each student
            foreach ($request->student_ids as $studentId) {
                $certificate = Certificate::create([
                    'hti_id' => $htiId,
                    'student_id' => $studentId,
                    'title' => $request->title,
                    'description' => $request->description,
                    'file_path' => $filePath,
                    'file_name' => $file->getClientOriginalName(),
                    'file_type' => $file->getMimeType(),
                    'file_size' => $file->getSize(),
                    'certificate_type' => $request->certificate_type,
                    'issued_at' => $request->issued_at,
                    'expires_at' => $request->expires_at,
                    'is_downloadable' => $request->boolean('is_downloadable', true),
                    'is_viewable' => $request->boolean('is_viewable', true),
                ]);

                $certificates[] = $certificate;

                // Create notification for student
                $this->createNotification($studentId, $certificate);
            }

            return response()->json([
                'success' => true,
                'message' => count($certificates) > 1 
                    ? 'Certificates uploaded successfully for ' . count($certificates) . ' students'
                    : 'Certificate uploaded successfully',
                'data' => $certificates,
            ]);
        } catch (\Exception $e) {
            Log::error('Failed to upload certificate: ' . $e->getMessage());
            
            // Clean up uploaded file if exists
            if (isset($filePath) && Storage::disk('public')->exists($filePath)) {
                Storage::disk('public')->delete($filePath);
            }

            return response()->json([
                'success' => false,
                'message' => 'Failed to upload certificate: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Delete a certificate
     */
    public function delete(Request $request, int $id): JsonResponse
    {
        try {
            $htiId = $request->session()->get('hti_id') ?? auth()->id();

            $certificate = Certificate::where('id', $id)
                ->where('hti_id', $htiId)
                ->first();

            if (!$certificate) {
                return response()->json([
                    'success' => false,
                    'message' => 'Certificate not found',
                ], 404);
            }

            // Delete file
            if (Storage::disk('public')->exists($certificate->file_path)) {
                Storage::disk('public')->delete($certificate->file_path);
            }

            $certificate->delete();

            return response()->json([
                'success' => true,
                'message' => 'Certificate deleted successfully',
            ]);
        } catch (\Exception $e) {
            Log::error('Failed to delete certificate: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to delete certificate',
            ], 500);
        }
    }

    /**
     * Get student's certificates
     */
    public function getStudentCertificates(Request $request): JsonResponse
    {
        try {
            $studentId = $this->getAuthenticatedStudentId($request);
            
            if (!$studentId) {
                Log::error('Student authentication failed - cannot fetch certificates');
                return response()->json([
                    'success' => false,
                    'message' => 'Authentication required',
                ], 401);
            }
            
            Log::info('Fetching certificates for student user ID: ' . $studentId);

            $certificates = Certificate::with(['hti:id,name,company_code'])
                ->where('student_id', $studentId)
                ->where('is_viewable', true)
                ->orderBy('created_at', 'desc')
                ->get()
                ->map(function ($cert) {
                    return [
                        'id' => $cert->id,
                        'title' => $cert->title,
                        'description' => $cert->description,
                        'certificate_type' => $cert->certificate_type,
                        'type_label' => $cert->getTypeLabel(),
                        'file_name' => $cert->file_name,
                        'file_size' => $cert->formatted_size,
                        'file_type' => $cert->file_type,
                        'file_icon' => $cert->getFileIcon(),
                        'file_url' => $cert->file_url,
                        'hti' => $cert->hti,
                        'issued_at' => $cert->issued_at->format('M d, Y'),
                        'issued_at_iso' => $cert->issued_at->toIso8601String(),
                        'expires_at' => $cert->expires_at?->format('M d, Y'),
                        'is_downloadable' => $cert->is_downloadable,
                        'status_badge' => $cert->status_badge,
                        'is_new' => !$cert->student_viewed_at,
                        'created_at' => $cert->created_at->format('M d, Y'),
                    ];
                });

            // Count new certificates
            $newCount = $certificates->where('is_new', true)->count();

            Log::info('Found ' . $certificates->count() . ' certificates for student ' . $studentId . ', ' . $newCount . ' new');

            return response()->json([
                'success' => true,
                'data' => $certificates,
                'new_count' => $newCount,
            ]);
        } catch (\Exception $e) {
            Log::error('Failed to fetch student certificates: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch certificates',
            ], 500);
        }
    }

    /**
     * Get authenticated student ID from session
     */
    private function getAuthenticatedStudentId(Request $request): ?int
    {
        // Check if user is authenticated
        if (!$request->session()->get('authenticated', false)) {
            return null;
        }
        
        // Try to get user ID from session
        $userId = $request->session()->get('user_id');
        
        // Get user from database
        $user = null;
        if ($userId) {
            $user = User::find($userId);
        }
        
        // Fallback: try to get from student_id
        if (!$user) {
            $studentId = $request->session()->get('student_id');
            if ($studentId && $studentId !== 'N/A') {
                $user = User::where('student_id', $studentId)->first();
            }
        }
        
        return $user?->id;
    }

    /**
     * Download certificate
     */
    public function download(Request $request, int $id): JsonResponse
    {
        try {
            $studentId = $this->getAuthenticatedStudentId($request);
            
            if (!$studentId) {
                return response()->json([
                    'success' => false,
                    'message' => 'Authentication required',
                ], 401);
            }

            $certificate = Certificate::where('id', $id)
                ->where('student_id', $studentId)
                ->where('is_downloadable', true)
                ->first();

            if (!$certificate) {
                return response()->json([
                    'success' => false,
                    'message' => 'Certificate not found or not downloadable',
                ], 404);
            }

            // Mark as viewed and downloaded
            $certificate->markAsViewed();
            $certificate->markAsDownloaded();

            $filePath = storage_path('app/public/' . $certificate->file_path);

            if (!file_exists($filePath)) {
                return response()->json([
                    'success' => false,
                    'message' => 'File not found',
                ], 404);
            }

            return response()->json([
                'success' => true,
                'download_url' => $certificate->file_url,
                'file_name' => $certificate->file_name,
            ]);
        } catch (\Exception $e) {
            Log::error('Failed to download certificate: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to download certificate',
            ], 500);
        }
    }

    /**
     * Mark certificate as viewed
     */
    public function markAsViewed(Request $request, int $id): JsonResponse
    {
        try {
            $studentId = $this->getAuthenticatedStudentId($request);
            
            if (!$studentId) {
                return response()->json([
                    'success' => false,
                    'message' => 'Authentication required',
                ], 401);
            }

            $certificate = Certificate::where('id', $id)
                ->where('student_id', $studentId)
                ->first();

            if (!$certificate) {
                return response()->json([
                    'success' => false,
                    'message' => 'Certificate not found',
                ], 404);
            }

            $certificate->markAsViewed();

            return response()->json([
                'success' => true,
                'message' => 'Marked as viewed',
            ]);
        } catch (\Exception $e) {
            Log::error('Failed to mark certificate as viewed: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to update status',
            ], 500);
        }
    }

    /**
     * Get certificate statistics for HTI
     */
    public function getStatistics(Request $request): JsonResponse
    {
        try {
            $htiId = $request->session()->get('hti_id') ?? auth()->id();

            $total = Certificate::where('hti_id', $htiId)->count();
            $thisMonth = Certificate::where('hti_id', $htiId)
                ->whereMonth('created_at', now()->month)
                ->count();
            $downloaded = Certificate::where('hti_id', $htiId)
                ->whereNotNull('student_downloaded_at')
                ->count();
            $pending = Certificate::where('hti_id', $htiId)
                ->whereNull('student_viewed_at')
                ->count();

            $byType = Certificate::where('hti_id', $htiId)
                ->selectRaw('certificate_type, COUNT(*) as count')
                ->groupBy('certificate_type')
                ->pluck('count', 'certificate_type')
                ->toArray();

            return response()->json([
                'success' => true,
                'data' => [
                    'total' => $total,
                    'this_month' => $thisMonth,
                    'downloaded' => $downloaded,
                    'pending' => $pending,
                    'by_type' => $byType,
                ],
            ]);
        } catch (\Exception $e) {
            Log::error('Failed to fetch certificate statistics: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch statistics',
            ], 500);
        }
    }

    /**
     * Create notification for student
     */
    private function createNotification(int $studentId, Certificate $certificate): void
    {
        try {
            \App\Models\Notification::create([
                'student_id' => $studentId,
                'title' => 'New Certificate Available',
                'message' => "A new certificate '{$certificate->title}' has been uploaded for you.",
                'type' => 'certificate',
                'is_read' => false,
                'notifiable_type' => Certificate::class,
                'notifiable_id' => $certificate->id,
            ]);
        } catch (\Exception $e) {
            Log::error('Failed to create notification: ' . $e->getMessage());
        }
    }
}
