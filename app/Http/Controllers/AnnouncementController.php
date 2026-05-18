<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\Announcement;
use App\Services\FileStorageService;
use Illuminate\Support\Facades\Cache;

class AnnouncementController extends Controller
{
    private $fileStorage;

    public function __construct(FileStorageService $fileStorage)
    {
        $this->fileStorage = $fileStorage;
    }

    /**
     * Cache duration in minutes
     */
    private const CACHE_DURATION = 5;

    /**
     * Get all active announcements for students
     * Filters announcements to show only:
     * - Global announcements (coordinator_id is null, company_id is null)
     * - Announcements targeted to the student's coordinator
     * - HTI announcements from companies the student applied to
     */
    public function index(Request $request)
    {
        try {
            // Get student's coordinator ID and company from session/application
            $studentCoordinatorId = $request->session()->get('coordinator_id');
            $studentCompanyId = $this->getStudentCompanyId($request);
            
            $cacheKey = $studentCoordinatorId 
                ? "announcements:active:coordinator:{$studentCoordinatorId}:company:{$studentCompanyId}"
                : "announcements:active:company:{$studentCompanyId}";
            
            $announcements = Cache::remember($cacheKey, self::CACHE_DURATION, function () use ($studentCoordinatorId, $studentCompanyId) {
                $query = Announcement::active()
                                    ->orderBy('created_at', 'desc');
                
                // Build the filter conditions
                $query->where(function ($q) use ($studentCoordinatorId, $studentCompanyId) {
                    // Show coordinator-specific announcements for student's coordinator
                    if ($studentCoordinatorId) {
                        $q->where(function ($sq) use ($studentCoordinatorId) {
                            $sq->where('coordinator_id', $studentCoordinatorId);
                        });
                    }
                    
                    // Show global announcements (no coordinator, no company)
                    $q->orWhere(function ($sq) {
                        $sq->whereNull('coordinator_id')
                           ->whereNull('company_id');
                    });
                    
                    // Show HTI announcements from the company student applied to
                    if ($studentCompanyId) {
                        $q->orWhere(function ($sq) use ($studentCompanyId) {
                            $sq->where('author_type', 'hti')
                               ->where('company_id', $studentCompanyId);
                        });
                    }
                });
                
                return $query->get()
                            ->map(function ($announcement) {
                                return [
                                    'id' => $announcement->id,
                                    'title' => $announcement->title,
                                    'content' => $announcement->content,
                                    'link' => $announcement->link,
                                    'author_name' => $announcement->author_name,
                                    'formatted_date' => $announcement->formatted_date,
                                    'formatted_time' => $announcement->formatted_time,
                                    'is_coordinator_specific' => $announcement->coordinator_id !== null,
                                    'is_company_specific' => $announcement->company_id !== null
                                ];
                            });
            });

            return response()->json($announcements);
        } catch (\Exception $e) {
            \Log::error('Error fetching announcements: ' . $e->getMessage());
            
            // Fallback to file storage
            $fileAnnouncements = $this->fileStorage->getAnnouncements();
            return response()->json($fileAnnouncements->map(function ($announcement) {
                return [
                    'id' => $announcement->id,
                    'title' => $announcement->title,
                    'content' => $announcement->content,
                    'author_name' => $announcement->author_name,
                    'formatted_date' => $announcement->formatted_date,
                    'formatted_time' => $announcement->formatted_time,
                    'is_coordinator_specific' => false,
                    'is_company_specific' => false
                ];
            }));
        }
    }
    
    /**
     * Get the company ID for the currently authenticated student
     * Looks up their accepted application to find the company
     */
    private function getStudentCompanyId(Request $request)
    {
        try {
            // Get student ID from session
            $studentId = $request->session()->get('student_id');
            $userId = $request->session()->get('user_id');
            
            if (!$studentId && !$userId) {
                return null;
            }
            
            // Try to find the student's accepted application
            $application = \App\Models\Application::getAcceptedApplication($studentId);
            
            if (!$application) {
                return null;
            }
            
            // Find the company by name to get the ID
            $company = \App\Models\Company::where('name', $application->company_name)->first();
            
            return $company ? $company->id : null;
        } catch (\Exception $e) {
            \Log::error('Error getting student company ID: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Store a new announcement (for coordinators and HTI's)
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'content' => 'required|string',
            'link' => 'nullable|url|max:500',
            'author_type' => 'required|in:coordinator,hti',
            'author_name' => 'required|string|max:255',
            'expires_at' => 'nullable|date|after:today'
        ]);

