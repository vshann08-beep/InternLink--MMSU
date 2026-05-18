<?php

namespace App\Http\Controllers;

use App\Models\StudentDocFolder;
use App\Models\StudentDocFile;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class StudentDocumentationController extends Controller
{
    private function getStudentId()
    {
        // Return actual database user ID (integer), not student_id string
        // user_id is stored in session during login, student_id is the display identifier
        $sessionUserId = session('user_id');
        $authId = Auth::id();
        $finalId = $sessionUserId ?? $authId;
        
        \Log::debug('getStudentId debug', [
            'session_user_id' => $sessionUserId,
            'auth_id' => $authId,
            'final_id' => $finalId,
            'session_id' => session()->getId(),
            'authenticated' => Auth::check()
        ]);
        
        return $finalId;
    }

    /**
     * Get all folders for the authenticated student
     */
    public function getFolders()
    {
        try {
            $userId = $this->getStudentId();
            
            \Log::debug('getFolders called', ['user_id' => $userId]);

            if (!$userId) {
                \Log::warning('getFolders: Unauthorized - no user_id');
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized'
                ], 401);
            }

            $folders = StudentDocFolder::where('user_id', $userId)
                ->withCount('files')
                ->withSum('files', 'size')
                ->orderBy('created_at', 'desc')
                ->get();

            return response()->json([
                'success' => true,
                'folders' => $folders->map(function ($folder) {
                    return [
                        'id' => $folder->id,
                        'name' => $folder->name,
                        'description' => $folder->description,
                        'color' => $folder->color,
                        'file_count' => $folder->files_count ?? 0,
                        'total_size' => $this->formatSize($folder->files_sum_size ?? 0),
                        'created_at' => $folder->created_at->format('M d, Y'),
                    ];
                })
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch folders',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Create a new folder
     */
    public function createFolder(Request $request)
    {
        try {
            $userId = $this->getStudentId();

            if (!$userId) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized'
                ], 401);
            }

            $validated = $request->validate([
                'name' => 'required|string|max:100',
                'description' => 'nullable|string|max:500',
                'color' => 'nullable|string|size:7|regex:/^#[0-9A-Fa-f]{6}$/',
            ]);

            $folder = StudentDocFolder::create([
                'user_id' => $userId,
                'name' => $validated['name'],
                'description' => $validated['description'] ?? null,
                'color' => $validated['color'] ?? '#4CAF50',
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Folder created successfully',
                'folder' => [
                    'id' => $folder->id,
                    'name' => $folder->name,
                    'description' => $folder->description,
                    'color' => $folder->color,
                    'file_count' => 0,
                    'total_size' => '0 B',
                    'created_at' => $folder->created_at->format('M d, Y'),
                ]
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to create folder',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Update a folder
     */
    public function updateFolder(Request $request, $id)
    {
        try {
            $userId = $this->getStudentId();
            $folder = StudentDocFolder::where('id', $id)
                ->where('user_id', $userId)
                ->first();

            if (!$folder) {
                return response()->json([
                    'success' => false,
                    'message' => 'Folder not found'
                ], 404);
            }

            $validated = $request->validate([
                'name' => 'required|string|max:100',
                'description' => 'nullable|string|max:500',
                'color' => 'nullable|string|size:7|regex:/^#[0-9A-Fa-f]{6}$/',
            ]);

            $folder->update($validated);

            return response()->json([
                'success' => true,
                'message' => 'Folder updated successfully',
                'folder' => [
                    'id' => $folder->id,
                    'name' => $folder->name,
                    'description' => $folder->description,
                    'color' => $folder->color,
                ]
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to update folder',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Delete a folder
     */
    public function deleteFolder($id)
    {
        try {
            $userId = $this->getStudentId();
            $folder = StudentDocFolder::where('id', $id)
                ->where('user_id', $userId)
                ->first();

            if (!$folder) {
                return response()->json([
                    'success' => false,
                    'message' => 'Folder not found'
                ], 404);
            }

            // Delete associated files from storage
            foreach ($folder->files as $file) {
                Storage::delete($file->file_path);
            }

            $folder->delete();

            return response()->json([
                'success' => true,
                'message' => 'Folder deleted successfully'
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to delete folder',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get files in a folder
     */
    public function getFiles($folderId)
    {
        try {
            $userId = $this->getStudentId();

            $folder = StudentDocFolder::where('id', $folderId)
                ->where('user_id', $userId)
                ->first();

            if (!$folder) {
                return response()->json([
                    'success' => false,
                    'message' => 'Folder not found'
                ], 404);
            }

            $files = StudentDocFile::where('folder_id', $folderId)
                ->where('user_id', $userId)
                ->orderBy('created_at', 'desc')
                ->get();

            // Count missing files for warning
            $missingCount = $files->filter(fn($f) => $f->is_missing)->count();

            return response()->json([
                'success' => true,
                'folder' => [
                    'id' => $folder->id,
                    'name' => $folder->name,
                    'color' => $folder->color,
                ],
                'files' => $files->map(function ($file) {
                    return [
                        'id' => $file->id,
                        'name' => $file->name,
                        'original_name' => $file->original_name,
                        'description' => $file->description,
                        'mime_type' => $file->mime_type,
                        'size' => $file->formatted_size,
                        'file_type' => $file->file_type,
                        'icon_class' => $file->getIconClass(),
                        'url' => $file->url,
                        'preview_url' => $file->getPreviewUrl(),
                        'is_image' => $file->isImage(),
                        'file_exists' => $file->file_exists,
                        'is_missing' => $file->is_missing,
                        'created_at' => $file->created_at->format('M d, Y g:i A'),
                    ];
                }),
                'warnings' => $missingCount > 0 ? [
                    'missing_files_count' => $missingCount,
                    'message' => "{$missingCount} file(s) are missing from storage and may need to be re-uploaded."
                ] : null
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch files',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Upload a file
     */
    public function uploadFile(Request $request)
    {
        try {
            $userId = $this->getStudentId();

            \Log::info('File upload started', [
                'user_id' => $userId,
                'folder_id' => $request->input('folder_id'),
                'has_file' => $request->hasFile('file')
            ]);

            if (!$userId) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized'
                ], 401);
            }

            $validated = $request->validate([
                'folder_id' => 'required|integer|exists:student_doc_folders,id',
                'file' => 'required|file|max:51200', // 50MB max
                'description' => 'nullable|string|max:500',
            ]);

            // Verify folder belongs to user
            $folder = StudentDocFolder::where('id', $validated['folder_id'])
                ->where('user_id', $userId)
                ->first();

            if (!$folder) {
                return response()->json([
                    'success' => false,
                    'message' => 'Folder not found'
                ], 404);
            }

            $uploadedFile = $request->file('file');
            $originalName = $uploadedFile->getClientOriginalName();
            $mimeType = $uploadedFile->getMimeType();
            $size = $uploadedFile->getSize();

            // Determine file type
            $fileType = $this->determineFileType($mimeType);

            // Generate unique filename
            $extension = $uploadedFile->getClientOriginalExtension();
            $filename = uniqid() . '_' . time() . '.' . $extension;

            // Ensure directory exists
            $directory = 'student_documents/' . $userId . '/' . $folder->id;
            Storage::disk('public')->makeDirectory($directory);

            $path = $uploadedFile->storeAs($directory, $filename, 'public');

            $file = StudentDocFile::create([
                'folder_id' => $validated['folder_id'],
                'user_id' => $userId,
                'name' => $originalName,
                'original_name' => $originalName,
                'file_path' => $path,
                'mime_type' => $mimeType,
                'size' => $size,
                'description' => $validated['description'] ?? null,
                'file_type' => $fileType,
            ]);

            return response()->json([
                'success' => true,
                'message' => 'File uploaded successfully',
                'file' => [
                    'id' => $file->id,
                    'name' => $file->name,
                    'original_name' => $file->original_name,
                    'description' => $file->description,
                    'mime_type' => $file->mime_type,
                    'size' => $file->formatted_size,
                    'file_type' => $file->file_type,
                    'icon_class' => $file->getIconClass(),
                    'url' => $file->url,
                    'preview_url' => $file->getPreviewUrl(),
                    'is_image' => $file->isImage(),
                    'created_at' => $file->created_at->format('M d, Y g:i A'),
                ]
            ]);
        } catch (ValidationException $e) {
            \Log::warning('File upload validation failed', [
                'errors' => $e->errors(),
                'user_id' => $userId ?? null
            ]);
            return response()->json([
                'success' => false,
                'message' => 'Validation failed: ' . collect($e->errors())->flatten()->first(),
                'errors' => $e->errors()
            ], 422);
        } catch (\Exception $e) {
            \Log::error('File upload error', [
                'message' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
                'user_id' => $userId ?? null,
                'request_data' => $request->all()
            ]);
            return response()->json([
                'success' => false,
                'message' => 'Failed to upload file: ' . $e->getMessage(),
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Replace/Re-upload a file
     */
    public function replaceFile(Request $request, $id)
    {
        try {
            $userId = $this->getStudentId();

            if (!$userId) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized'
                ], 401);
            }

            $file = StudentDocFile::where('id', $id)
                ->where('user_id', $userId)
                ->first();

            if (!$file) {
                return response()->json([
                    'success' => false,
                    'message' => 'File not found'
                ], 404);
            }

            $validated = $request->validate([
                'file' => 'required|file|max:51200', // 50MB max
            ]);

            $uploadedFile = $request->file('file');
            $originalName = $uploadedFile->getClientOriginalName();
            $mimeType = $uploadedFile->getMimeType();
            $size = $uploadedFile->getSize();

            // Determine file type
            $fileType = $this->determineFileType($mimeType);

            // Delete old file from storage
            Storage::delete($file->file_path);

            // Generate new unique filename
            $extension = $uploadedFile->getClientOriginalExtension();
            $filename = uniqid() . '_' . time() . '.' . $extension;
            $path = $uploadedFile->storeAs('student_documents/' . $userId . '/' . $file->folder_id, $filename, 'public');

            // Update file record
            $file->update([
                'name' => $originalName,
                'original_name' => $originalName,
                'file_path' => $path,
                'mime_type' => $mimeType,
                'size' => $size,
                'file_type' => $fileType,
            ]);

            return response()->json([
                'success' => true,
                'message' => 'File replaced successfully',
                'file' => [
                    'id' => $file->id,
                    'name' => $file->name,
                    'original_name' => $file->original_name,
                    'description' => $file->description,
                    'mime_type' => $file->mime_type,
                    'size' => $file->formatted_size,
                    'file_type' => $file->file_type,
                    'icon_class' => $file->getIconClass(),
                    'url' => $file->url,
                    'preview_url' => $file->getPreviewUrl(),
                    'is_image' => $file->isImage(),
                    'created_at' => $file->created_at->format('M d, Y g:i A'),
                    'updated_at' => $file->updated_at->format('M d, Y g:i A'),
                ]
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to replace file',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Delete a file
     */
    public function deleteFile($id)
    {
        try {
            $userId = $this->getStudentId();
            $file = StudentDocFile::where('id', $id)
                ->where('user_id', $userId)
                ->first();

            if (!$file) {
                return response()->json([
                    'success' => false,
                    'message' => 'File not found'
                ], 404);
            }

            Storage::delete($file->file_path);
            $file->delete();

            return response()->json([
                'success' => true,
                'message' => 'File deleted successfully'
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to delete file',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Update file description
     */
    public function updateFile(Request $request, $id)
    {
        try {
            $userId = $this->getStudentId();
            $file = StudentDocFile::where('id', $id)
                ->where('user_id', $userId)
                ->first();

            if (!$file) {
                return response()->json([
                    'success' => false,
                    'message' => 'File not found'
                ], 404);
            }

            $validated = $request->validate([
                'description' => 'nullable|string|max:500',
            ]);

            $file->update($validated);

            return response()->json([
                'success' => true,
                'message' => 'File updated successfully',
                'file' => [
                    'id' => $file->id,
                    'description' => $file->description,
                ]
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to update file',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get storage stats for the student
     */
    public function getStorageStats()
    {
        try {
            $userId = $this->getStudentId();

            if (!$userId) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized'
                ], 401);
            }

            $totalFiles = StudentDocFile::where('user_id', $userId)->count();
            $totalSize = StudentDocFile::where('user_id', $userId)->sum('size');
            $folderCount = StudentDocFolder::where('user_id', $userId)->count();

            return response()->json([
                'success' => true,
                'stats' => [
                    'total_files' => $totalFiles,
                    'total_size' => $this->formatSize($totalSize),
                    'total_size_bytes' => $totalSize,
                    'folder_count' => $folderCount,
                    'max_file_size' => '50 MB',
                    'allowed_types' => ['Images', 'Documents', 'Videos'],
                ]
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to get storage stats',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Helper: Determine file type from MIME type
     */
    private function determineFileType($mimeType): string
    {
        if (str_starts_with($mimeType, 'image/')) {
            return 'image';
        }
        if (str_starts_with($mimeType, 'video/')) {
            return 'video';
        }
        if (in_array($mimeType, [
            'application/pdf',
            'application/msword',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'application/vnd.ms-excel',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'application/vnd.ms-powerpoint',
            'application/vnd.openxmlformats-officedocument.presentationml.presentation',
            'text/plain',
        ])) {
            return 'document';
        }
        return 'other';
    }

    /**
     * Helper: Format size in human readable format
     */
    private function formatSize($bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB'];
        $unitIndex = 0;

        while ($bytes >= 1024 && $unitIndex < count($units) - 1) {
            $bytes /= 1024;
            $unitIndex++;
        }

        return round($bytes, 2) . ' ' . $units[$unitIndex];
    }

    /**
     * Serve a file with proper authorization check
     */
    public function serveFile($path)
    {
        $userId = $this->getStudentId();
        $currentUser = auth()->user();

        // Extract the file path from the URL parameter
        // The path from file_path column already starts with 'student_documents/'
        $fullPath = storage_path('app/public/' . $path);
        $basePath = realpath(storage_path('app/public/student_documents'));
        $realPath = realpath($fullPath);

        \Log::debug('serveFile request', [
            'path' => $path,
            'full_path' => $fullPath,
            'base_path' => $basePath,
            'real_path' => $realPath,
            'user_id' => $userId,
            'auth_user' => $currentUser?->email ?? 'guest',
            'auth_role' => $currentUser?->role ?? 'none',
            'file_exists' => file_exists($fullPath)
        ]);

        // Security check: ensure path is within storage directory
        if (!$realPath || !str_starts_with($realPath, $basePath)) {
            \Log::warning('Invalid file path - security violation', [
                'path' => $path,
                'real_path' => $realPath,
                'base_path' => $basePath
            ]);
            abort(404, 'Invalid file path');
        }

        // Check if file exists physically
        if (!file_exists($fullPath)) {
            \Log::warning('Missing file requested', [
                'path' => $path,
                'full_path' => $fullPath,
                'ip' => request()->ip(),
                'user' => $currentUser?->email ?? 'guest'
            ]);

            // Return a 404 image placeholder for image requests
            if (str_contains(request()->header('Accept', ''), 'image/') || 
                preg_match('/\.(jpg|jpeg|png|gif|webp)$/i', $path)) {
                // Generate a simple SVG placeholder
                $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="400" height="300" viewBox="0 0 400 300">
                    <rect width="400" height="300" fill="#f0f0f0"/>
                    <text x="50%" y="45%" text-anchor="middle" font-family="Arial" font-size="18" fill="#666">
                        File Not Found
                    </text>
                    <text x="50%" y="55%" text-anchor="middle" font-family="Arial" font-size="12" fill="#999">
                        The file may have been moved or deleted
                    </text>
                </svg>';
                return response($svg, 404)->header('Content-Type', 'image/svg+xml');
            }

            return response()->json([
                'error' => 'File not found',
                'message' => 'The file you are trying to access has been moved or deleted. Please contact your coordinator to re-upload the file.',
                'file_path' => $path,
                'suggestion' => 'If you are the owner, please re-upload this file through the documentation system.'
            ], 404);
        }

        // Authorization check: verify the file belongs to the requesting user or user has elevated permissions
        // Allow coordinators and admins to access any file
        $isCoordinator = $currentUser && $currentUser->role === 'coordinator';
        $isAdmin = $currentUser && $currentUser->role === 'admin';
        
        // If user is coordinator or admin, skip ownership check
        if (!$isCoordinator && !$isAdmin) {
            // For students, verify ownership by extracting user_id from path
            // Path format: student_documents/{user_id}/{folder_id}/{filename}
            // Or: student_documents/{username}/{folder_id}/{filename}
            $pathParts = explode('/', $path);
            
            if (count($pathParts) >= 2) {
                $pathIdentifier = $pathParts[1];
                
                // Check if numeric user_id matches
                if (is_numeric($pathIdentifier)) {
                    $fileUserId = (int) $pathIdentifier;
                    $isOwner = $userId === $fileUserId;
                    
                    if (!$isOwner) {
                        \Log::warning('Unauthorized file access attempt - numeric mismatch', [
                            'path' => $path,
                            'requested_by' => $userId,
                            'file_owner' => $fileUserId,
                            'ip' => request()->ip()
                        ]);
                        abort(403, 'Unauthorized access to file');
                    }
                } else {
                    // Username-based path - check if current user's identifier matches
                    // This handles legacy username-based file storage
                    $currentUserIdentifier = $currentUser?->student_id ?? $currentUser?->email ?? '';
                    $usernameMatches = str_contains($currentUserIdentifier, $pathIdentifier) || 
                                     str_contains($pathIdentifier, str_replace(['@', '.'], '_', $currentUserIdentifier));
                    
                    if (!$usernameMatches && $userId) {
                        // Also check by looking up the file in database
                        $fileRecord = StudentDocFile::where('file_path', $path)->first();
                        if ($fileRecord && $fileRecord->user_id !== $userId) {
                            \Log::warning('Unauthorized file access attempt - username mismatch', [
                                'path' => $path,
                                'requested_by' => $userId,
                                'path_identifier' => $pathIdentifier,
                                'ip' => request()->ip()
                            ]);
                            abort(403, 'Unauthorized access to file');
                        }
                    }
                }
            }
        }

        // Get MIME type for proper Content-Type header
        $mimeType = mime_content_type($fullPath) ?: 'application/octet-stream';

        // Determine if file should be displayed inline (images and PDFs)
        $isInline = str_starts_with($mimeType, 'image/') || $mimeType === 'application/pdf';

        // Build response with proper headers for preview functionality
        $response = response()->file($fullPath, [
            'Content-Type' => $mimeType,
            'Content-Disposition' => $isInline ? 'inline' : 'attachment',
            'Cache-Control' => 'public, max-age=86400',
            'Expires' => now()->addDay()->toRfc7231String(),
        ]);

        // Add comprehensive CORS headers for cross-domain compatibility
        $response->headers->set('Access-Control-Allow-Origin', '*');
        $response->headers->set('Access-Control-Allow-Methods', 'GET, OPTIONS');
        $response->headers->set('Access-Control-Allow-Headers', 'Content-Type, Authorization, X-CSRF-TOKEN, X-Requested-With');
        $response->headers->set('Access-Control-Allow-Credentials', 'true');
        $response->headers->set('Access-Control-Max-Age', '86400');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Frame-Options', 'SAMEORIGIN');

        return $response;
    }
}
