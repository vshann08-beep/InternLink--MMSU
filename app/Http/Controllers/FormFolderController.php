<?php

namespace App\Http\Controllers;

use App\Models\FormFolder;
use App\Models\FormFile;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class FormFolderController extends Controller
{
    /**
     * Get all form folders for students (with files)
     */
    public function getStudentFolders(Request $request)
    {
        try {
            $folders = FormFolder::with(['files' => function ($query) {
                $query->where('is_active', true)->orderBy('created_at', 'desc');
            }])
                ->where('is_active', true)
                ->orderBy('created_at', 'desc')
                ->get();

            $formattedFolders = $folders->map(function ($folder) {
                return [
                    'id' => 'folder_' . $folder->id,
                    'name' => $folder->name,
                    'description' => $folder->description,
                    'files' => $folder->files->map(function ($file) {
                        return [
                            'id' => $file->id,
                            'name' => $file->name,
                            'description' => $file->description,
                            'type' => $file->extension,
                            'size' => $file->size,
                            'uploadDate' => $file->created_at->format('Y-m-d'),
                            'filename' => $file->original_filename,
                            'path' => $this->getAbsoluteFileUrl($file->file_path),
                            'downloadCount' => $file->download_count
                        ];
                    })
                ];
            });

            return response()->json([
                'success' => true,
                'folders' => $formattedFolders
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to load folders',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get all form folders for coordinators (with full details)
     */
    public function getCoordinatorFolders(Request $request)
    {
        try {
            $coordinatorId = $request->session()->get('coordinator_id') ?? Auth::id();
            $user = \App\Models\User::find($coordinatorId);
            $department = $user?->department ?? $request->session()->get('department');

            $folders = FormFolder::with(['files' => function ($query) {
                $query->orderBy('created_at', 'desc');
            }])
                ->where(function ($query) use ($coordinatorId, $department) {
                    $query->where('coordinator_id', $coordinatorId)
                        ->orWhere('department', $department);
                })
                ->where('is_active', true)
                ->orderBy('created_at', 'desc')
                ->get();

            $formattedFolders = $folders->map(function ($folder) {
                return [
                    'id' => 'folder_' . $folder->id,
                    'name' => $folder->name,
                    'description' => $folder->description,
                    'createdAt' => $folder->created_at->format('Y-m-d'),
                    'files' => $folder->files->map(function ($file) {
                        return [
                            'id' => $file->id,
                            'name' => $file->name,
                            'description' => $file->description,
                            'type' => $file->extension,
                            'size' => $file->size,
                            'uploadDate' => $file->created_at->format('Y-m-d'),
                            'filename' => $file->original_filename,
                            'path' => $this->getAbsoluteFileUrl($file->file_path),
                            'downloadCount' => $file->download_count
                        ];
                    })
                ];
            });

            return response()->json([
                'success' => true,
                'folders' => $formattedFolders
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to load folders',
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
            $validated = $request->validate([
                'name' => 'required|string|max:50',
                'description' => 'nullable|string|max:200'
            ]);

            $coordinatorId = $request->session()->get('coordinator_id') ?? Auth::id();
            $user = \App\Models\User::find($coordinatorId);

            $folder = FormFolder::create([
                'name' => $validated['name'],
                'description' => $validated['description'] ?? null,
                'coordinator_id' => $coordinatorId,
                'department' => $user?->department ?? $request->session()->get('department'),
                'is_active' => true
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Folder created successfully',
                'folder' => [
                    'id' => 'folder_' . $folder->id,
                    'name' => $folder->name,
                    'description' => $folder->description,
                    'createdAt' => $folder->created_at->format('Y-m-d'),
                    'files' => []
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
            // Extract numeric ID from 'folder_X' format
            $folderId = str_replace('folder_', '', $id);

            $folder = FormFolder::findOrFail($folderId);

            $coordinatorId = $request->session()->get('coordinator_id') ?? Auth::id();
            $user = \App\Models\User::find($coordinatorId);
            $department = $user?->department ?? $request->session()->get('department');

            // Check if coordinator owns this folder or is in same department
            if ($folder->coordinator_id !== $coordinatorId && $folder->department !== $department) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized'
                ], 403);
            }

            $validated = $request->validate([
                'name' => 'required|string|max:50',
                'description' => 'nullable|string|max:200'
            ]);

            $folder->update([
                'name' => $validated['name'],
                'description' => $validated['description'] ?? null
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Folder updated successfully',
                'folder' => [
                    'id' => 'folder_' . $folder->id,
                    'name' => $folder->name,
                    'description' => $folder->description,
                    'createdAt' => $folder->created_at->format('Y-m-d'),
                    'files' => $folder->files->map(function ($file) {
                        return [
                            'id' => $file->id,
                            'name' => $file->name,
                            'description' => $file->description,
                            'type' => $file->extension,
                            'size' => $file->size,
                            'uploadDate' => $file->created_at->format('Y-m-d'),
                            'filename' => $file->original_filename,
                            'path' => $this->getAbsoluteFileUrl($file->file_path),
                            'downloadCount' => $file->download_count
                        ];
                    })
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
     * Delete a folder (soft delete)
     */
    public function deleteFolder(Request $request, $id)
    {
        try {
            // Extract numeric ID from 'folder_X' format
            $folderId = str_replace('folder_', '', $id);

            $folder = FormFolder::findOrFail($folderId);

            $coordinatorId = $request->session()->get('coordinator_id') ?? Auth::id();
            $user = \App\Models\User::find($coordinatorId);
            $department = $user?->department ?? $request->session()->get('department');

            // Check if coordinator owns this folder or is in same department
            if ($folder->coordinator_id !== $coordinatorId && $folder->department !== $department) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized'
                ], 403);
            }

            // Delete all associated files from storage
            foreach ($folder->files as $file) {
                if (Storage::exists('public/' . $file->file_path)) {
                    Storage::delete('public/' . $file->file_path);
                }
                $file->delete();
            }

            // Soft delete the folder
            $folder->is_active = false;
            $folder->save();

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
     * Upload a file to a folder
     */
    public function uploadFile(Request $request, $id)
    {
        try {
            // Extract numeric ID from 'folder_X' format
            $folderId = str_replace('folder_', '', $id);

            $folder = FormFolder::findOrFail($folderId);

            $coordinatorId = $request->session()->get('coordinator_id') ?? Auth::id();
            $user = \App\Models\User::find($coordinatorId);
            $department = $user?->department ?? $request->session()->get('department');

            // Check if coordinator owns this folder or is in same department
            if ($folder->coordinator_id !== $coordinatorId && $folder->department !== $department) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized'
                ], 403);
            }

            $validated = $request->validate([
                'name' => 'required|string|max:100',
                'description' => 'nullable|string|max:200',
                'file' => 'required|file|mimes:pdf|max:10240' // Max 10MB, PDF only
            ]);

            $uploadedFile = $request->file('file');

            // Generate unique filename
            $originalName = $uploadedFile->getClientOriginalName();
            $extension = $uploadedFile->getClientOriginalExtension();
            $filename = Str::slug($validated['name']) . '_' . Str::random(10) . '.' . $extension;
            $path = 'form_files/' . $filename;

            // Store file
            $uploadedFile->storeAs('public/form_files', $filename);

            // Create file record
            $formFile = FormFile::create([
                'folder_id' => $folderId,
                'name' => $validated['name'],
                'description' => $validated['description'] ?? null,
                'filename' => $filename,
                'original_filename' => $originalName,
                'file_path' => $path,
                'mime_type' => $uploadedFile->getMimeType(),
                'size' => $uploadedFile->getSize(),
                'extension' => $extension,
                'uploaded_by' => $coordinatorId
            ]);

            return response()->json([
                'success' => true,
                'message' => 'File uploaded successfully',
                'file' => [
                    'id' => $formFile->id,
                    'name' => $formFile->name,
                    'description' => $formFile->description,
                    'type' => $formFile->extension,
                    'size' => $formFile->size,
                    'uploadDate' => $formFile->created_at->format('Y-m-d'),
                    'filename' => $formFile->original_filename,
                    'path' => $this->getAbsoluteFileUrl($formFile->file_path),
                    'downloadCount' => $formFile->download_count
                ]
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to upload file',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Delete a file
     */
    public function deleteFile(Request $request, $folderId, $fileId)
    {
        try {
            // Extract numeric ID from 'folder_X' format
            $folderNumericId = str_replace('folder_', '', $folderId);

            $folder = FormFolder::findOrFail($folderNumericId);

            $coordinatorId = $request->session()->get('coordinator_id') ?? Auth::id();
            $user = \App\Models\User::find($coordinatorId);
            $department = $user?->department ?? $request->session()->get('department');

            // Check if coordinator owns this folder or is in same department
            if ($folder->coordinator_id !== $coordinatorId && $folder->department !== $department) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized'
                ], 403);
            }

            $file = FormFile::where('folder_id', $folderNumericId)
                ->where('id', $fileId)
                ->firstOrFail();

            // Delete file from storage
            if (Storage::exists('public/' . $file->file_path)) {
                Storage::delete('public/' . $file->file_path);
            }

            // Delete record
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
     * Increment download count
     */
    public function incrementDownloadCount($fileId)
    {
        try {
            $file = FormFile::findOrFail($fileId);
            $file->increment('download_count');

            return response()->json([
                'success' => true,
                'downloadCount' => $file->download_count
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to update download count'
            ], 500);
        }
    }

    /**
     * Generate absolute file URL for cross-domain compatibility
     */
    private function getAbsoluteFileUrl(string $filePath): string
    {
        $baseUrl = config('app.url', url('/'));
        $path = ltrim($filePath, '/');
        return rtrim($baseUrl, '/') . '/storage/' . $path;
    }

    /**
     * Serve a form file with download tracking and authorization
     */
    public function serveFile(Request $request, $fileId)
    {
        try {
            // Check authentication
            $studentId = $request->session()->get('user_id');
            $coordinatorId = $request->session()->get('coordinator_id');
            $isAuthenticated = $studentId || $coordinatorId || auth()->check();

            if (!$isAuthenticated) {
                abort(401, 'Authentication required');
            }

            $file = FormFile::where('id', $fileId)
                ->where('is_active', true)
                ->firstOrFail();

            $filePath = storage_path('app/public/' . $file->file_path);

            // Check if file exists
            if (!file_exists($filePath)) {
                \Log::warning('Form file not found', [
                    'file_id' => $fileId,
                    'path' => $file->file_path,
                    'ip' => $request->ip()
                ]);
                abort(404, 'File not found');
            }

            // Increment download count
            $file->increment('download_count');

            // Get MIME type
            $mimeType = mime_content_type($filePath) ?: 'application/octet-stream';
            $isInline = str_starts_with($mimeType, 'image/') || $mimeType === 'application/pdf';

            // Build response with proper headers for cross-domain compatibility
            $response = response()->file($filePath, [
                'Content-Type' => $mimeType,
                'Content-Disposition' => $isInline ? 'inline; filename="' . $file->original_filename . '"' : 'attachment; filename="' . $file->original_filename . '"',
                'Cache-Control' => 'public, max-age=86400',
                'Expires' => now()->addDay()->toRfc7231String(),
            ]);

            // Add CORS headers for cross-domain compatibility
            $response->headers->set('Access-Control-Allow-Origin', '*');
            $response->headers->set('Access-Control-Allow-Methods', 'GET, OPTIONS');
            $response->headers->set('Access-Control-Allow-Headers', 'Content-Type, Authorization, X-CSRF-TOKEN');
            $response->headers->set('X-Content-Type-Options', 'nosniff');

            return $response;

        } catch (\Exception $e) {
            \Log::error('Form file serve error', [
                'file_id' => $fileId,
                'error' => $e->getMessage(),
                'ip' => $request->ip()
            ]);

            if ($e->getCode() === 404 || $e instanceof \Illuminate\Database\Eloquent\ModelNotFoundException) {
                abort(404, 'File not found');
            }

            abort(500, 'Failed to serve file');
        }
    }
}
