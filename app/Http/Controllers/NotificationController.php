<?php

namespace App\Http\Controllers;

use App\Models\Notification;
use App\Services\FileStorageService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class NotificationController extends Controller
{
    private $fileStorage;

    public function __construct(FileStorageService $fileStorage)
    {
        $this->fileStorage = $fileStorage;
    }

    /**
     * Get notifications for the authenticated student
     */
    public function index(Request $request)
    {
        $studentId = $request->session()->get('student_id');
        
        if (!$studentId) {
            return response()->json(['error' => 'Student not authenticated'], 401);
        }

        try {
            // Use caching for better performance
            $cacheKey = "notifications_{$studentId}";
            $notifications = Cache::remember($cacheKey, 300, function () use ($studentId) {
                return Notification::forStudent($studentId)
                    ->orderBy('created_at', 'desc')
                    ->take(10)
                    ->get()
                    ->map(function ($notification) {
                        return [
                            'id' => $notification->id,
                            'title' => $notification->title,
                            'message' => $notification->message,
                            'type' => $notification->type,
                            'is_read' => $notification->is_read,
                            'icon_class' => $notification->icon_class,
                            'created_at' => $notification->created_at->toISOString(),
                            'formatted_date' => $notification->formatted_date,
                            'formatted_time' => $notification->formatted_time,
                        ];
                    });
            });

            $unreadCount = $this->getUnreadCountFromCache($studentId);

            return response()->json([
                'notifications' => $notifications,
                'unread_count' => $unreadCount
            ]);
        } catch (\Exception $e) {
            // Fallback to empty notifications if database fails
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
        $studentId = $request->session()->get('student_id');
        
        if (!$studentId) {
            return response()->json(['unread_count' => 0]);
        }

        try {
            $count = $this->getUnreadCountFromCache($studentId);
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
        $studentId = $request->session()->get('student_id');
        
        if (!$studentId) {
            return response()->json(['error' => 'Student not authenticated'], 401);
        }

        try {
            $notification = Notification::forStudent($studentId)->findOrFail($id);
            $notification->markAsRead();

            // Clear cache for this student
            $this->clearNotificationCache($studentId);

            return response()->json(['success' => true]);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'error' => 'Failed to mark notification as read'], 500);
        }
    }

    /**
     * Mark all notifications as read for the student
     */
    public function markAllAsRead(Request $request)
    {
        $studentId = $request->session()->get('student_id');
        
        if (!$studentId) {
            return response()->json(['error' => 'Student not authenticated'], 401);
        }

        try {
            Notification::forStudent($studentId)->unread()->update(['is_read' => true]);

            // Clear cache for this student
            $this->clearNotificationCache($studentId);

            return response()->json(['success' => true]);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'error' => 'Failed to mark all notifications as read'], 500);
        }
    }

    /**
     * Delete a notification
     */
    public function destroy(Request $request, $id)
    {
        $studentId = $request->session()->get('student_id');
        
        if (!$studentId) {
            return response()->json(['error' => 'Student not authenticated'], 401);
        }

        try {
            $notification = Notification::forStudent($studentId)->findOrFail($id);
            $notification->delete();

            // Clear cache for this student
            $this->clearNotificationCache($studentId);

            return response()->json(['success' => true]);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'error' => 'Failed to delete notification'], 500);
        }
    }

    /**
     * Get unread count from cache
     */
    private function getUnreadCountFromCache($studentId)
    {
        try {
            $cacheKey = "unread_count_{$studentId}";
            return Cache::remember($cacheKey, 60, function () use ($studentId) {
                return Notification::forStudent($studentId)->unread()->count();
            });
        } catch (\Exception $e) {
            return 0;
        }
    }

    /**
     * Clear notification cache for a student
     */
    private function clearNotificationCache($studentId)
    {
        try {
            Cache::forget("notifications_{$studentId}");
            Cache::forget("unread_count_{$studentId}");
        } catch (\Exception $e) {
            // Ignore cache clearing errors
        }
    }
}
