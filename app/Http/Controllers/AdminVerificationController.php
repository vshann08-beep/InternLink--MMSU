<?php

namespace App\Http\Controllers;

use App\Models\PendingCredential;
use App\Models\User;
use App\Models\AdminActivityLog;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\DB;

class AdminVerificationController extends Controller
{
    /**
     * Get all pending credentials with filtering and pagination
     */
    public function index(Request $request): JsonResponse
    {
        $query = PendingCredential::query();

        // Filter by status
        if ($request->has('status') && in_array($request->status, ['pending', 'verified', 'rejected'])) {
            $query->where('status', $request->status);
        }

        // Filter by role
        if ($request->has('role') && in_array($request->role, ['student', 'coordinator'])) {
            $query->where('role', $request->role);
        }

        // Filter by department
        if ($request->has('department')) {
            $query->where('department', 'like', '%' . $request->department . '%');
        }

        // Search by name or credential ID
        if ($request->has('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', '%' . $search . '%')
                  ->orWhere('credential_id', 'like', '%' . $search . '%')
                  ->orWhere('email', 'like', '%' . $search . '%');
            });
        }

        // Sort by newest first
        $query->orderBy('created_at', 'desc');

        $perPage = $request->input('per_page', 10);
        $credentials = $query->paginate($perPage);

        return response()->json([
            'success' => true,
            'data' => $credentials,
            'statistics' => PendingCredential::getStatistics(),
        ]);
    }

    /**
     * Get credentials statistics
     */
    public function statistics(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'statistics' => PendingCredential::getStatistics(),
            'department_statistics' => PendingCredential::getDepartmentStatistics(),
        ]);
    }

    /**
     * Get single credential details
     */
    public function show(int $id): JsonResponse
    {
        $credential = PendingCredential::with(['verifiedByAdmin', 'rejectedByAdmin'])->find($id);

        if (!$credential) {
            return response()->json([
                'success' => false,
                'message' => 'Credential not found',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'data' => $credential,
        ]);
    }

    /**
     * Verify a pending credential and create user account
     */
    public function verify(Request $request, int $id): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'notes' => 'nullable|string|max:500',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'errors' => $validator->errors(),
            ], 422);
        }

        $credential = PendingCredential::find($id);

        if (!$credential) {
            return response()->json([
                'success' => false,
                'message' => 'Credential not found',
            ], 404);
        }

        if (!$credential->isPending()) {
            return response()->json([
                'success' => false,
                'message' => 'This credential has already been processed',
            ], 400);
        }

        try {
            DB::beginTransaction();

            $adminId = auth()->id();

            // Mark credential as verified
            $credential->markAsVerified($adminId);

            // Create user account
            $user = $credential->createUserAccount();

            // Log admin activity
            AdminActivityLog::create([
                'admin_id' => $adminId,
                'action' => 'verify_credential',
                'target_type' => 'pending_credential',
                'target_id' => $credential->id,
                'details' => [
                    'credential_id' => $credential->credential_id,
                    'role' => $credential->role,
                    'name' => $credential->name,
                    'user_id' => $user->id,
                    'notes' => $request->notes,
                ],
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Credential verified successfully. User account created.',
                'data' => [
                    'credential' => $credential->fresh(),
                    'user' => $user,
                ],
            ]);

        } catch (\Exception $e) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => 'Failed to verify credential: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Reject a pending credential
     */
    public function reject(Request $request, int $id): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'reason' => 'required|string|min:10|max:500',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'errors' => $validator->errors(),
            ], 422);
        }

        $credential = PendingCredential::find($id);

        if (!$credential) {
            return response()->json([
                'success' => false,
                'message' => 'Credential not found',
            ], 404);
        }

        if (!$credential->isPending()) {
            return response()->json([
                'success' => false,
                'message' => 'This credential has already been processed',
            ], 400);
        }

        try {
            DB::beginTransaction();

            $adminId = auth()->id();
            $reason = $request->reason;

            // Mark credential as rejected
            $credential->markAsRejected($adminId, $reason);

            // Log admin activity
            AdminActivityLog::create([
                'admin_id' => $adminId,
                'action' => 'reject_credential',
                'target_type' => 'pending_credential',
                'target_id' => $credential->id,
                'details' => [
                    'credential_id' => $credential->credential_id,
                    'role' => $credential->role,
                    'name' => $credential->name,
                    'rejection_reason' => $reason,
                ],
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Credential rejected successfully.',
                'data' => $credential->fresh(),
            ]);

        } catch (\Exception $e) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => 'Failed to reject credential: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Bulk verify multiple credentials
     */
    public function bulkVerify(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'ids' => 'required|array|min:1',
            'ids.*' => 'integer|exists:pending_credentials,id',
            'notes' => 'nullable|string|max:500',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'errors' => $validator->errors(),
            ], 422);
        }

        $ids = $request->ids;
        $adminId = auth()->id();
        $verified = [];
        $failed = [];

        try {
            DB::beginTransaction();

            foreach ($ids as $id) {
                $credential = PendingCredential::find($id);

                if ($credential && $credential->isPending()) {
                    try {
                        $credential->markAsVerified($adminId);
                        $user = $credential->createUserAccount();

                        AdminActivityLog::create([
                            'admin_id' => $adminId,
                            'action' => 'verify_credential',
                            'target_type' => 'pending_credential',
                            'target_id' => $credential->id,
                            'details' => [
                                'credential_id' => $credential->credential_id,
                                'role' => $credential->role,
                                'name' => $credential->name,
                                'user_id' => $user->id,
                                'bulk_operation' => true,
                                'notes' => $request->notes,
                            ],
                            'ip_address' => $request->ip(),
                            'user_agent' => $request->userAgent(),
                        ]);

                        $verified[] = $credential->credential_id;
                    } catch (\Exception $e) {
                        $failed[] = [
                            'id' => $credential->credential_id,
                            'error' => $e->getMessage(),
                        ];
                    }
                } else {
                    $failed[] = [
                        'id' => $id,
                        'error' => 'Credential not found or already processed',
                    ];
                }
            }

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => sprintf('Verified %d credentials. Failed: %d', count($verified), count($failed)),
                'data' => [
                    'verified' => $verified,
                    'failed' => $failed,
                ],
            ]);

        } catch (\Exception $e) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => 'Bulk verification failed: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Get all departments for filtering
     */
    public function departments(): JsonResponse
    {
        $departments = PendingCredential::select('department')
            ->distinct()
            ->whereNotNull('department')
            ->pluck('department');

        return response()->json([
            'success' => true,
            'data' => $departments,
        ]);
    }

    /**
     * Re-submit a rejected credential
     */
    public function resubmit(Request $request, int $id): JsonResponse
    {
        $credential = PendingCredential::find($id);

        if (!$credential) {
            return response()->json([
                'success' => false,
                'message' => 'Credential not found',
            ], 404);
        }

        if (!$credential->isRejected()) {
            return response()->json([
                'success' => false,
                'message' => 'Only rejected credentials can be resubmitted',
            ], 400);
        }

        $credential->update([
            'status' => 'pending',
            'rejected_at' => null,
            'rejected_by' => null,
            'rejection_reason' => null,
            'submitted_at' => now(),
        ]);

        // Log activity
        AdminActivityLog::create([
            'admin_id' => auth()->id(),
            'action' => 'resubmit_credential',
            'target_type' => 'pending_credential',
            'target_id' => $credential->id,
            'details' => [
                'credential_id' => $credential->credential_id,
                'role' => $credential->role,
                'name' => $credential->name,
            ],
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Credential resubmitted for verification.',
            'data' => $credential->fresh(),
        ]);
    }
}