        try {
            // Prepare announcement data
            $announcementData = [
                'title' => $validated['title'],
                'content' => $validated['content'],
                'link' => $validated['link'] ?? null,
                'author_type' => $validated['author_type'],
                'author_id' => 1, // Will be updated with actual user ID when auth is implemented
                'author_name' => $validated['author_name'],
                'is_active' => true,
                'expires_at' => $validated['expires_at'] ?? null,
                'coordinator_id' => null,
                'company_id' => null
            ];
            
            // If HTI is creating the announcement, capture their company_id
            if ($validated['author_type'] === 'hti') {
                $htiCompanyId = $request->session()->get('hti_company_id');
                if ($htiCompanyId) {
                    $announcementData['company_id'] = $htiCompanyId;
                }
            }
            
            // If coordinator is creating the announcement, capture their coordinator_id
            if ($validated['author_type'] === 'coordinator') {
                $coordinatorId = $request->session()->get('coordinator_id');
                if ($coordinatorId) {
                    $announcementData['coordinator_id'] = $coordinatorId;
                }
            }

            $announcement = Announcement::create($announcementData);

            // Clear cache when new announcement is created
            $this->clearAnnouncementCache();

            return response()->json([
                'message' => 'Announcement created successfully',
                'announcement' => [
                    'id' => $announcement->id,
                    'title' => $announcement->title,
                    'content' => $announcement->content,
                    'link' => $announcement->link,
                    'author_name' => $announcement->author_name,
                    'formatted_date' => $announcement->formatted_date,
                    'formatted_time' => $announcement->formatted_time
                ]
            ], 201);
        } catch (\Exception $e) {
            // Fallback to file storage
            $this->fileStorage->createAnnouncement($validated);
            
            return response()->json([
                'message' => 'Announcement created successfully (using file storage)',
                'announcement' => [
                    'title' => $validated['title'],
                    'content' => $validated['content'],
                    'link' => $validated['link'] ?? null,
                    'author_name' => $validated['author_name'],
                    'formatted_date' => now()->format('F d, Y'),
                    'formatted_time' => now()->format('g:i A')
                ]
            ], 201);
        }
    }

    /**
     * Get announcements by author type (coordinator or HTI)
     */
    public function getByAuthorType($authorType)
    {
        try {
            $cacheKey = "announcements:author:{$authorType}";
            
            $announcements = Cache::remember($cacheKey, self::CACHE_DURATION, function () use ($authorType) {
                return Announcement::where('author_type', $authorType)
                                            ->active()
                                            ->orderBy('created_at', 'desc')
                                            ->get()
                                            ->map(function ($announcement) {
                                                return [
                                                    'id' => $announcement->id,
                                                    'title' => $announcement->title,
                                                    'content' => $announcement->content,
                                                    'link' => $announcement->link,
                                                    'author_name' => $announcement->author_name,
                                                    'formatted_date' => $announcement->formatted_date,
                                                    'formatted_time' => $announcement->formatted_time
                                                ];
                                            });
            });

            return response()->json($announcements);
        } catch (\Exception $e) {
            // Fallback to file storage
            $fileAnnouncements = $this->fileStorage->getAnnouncements();
            $filtered = $fileAnnouncements->filter(function ($announcement) use ($authorType) {
                return $announcement->author_type === $authorType;
            });
            
            return response()->json($filtered->map(function ($announcement) {
                return [
                    'id' => $announcement->id,
                    'title' => $announcement->title,
                    'content' => $announcement->content,
                    'link' => $announcement->link,
                    'author_name' => $announcement->author_name,
                    'formatted_date' => $announcement->formatted_date,
                    'formatted_time' => $announcement->formatted_time
                ];
            }));
        }
    }

    /**
     * Get announcements for the authenticated HTI company
     * Returns announcements created by this HTI company
     */
    public function getHtiAnnouncements(Request $request)
    {
        try {
            // Get HTI company ID from session
            $htiCompanyId = $request->session()->get('hti_company_id');
            
            if (!$htiCompanyId) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized. HTI company not found in session.'
                ], 401);
            }
            
            $cacheKey = "announcements:hti:{$htiCompanyId}";
            
            $announcements = Cache::remember($cacheKey, self::CACHE_DURATION, function () use ($htiCompanyId) {
                return Announcement::where('author_type', 'hti')
                    ->where('company_id', $htiCompanyId)
                    ->orderBy('created_at', 'desc')
                    ->get()
                    ->map(function ($announcement) {
                        return [
                            'id' => $announcement->id,
                            'title' => $announcement->title,
                            'content' => $announcement->content,
                            'link' => $announcement->link,
                            'author_name' => $announcement->author_name,
                            'formatted_date' => $announcement->formatted_date,
                            'formatted_time' => $announcement->formatted_time,
                            'is_active' => $announcement->is_active,
                            'created_at' => $announcement->created_at
                        ];
                    });
            });

            return response()->json($announcements);
        } catch (\Exception $e) {
            \Log::error('Error fetching HTI announcements: ' . $e->getMessage());
            
            return response()->json([
                'success' => false,
                'message' => 'Error fetching announcements',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Update an announcement
     */
    public function update(Request $request, $id)
    {
        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'content' => 'required|string',
            'link' => 'nullable|url|max:500',
        ]);

        try {
            $announcement = Announcement::findOrFail($id);
            $announcement->update([
                'title' => $validated['title'],
                'content' => $validated['content'],
                'link' => $validated['link'] ?? null,
            ]);

            $this->clearAnnouncementCache();

            return response()->json([
                'message' => 'Announcement updated successfully',
                'announcement' => [
                    'id' => $announcement->id,
                    'title' => $announcement->title,
                    'content' => $announcement->content,
                    'link' => $announcement->link,
                    'author_name' => $announcement->author_name,
                    'formatted_date' => $announcement->formatted_date,
                    'formatted_time' => $announcement->formatted_time
                ]
            ]);
        } catch (\Exception $e) {
            $updated = $this->fileStorage->updateAnnouncement((int)$id, $validated);

            if (!$updated) {
                return response()->json([
                    'message' => 'Announcement not found'
                ], 404);
            }

            $this->clearAnnouncementCache();

            return response()->json([
                'message' => 'Announcement updated successfully (using file storage)',
                'announcement' => [
                    'title' => $validated['title'],
                    'content' => $validated['content'],
                    'link' => $validated['link'] ?? null
                ]
            ]);
        }
    }

    /**
     * Delete an announcement
     */
    public function destroy($id)
    {
        try {
            $announcement = Announcement::findOrFail($id);
            $announcement->delete();

            $this->clearAnnouncementCache();

            return response()->json([
                'message' => 'Announcement deleted successfully'
            ]);
        } catch (\Exception $e) {
            // Try file storage fallback
            $deleted = $this->fileStorage->deleteAnnouncement((int)$id);

            if (!$deleted) {
                return response()->json([
                    'message' => 'Announcement not found'
                ], 404);
            }

            $this->clearAnnouncementCache();

            return response()->json([
                'message' => 'Announcement deleted successfully'
            ]);
        }
    }

    /**
     * Clear announcement cache
     */
    private function clearAnnouncementCache()
    {
        Cache::forget('announcements:active');
        Cache::forget('announcements:active:global');
        Cache::forget('announcements:author:coordinator');
        Cache::forget('announcements:author:hti');
        
        // Clear all coordinator-specific cache keys
        // Note: In production, you might want to use cache tags or a more sophisticated approach
        // For now, we clear the common patterns
        $coordinators = \App\Models\User::where('role', 'coordinator')->pluck('id');
        foreach ($coordinators as $coordId) {
            Cache::forget("announcements:active:coordinator:{$coordId}");
            // Clear coordinator+company combinations
            $companies = \App\Models\Company::pluck('id');
            foreach ($companies as $companyId) {
                Cache::forget("announcements:active:coordinator:{$coordId}:company:{$companyId}");
            }
        }
        
        // Clear HTI-specific cache keys
        $companies = \App\Models\Company::pluck('id');
        foreach ($companies as $companyId) {
            Cache::forget("announcements:active:company:{$companyId}");
            Cache::forget("announcements:hti:{$companyId}");
        }
    }
}
