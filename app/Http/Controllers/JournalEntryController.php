<?php

namespace App\Http\Controllers;

use App\Models\JournalEntry;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class JournalEntryController extends Controller
{
    /**
     * Get all journal entries for the authenticated student.
     */
    public function getEntries(Request $request)
    {
        try {
            $userId = $this->getStudentId();

            if (!$userId) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized'
                ], 401);
            }

            $entries = JournalEntry::where('user_id', $userId)
                ->orderBy('entry_date', 'desc')
                ->orderBy('created_at', 'desc')
                ->get()
                ->map(function ($entry) {
                    return [
                        'id' => $entry->id,
                        'title' => $entry->title,
                        'content' => $entry->content,
                        'category' => $entry->category,
                        'tags' => $entry->tags ?? [],
                        'date' => $entry->entry_date->format('Y-m-d'),
                        'wordCount' => $entry->word_count,
                        'created_at' => $entry->created_at->format('Y-m-d H:i:s'),
                        'updated_at' => $entry->updated_at->format('Y-m-d H:i:s'),
                    ];
                });

            // Calculate stats
            $stats = $this->calculateStats($entries);

            return response()->json([
                'success' => true,
                'entries' => $entries,
                'stats' => $stats
            ]);
        } catch (\Exception $e) {
            \Log::error('Error fetching journal entries: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString()
            ]);
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch journal entries',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Create a new journal entry.
     */
    public function createEntry(Request $request)
    {
        try {
            $userId = $this->getStudentId();

            if (!$userId) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized'
                ], 401);
            }

            $validator = Validator::make($request->all(), [
                'title' => 'required|string|max:255',
                'content' => 'required|string',
                'category' => 'required|string|max:100',
                'tags' => 'nullable|array',
                'tags.*' => 'string|max:50',
                'date' => 'required|date',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Validation failed',
                    'errors' => $validator->errors()
                ], 422);
            }

            $entry = JournalEntry::create([
                'user_id' => $userId,
                'title' => $request->title,
                'content' => $request->content,
                'category' => $request->category,
                'tags' => $request->tags ?? [],
                'entry_date' => $request->date,
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Journal entry created successfully',
                'entry' => [
                    'id' => $entry->id,
                    'title' => $entry->title,
                    'content' => $entry->content,
                    'category' => $entry->category,
                    'tags' => $entry->tags ?? [],
                    'date' => $entry->entry_date->format('Y-m-d'),
                    'wordCount' => $entry->word_count,
                    'created_at' => $entry->created_at->format('Y-m-d H:i:s'),
                    'updated_at' => $entry->updated_at->format('Y-m-d H:i:s'),
                ]
            ]);
        } catch (\Exception $e) {
            \Log::error('Error creating journal entry: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString()
            ]);
            return response()->json([
                'success' => false,
                'message' => 'Failed to create journal entry',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Update an existing journal entry.
     */
    public function updateEntry(Request $request, $id)
    {
        try {
            $userId = $this->getStudentId();

            if (!$userId) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized'
                ], 401);
            }

            $entry = JournalEntry::where('id', $id)
                ->where('user_id', $userId)
                ->first();

            if (!$entry) {
                return response()->json([
                    'success' => false,
                    'message' => 'Journal entry not found'
                ], 404);
            }

            $validator = Validator::make($request->all(), [
                'title' => 'required|string|max:255',
                'content' => 'required|string',
                'category' => 'required|string|max:100',
                'tags' => 'nullable|array',
                'tags.*' => 'string|max:50',
                'date' => 'required|date',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Validation failed',
                    'errors' => $validator->errors()
                ], 422);
            }

            $entry->update([
                'title' => $request->title,
                'content' => $request->content,
                'category' => $request->category,
                'tags' => $request->tags ?? [],
                'entry_date' => $request->date,
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Journal entry updated successfully',
                'entry' => [
                    'id' => $entry->id,
                    'title' => $entry->title,
                    'content' => $entry->content,
                    'category' => $entry->category,
                    'tags' => $entry->tags ?? [],
                    'date' => $entry->entry_date->format('Y-m-d'),
                    'wordCount' => $entry->word_count,
                    'created_at' => $entry->created_at->format('Y-m-d H:i:s'),
                    'updated_at' => $entry->updated_at->format('Y-m-d H:i:s'),
                ]
            ]);
        } catch (\Exception $e) {
            \Log::error('Error updating journal entry: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString()
            ]);
            return response()->json([
                'success' => false,
                'message' => 'Failed to update journal entry',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Delete a journal entry.
     */
    public function deleteEntry($id)
    {
        try {
            $userId = $this->getStudentId();

            if (!$userId) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized'
                ], 401);
            }

            $entry = JournalEntry::where('id', $id)
                ->where('user_id', $userId)
                ->first();

            if (!$entry) {
                return response()->json([
                    'success' => false,
                    'message' => 'Journal entry not found'
                ], 404);
            }

            $entry->delete();

            return response()->json([
                'success' => true,
                'message' => 'Journal entry deleted successfully'
            ]);
        } catch (\Exception $e) {
            \Log::error('Error deleting journal entry: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString()
            ]);
            return response()->json([
                'success' => false,
                'message' => 'Failed to delete journal entry',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get journal entries for a specific student (for coordinators).
     */
    public function getStudentEntries(Request $request, $studentId)
    {
        try {
            $coordinatorId = $request->session()->get('coordinator_id') ?? auth()->id();
            $coordinator = User::find($coordinatorId);

            if (!$coordinator || $coordinator->role !== 'coordinator') {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized'
                ], 403);
            }

            // Find the student by student_id (string) or user id
            $student = User::where('student_id', $studentId)
                ->orWhere('id', $studentId)
                ->first();

            if (!$student) {
                return response()->json([
                    'success' => false,
                    'message' => 'Student not found'
                ], 404);
            }

            // Verify the student belongs to this coordinator
            $isDirectlyAssigned = $student->coordinator_id === $coordinatorId;
            $isDepartmentMatch = !empty($coordinator->department) &&
                                 $student->department === $coordinator->department;

            if (!$isDirectlyAssigned && !$isDepartmentMatch) {
                return response()->json([
                    'success' => false,
                    'message' => 'Student is not assigned to this coordinator'
                ], 403);
            }

            $entries = JournalEntry::where('user_id', $student->id)
                ->orderBy('entry_date', 'desc')
                ->orderBy('created_at', 'desc')
                ->get()
                ->map(function ($entry) {
                    return [
                        'id' => $entry->id,
                        'title' => $entry->title,
                        'content' => $entry->content,
                        'category' => $entry->category,
                        'tags' => $entry->tags ?? [],
                        'date' => $entry->entry_date->format('Y-m-d'),
                        'wordCount' => $entry->word_count,
                        'created_at' => $entry->created_at->format('Y-m-d H:i:s'),
                        'updated_at' => $entry->updated_at->format('Y-m-d H:i:s'),
                    ];
                });

            // Calculate stats
            $stats = $this->calculateStats($entries);

            return response()->json([
                'success' => true,
                'student' => [
                    'id' => $student->id,
                    'name' => $student->name,
                    'student_id' => $student->student_id,
                ],
                'entries' => $entries,
                'stats' => $stats,
                'total_entries' => $entries->count(),
            ]);
        } catch (\Exception $e) {
            \Log::error('Error fetching student journal entries: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString()
            ]);
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch student journal entries',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Calculate journal statistics.
     */
    private function calculateStats($entries)
    {
        $totalEntries = $entries->count();
        $totalWords = $entries->sum('wordCount');

        // Calculate this week's entries
        $oneWeekAgo = now()->subDays(7);
        $thisWeek = $entries->filter(function ($entry) use ($oneWeekAgo) {
            return $entry['date'] >= $oneWeekAgo->format('Y-m-d');
        })->count();

        // Calculate current streak (simplified)
        $streak = min($thisWeek, 7);

        return [
            'totalEntries' => $totalEntries,
            'totalWords' => $totalWords,
            'thisWeek' => $thisWeek,
            'streak' => $streak,
        ];
    }

    /**
     * Get the authenticated user's ID.
     */
    private function getStudentId()
    {
        if (auth()->check()) {
            return auth()->id();
        }

        // Fallback to session-based authentication
        $userId = session('user_id');
        if ($userId) {
            return $userId;
        }

        return null;
    }
}
