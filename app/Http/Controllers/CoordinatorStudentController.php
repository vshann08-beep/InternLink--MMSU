<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Models\StudentVerificationLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class CoordinatorStudentController extends Controller
{
    /**
     * Get pending students for coordinator's department
     */
    public function getPendingStudents(Request $request)
    {
        try {
            $coordinator = Auth::user();
            
            // Verify user is a coordinator
            if (!$coordinator || $coordinator->role !== User::ROLE_COORDINATOR) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized. Only coordinators can access this resource.'
                ], 403);
            }

            $coordinatorDepartment = $coordinator->department;

            if (!$coordinatorDepartment) {
                return response()->json([
                    'success' => false,
                    'message' => 'Coordinator has no assigned department.'
                ], 400);
            }

            $query = User::where('role', User::ROLE_STUDENT)
                ->where('status', User::STATUS_PENDING_VERIFICATION)
                ->where('department', $coordinatorDepartment)
                ->orderBy('created_at', 'desc');

            // Apply search filter
            if ($request->has('search')) {
                $search = $request->get('search');
                $query->where(function ($q) use ($search) {
                    $q->where('name', 'like', "%{$search}%")
                      ->orWhere('email', 'like', "%{$search}%")
                      ->orWhere('student_id', 'like', "%{$search}%");
                });
            }

            $students = $query->get()->map(function ($student) {
                return [
                    'id' => $student->id,
                    'name' => $student->name,
                    'email' => $student->email,
                    'student_id' => $student->student_id,
                    'department' => $student->department,
                    'course' => $student->course,
                    'year_section' => $student->year_section,
                    'phone' => $student->phone,
                    'gender' => $student->gender,
                    'created_at' => $student->created_at,
                    'formatted_created_at' => $student->created_at ? $student->created_at->format('M d, Y h:i A') : 'N/A',
                ];
            });

            return response()->json([
                'success' => true,
                'students' => $students,
                'count' => $students->count(),
                'department' => $coordinatorDepartment
            ]);
        } catch (\Exception $e) {
            \Log::error('Error fetching pending students: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch pending students',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Approve a student
     */
    public function approveStudent(Request $request, $id)
    {
        try {
            $coordinator = Auth::user();
            
            // Verify user is a coordinator
            if (!$coordinator || $coordinator->role !== User::ROLE_COORDINATOR) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized. Only coordinators can approve students.'
                ], 403);
            }

            $coordinatorDepartment = $coordinator->department;

            $student = User::where('id', $id)
                ->where('role', User::ROLE_STUDENT)
                ->where('department', $coordinatorDepartment)
                ->first();

            if (!$student) {
                return response()->json([
                    'success' => false,
                    'message' => 'Student not found or not in your department.'
                ], 404);
            }

            if ($student->status !== User::STATUS_PENDING_VERIFICATION) {
                return response()->json([
                    'success' => false,
                    'message' => 'Student is not pending verification. Current status: ' . $student->status
                ], 400);
            }

            DB::transaction(function () use ($student, $coordinator, $request) {
                // Update student status
                $student->update([
                    'status' => User::STATUS_APPROVED,
                    'verified_by_user_id' => $coordinator->id,
                    'verification_notes' => $request->get('notes', null),
                    'verified_at' => now(),
                    'is_active' => true,
                ]);

                // Log the verification action
                StudentVerificationLog::create([
                    'student_id' => $student->id,
                    'verified_by' => $coordinator->id,
                    'action' => 'approved',
                    'notes' => $request->get('notes', null),
                    'department_at_time' => $coordinator->department,
                    'action_at' => now(),
                ]);
            });

            return response()->json([
                'success' => true,
                'message' => 'Student approved successfully.',
                'student' => [
                    'id' => $student->id,
                    'name' => $student->name,
                    'status' => $student->status,
                ]
            ]);
        } catch (\Exception $e) {
            \Log::error('Error approving student: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to approve student',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Reject a student
     */
    public function rejectStudent(Request $request, $id)
    {
        try {
            $validated = $request->validate([
                'reason' => 'required|string|max:500'
            ]);

            $coordinator = Auth::user();
            
            // Verify user is a coordinator
            if (!$coordinator || $coordinator->role !== User::ROLE_COORDINATOR) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized. Only coordinators can reject students.'
                ], 403);
            }

            $coordinatorDepartment = $coordinator->department;

            $student = User::where('id', $id)
                ->where('role', User::ROLE_STUDENT)
                ->where('department', $coordinatorDepartment)
                ->first();

            if (!$student) {
                return response()->json([
                    'success' => false,
                    'message' => 'Student not found or not in your department.'
                ], 404);
            }

            if ($student->status !== User::STATUS_PENDING_VERIFICATION) {
                return response()->json([
                    'success' => false,
                    'message' => 'Student is not pending verification. Current status: ' . $student->status
                ], 400);
            }

            DB::transaction(function () use ($student, $coordinator, $validated) {
                // Update student status
                $student->update([
                    'status' => User::STATUS_REJECTED,
                    'verified_by_user_id' => $coordinator->id,
                    'verification_notes' => $validated['reason'],
                    'verified_at' => now(),
                    'is_active' => false,
                ]);

                // Log the verification action
                StudentVerificationLog::create([
                    'student_id' => $student->id,
                    'verified_by' => $coordinator->id,
                    'action' => 'rejected',
                    'notes' => $validated['reason'],
                    'department_at_time' => $coordinator->department,
                    'action_at' => now(),
                ]);
            });

            return response()->json([
                'success' => true,
                'message' => 'Student rejected successfully.',
                'student' => [
                    'id' => $student->id,
                    'name' => $student->name,
                    'status' => $student->status,
                ]
            ]);
        } catch (\Exception $e) {
            \Log::error('Error rejecting student: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to reject student',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get verification statistics for coordinator
     */
    public function getVerificationStats()
    {
        try {
            $coordinator = Auth::user();
            
            // Verify user is a coordinator
            if (!$coordinator || $coordinator->role !== User::ROLE_COORDINATOR) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized.'
                ], 403);
            }

            $coordinatorDepartment = $coordinator->department;

            if (!$coordinatorDepartment) {
                return response()->json([
                    'success' => false,
                    'message' => 'Coordinator has no assigned department.'
                ], 400);
            }

            $stats = [
                'pending' => User::where('role', User::ROLE_STUDENT)
                    ->where('status', User::STATUS_PENDING_VERIFICATION)
                    ->where('department', $coordinatorDepartment)
                    ->count(),
                'approved' => User::where('role', User::ROLE_STUDENT)
                    ->where('status', User::STATUS_APPROVED)
                    ->where('department', $coordinatorDepartment)
                    ->count(),
                'rejected' => User::where('role', User::ROLE_STUDENT)
                    ->where('status', User::STATUS_REJECTED)
                    ->where('department', $coordinatorDepartment)
                    ->count(),
                'total' => User::where('role', User::ROLE_STUDENT)
                    ->where('department', $coordinatorDepartment)
                    ->count(),
                'department' => $coordinatorDepartment,
            ];

            return response()->json([
                'success' => true,
                'stats' => $stats
            ]);
        } catch (\Exception $e) {
            \Log::error('Error fetching verification stats: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch statistics',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get verification history for coordinator's department
     */
    public function getVerificationHistory()
    {
        try {
            $coordinator = Auth::user();
            
            // Verify user is a coordinator
            if (!$coordinator || $coordinator->role !== User::ROLE_COORDINATOR) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized.'
                ], 403);
            }

            $coordinatorDepartment = $coordinator->department;

            $history = StudentVerificationLog::with(['student', 'verifier'])
                ->where('department_at_time', $coordinatorDepartment)
                ->orderBy('action_at', 'desc')
                ->limit(50)
                ->get()
                ->map(function ($log) {
                    return [
                        'id' => $log->id,
                        'student_name' => $log->student ? $log->student->name : 'N/A',
                        'student_id' => $log->student ? $log->student->student_id : 'N/A',
                        'student_email' => $log->student ? $log->student->email : 'N/A',
                        'action' => $log->action,
                        'notes' => $log->notes,
                        'verifier_name' => $log->verifier ? $log->verifier->name : 'N/A',
                        'action_at' => $log->action_at ? $log->action_at->format('M d, Y h:i A') : 'N/A',
                    ];
                });

            return response()->json([
                'success' => true,
                'history' => $history,
                'count' => $history->count()
            ]);
        } catch (\Exception $e) {
            \Log::error('Error fetching verification history: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch history',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get all verified students for coordinator's department
     */
    public function getVerifiedStudents(Request $request)
    {
        try {
            $coordinator = Auth::user();
            
            // Verify user is a coordinator
            if (!$coordinator || $coordinator->role !== User::ROLE_COORDINATOR) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized.'
                ], 403);
            }

            $coordinatorDepartment = $coordinator->department;

            $query = User::where('role', User::ROLE_STUDENT)
                ->where('status', User::STATUS_APPROVED)
                ->where('department', $coordinatorDepartment)
                ->orderBy('verified_at', 'desc');

            // Apply search filter
            if ($request->has('search')) {
                $search = $request->get('search');
                $query->where(function ($q) use ($search) {
                    $q->where('name', 'like', "%{$search}%")
                      ->orWhere('email', 'like', "%{$search}%")
                      ->orWhere('student_id', 'like', "%{$search}%");
                });
            }

            $students = $query->get()->map(function ($student) {
                return [
                    'id' => $student->id,
                    'name' => $student->name,
                    'email' => $student->email,
                    'student_id' => $student->student_id,
                    'department' => $student->department,
                    'course' => $student->course,
                    'year_section' => $student->year_section,
                    'phone' => $student->phone,
                    'verified_at' => $student->verified_at ? $student->verified_at->format('M d, Y h:i A') : 'N/A',
                    'verified_by' => $student->verified_by_user_id ? User::find($student->verified_by_user_id)?->name : 'N/A',
                ];
            });

            return response()->json([
                'success' => true,
                'students' => $students,
                'count' => $students->count(),
                'department' => $coordinatorDepartment
            ]);
        } catch (\Exception $e) {
            \Log::error('Error fetching verified students: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch verified students',
                'error' => $e->getMessage()
            ], 500);
        }
    }
}
