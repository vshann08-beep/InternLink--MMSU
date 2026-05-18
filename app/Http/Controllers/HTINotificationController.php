<?php

namespace App\Http\Controllers;

use App\Models\CompanyNotification;
use App\Models\CompanyIntern;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class HTINotificationController extends Controller
{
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
     * Get notifications for the authenticated HTI company
     */
    public function index(Request $request)
    {
        $companyId = $this->getCompanyId($request);
        
        if (!$companyId) {
            return response()->json(['error' => 'Company not authenticated'], 401);
        }

        try {
            // Use caching for better performance
            $cacheKey = "company_notifications_{$company_id}";
            $notifications = Cache::remember($cacheKey, 300, function () use ($companyId) {
                return CompanyNotification::forCompany($companyId)
                    ->orderBy('created_at', 'desc')
                    ->take(20)
                    ->get()
                    ->map(function ($notification) {
                        return [
                            'id' => $notification->id,
                            'title' => $notification->title_prefix . $notification->title,
                            'message' => $notification->message,
                            'type' => $notification->type,
                            'is_read' => $notification->is_read,
                            'icon_class' => $notification->icon_class,
                            'metadata' => $notification->metadata,
                            'created_at' => $notification->created_at->toISOString(),
                            'formatted_date' => $notification->formatted_date,
                            'formatted_time' => $notification->formatted_time,
                        ];
                    });
            });

            $unreadCount = $this->getUnreadCountFromCache($companyId);

            return response()->json([
                'notifications' => $notifications,
                'unread_count' => $unreadCount
            ]);
        } catch (\Exception $e) {
            \Log::error('Error fetching company notifications: ' . $e->getMessage());
            return response()->json([
                'notifications' => [],
                'unread_count' => 0
            ]);
        }
    }

    /**
     * Get unread notifications count
     */
    public function unreadCount(Request $request)
    {
        $companyId = $this->getCompanyId($request);
        
        if (!$companyId) {
            return response()->json(['unread_count' => 0]);
        }

        try {
            $count = $this->getUnreadCountFromCache($companyId);
            return response()->json(['unread_count' => $count]);
        } catch (\Exception $e) {
            return response()->json(['unread_count' => 0]);
        }
    }

    /**
     * Mark notification as read
     */
    public function markAsRead(Request $request, $id)
    {
        $companyId = $this->getCompanyId($request);
        
        if (!$companyId) {
            return response()->json(['error' => 'Company not authenticated'], 401);
        }

        try {
            $notification = CompanyNotification::forCompany($companyId)->findOrFail($id);
            $notification->markAsRead();

            // Clear cache for this company
            $this->clearNotificationCache($companyId);

            return response()->json(['success' => true]);
        } catch (\Exception $e) {
            \Log::error('Error marking notification as read: ' . $e->getMessage());
            return response()->json(['success' => false, 'error' => 'Failed to mark notification as read'], 500);
        }
    }

    /**
     * Mark all notifications as read for the company
     */
    public function markAllAsRead(Request $request)
    {
        $companyId = $this->getCompanyId($request);
        
        if (!$companyId) {
            return response()->json(['error' => 'Company not authenticated'], 401);
        }

        try {
            CompanyNotification::forCompany($companyId)->unread()->update(['is_read' => true]);

            // Clear cache for this company
            $this->clearNotificationCache($companyId);

            return response()->json(['success' => true]);
        } catch (\Exception $e) {
            \Log::error('Error marking all notifications as read: ' . $e->getMessage());
            return response()->json(['success' => false, 'error' => 'Failed to mark all notifications as read'], 500);
        }
    }

    /**
     * Delete a notification
     */
    public function destroy(Request $request, $id)
    {
        $companyId = $this->getCompanyId($request);
        
        if (!$companyId) {
            return response()->json(['error' => 'Company not authenticated'], 401);
        }

        try {
            $notification = CompanyNotification::forCompany($companyId)->findOrFail($id);
            $notification->delete();

            // Clear cache for this company
            $this->clearNotificationCache($companyId);

            return response()->json(['success' => true]);
        } catch (\Exception $e) {
            \Log::error('Error deleting notification: ' . $e->getMessage());
            return response()->json(['success' => false, 'error' => 'Failed to delete notification'], 500);
        }
    }

    /**
     * Get intern count and statistics for the company
     */
    public function getInternStats(Request $request)
    {
        $companyId = $this->getCompanyId($request);
        
        if (!$companyId) {
            return response()->json(['error' => 'Company not authenticated'], 401);
        }

        try {
            $stats = [
                'total_interns' => CompanyIntern::forCompany($companyId)->count(),
                'active_interns' => CompanyIntern::forCompany($companyId)->active()->count(),
                'completed_interns' => CompanyIntern::forCompany($companyId)->completed()->count(),
                'new_this_month' => CompanyIntern::forCompany($companyId)
                    ->whereMonth('approved_at', now()->month)
                    ->whereYear('approved_at', now()->year)
                    ->count(),
            ];

            // Get recent interns
            $recentInterns = CompanyIntern::forCompany($companyId)
                ->with(['user'])
                ->orderBy('approved_at', 'desc')
                ->take(5)
                ->get()
                ->map(function ($intern) {
                    return [
                        'id' => $intern->id,
                        'student_name' => $intern->student_name,
                        'student_id' => $intern->student_id,
                        'position' => $intern->position,
                        'department' => $intern->department,
                        'status' => $intern->status,
                        'approved_at' => $intern->approved_at?->format('M d, Y'),
                        'progress_percentage' => $intern->progress_percentage,
                    ];
                });

            return response()->json([
                'stats' => $stats,
                'recent_interns' => $recentInterns
            ]);
        } catch (\Exception $e) {
            \Log::error('Error fetching intern stats: ' . $e->getMessage());
            return response()->json([
                'stats' => [
                    'total_interns' => 0,
                    'active_interns' => 0,
                    'completed_interns' => 0,
                    'new_this_month' => 0,
                ],
                'recent_interns' => []
            ]);
        }
    }

    /**
     * Get real-time updates (long polling endpoint)
     */
    public function pollForUpdates(Request $request)
    {
        $companyId = $this->getCompanyId($request);
        
        if (!$companyId) {
            return response()->json(['error' => 'Company not authenticated'], 401);
        }

        $lastCheck = $request->input('last_check', now()->subMinutes(5)->toISOString());
        
        try {
            $newNotifications = CompanyNotification::forCompany($companyId)
                ->where('created_at', '>', $lastCheck)
                ->orderBy('created_at', 'desc')
                ->get()
                ->map(function ($notification) {
                    return [
                        'id' => $notification->id,
                        'title' => $notification->title_prefix . $notification->title,
                        'message' => $notification->message,
                        'type' => $notification->type,
                        'is_read' => $notification->is_read,
                        'icon_class' => $notification->icon_class,
                        'metadata' => $notification->metadata,
                        'created_at' => $notification->created_at->toISOString(),
                    ];
                });

            $unreadCount = CompanyNotification::forCompany($companyId)->unread()->count();

            return response()->json([
                'has_updates' => $newNotifications->isNotEmpty(),
                'notifications' => $newNotifications,
                'unread_count' => $unreadCount,
                'timestamp' => now()->toISOString(),
            ]);
        } catch (\Exception $e) {
            \Log::error('Error polling for updates: ' . $e->getMessage());
            return response()->json([
                'has_updates' => false,
                'notifications' => [],
                'unread_count' => 0,
                'timestamp' => now()->toISOString(),
            ]);
        }
    }

    /**
     * Get unread count from cache
     */
    private function getUnreadCountFromCache($companyId)
    {
        try {
            $cacheKey = "company_unread_count_{$companyId}";
            return Cache::remember($cacheKey, 60, function () use ($companyId) {
                return CompanyNotification::forCompany($companyId)->unread()->count();
            });
        } catch (\Exception $e) {
            return 0;
        }
    }

    /**
     * Clear notification cache for a company
     */
    private function clearNotificationCache($companyId)
    {
        try {
            Cache::forget("company_notifications_{$companyId}");
            Cache::forget("company_unread_count_{$companyId}");
        } catch (\Exception $e) {
            // Ignore cache clearing errors
        }
    }
}
