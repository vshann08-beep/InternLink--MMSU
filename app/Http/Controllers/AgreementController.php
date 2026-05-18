<?php

namespace App\Http\Controllers;

use App\Models\Agreement;
use App\Models\AgreementRecipient;
use App\Models\Company;
use App\Models\Coordinator;
use App\Models\Notification;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;

class AgreementController extends Controller
{
    /**
     * Get all agreements for HTI (Forms received from Coordinators)
     */
    public function getHtiAgreements(Request $request)
    {
        $htiId = $this->getHtiId($request);

        if (!$htiId) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized - No HTI access',
            ], 401);
        }

        try {
            // Get agreements where this company is a recipient
            $agreementIds = AgreementRecipient::forCompany($htiId)
                ->pluck('agreement_id');

            $agreements = Agreement::with(['coordinator', 'recipients.company'])
                ->whereIn('id', $agreementIds)
                ->where('direction', 'coordinator_to_hti')
                ->orderBy('created_at', 'desc')
                ->get()
                ->map(function ($agreement) use ($htiId) {
                    $formatted = $this->formatAgreement($agreement);
                    // Add recipient-specific status
                    $recipient = $agreement->recipients->firstWhere('company_id', $htiId);
                    $formatted['recipient_status'] = $recipient ? [
                        'status' => $recipient->status,
                        'status_label' => $recipient->status_label,
                        'status_color' => $recipient->status_color,
                        'viewed_at' => $recipient->viewed_at?->format('Y-m-d H:i:s'),
                        'downloaded_at' => $recipient->downloaded_at?->format('Y-m-d H:i:s'),
                        'acknowledged_at' => $recipient->acknowledged_at?->format('Y-m-d H:i:s'),
                    ] : null;
                    $formatted['recipient_count'] = $agreement->recipients->count();
                    return $formatted;
                });

            $summary = [
                'total' => $agreements->count(),
                'pending' => $agreements->where('recipient_status.status', 'pending')->count(),
                'viewed' => $agreements->where('recipient_status.status', 'viewed')->count(),
                'downloaded' => $agreements->where('recipient_status.status', 'downloaded')->count(),
                'acknowledged' => $agreements->where('recipient_status.status', 'acknowledged')->count(),
            ];

            return response()->json([
                'success' => true,
                'data' => $agreements,
                'summary' => $summary,
            ]);
        } catch (\Exception $e) {
            Log::error('Error fetching HTI agreements: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch agreements',
            ], 500);
        }
    }

    /**
     * Get all agreements for Coordinator
     */
    public function getCoordinatorAgreements(Request $request)
    {
        $coordinatorId = $this->getCoordinatorId($request);
        
        if (!$coordinatorId) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized - No coordinator access',
            ], 401);
        }

        try {
            $agreements = Agreement::with(['hti', 'reviewer'])
                ->forCoordinator($coordinatorId)
                ->orderBy('created_at', 'desc')
                ->get()
                ->map(function ($agreement) {
                    return $this->formatAgreement($agreement);
                });

            $summary = [
                'total' => $agreements->count(),
                'awaiting_action' => $agreements->whereIn('status', ['pending', 'under_review'])->count(),
                'approved' => $agreements->where('status', 'approved')->count(),
                'rejected' => $agreements->where('status', 'rejected')->count(),
            ];

            return response()->json([
                'success' => true,
                'data' => $agreements,
                'summary' => $summary,
            ]);
        } catch (\Exception $e) {
            Log::error('Error fetching coordinator agreements: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch agreements',
            ], 500);
        }
    }

    /**
     * Create a new agreement (HTI - Legacy, disabled in new flow)
     */
    public function store(Request $request)
    {
        return response()->json([
            'success' => false,
            'message' => 'HTI can no longer create agreements. Coordinators now upload forms to HTIs.',
        ], 403);
    }

    /**
     * Update agreement (HTI only if draft/rejected)
     */
    public function update(Request $request, $id)
    {
        $htiId = $this->getHtiId($request);
        
        if (!$htiId) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized',
            ], 401);
        }

        $agreement = Agreement::forHti($htiId)->find($id);

        if (!$agreement) {
            return response()->json([
                'success' => false,
                'message' => 'Agreement not found',
            ], 404);
        }

        if (!$agreement->is_editable) {
            return response()->json([
                'success' => false,
                'message' => 'Agreement cannot be edited in current status',
            ], 403);
        }

        $validator = Validator::make($request->all(), [
            'title' => 'sometimes|string|max:255',
            'description' => 'nullable|string|max:1000',
            'type' => 'sometimes|in:moa,mou,contract,partnership',
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
            'terms_conditions' => 'nullable|string',
            'file' => 'nullable|file|max:10240|mimes:pdf,doc,docx',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation failed',
                'errors' => $validator->errors(),
            ], 422);
        }

        try {
            $updateData = $request->only([
                'title', 'description', 'type', 'start_date', 
                'end_date', 'terms_conditions'
            ]);

            // Handle file upload
            if ($request->hasFile('file')) {
                // Delete old file if exists
                if ($agreement->file_path && Storage::disk('public')->exists($agreement->file_path)) {
                    Storage::disk('public')->delete($agreement->file_path);
                }

                $file = $request->file('file');
                $fileName = time() . '_' . $file->getClientOriginalName();
                $path = $file->storeAs('agreements', $fileName, 'public');
                
                $updateData['file_path'] = $path;
                $updateData['original_filename'] = $file->getClientOriginalName();
                $updateData['file_size'] = $file->getSize();
            }

            $agreement->update($updateData);
            $agreement->load(['coordinator', 'hti']);

            return response()->json([
                'success' => true,
                'message' => 'Agreement updated successfully',
                'data' => $this->formatAgreement($agreement),
            ]);

        } catch (\Exception $e) {
            Log::error('Error updating agreement: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to update agreement',
            ], 500);
        }
    }

    /**
     * Submit agreement for review
     */
    public function submit(Request $request, $id)
    {
        $htiId = $this->getHtiId($request);
        
        if (!$htiId) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized',
            ], 401);
        }

        $agreement = Agreement::forHti($htiId)->find($id);

        if (!$agreement) {
            return response()->json([
                'success' => false,
                'message' => 'Agreement not found',
            ], 404);
        }

        if (!in_array($agreement->status, ['draft', 'rejected'])) {
            return response()->json([
                'success' => false,
                'message' => 'Agreement cannot be submitted',
            ], 403);
        }

        try {
            $agreement->submit();

            // Create notification for coordinator
            $this->notifyCoordinator($agreement, 'new_agreement');

            return response()->json([
                'success' => true,
                'message' => 'Agreement submitted for review',
                'data' => $this->formatAgreement($agreement->fresh()),
            ]);

        } catch (\Exception $e) {
            Log::error('Error submitting agreement: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to submit agreement',
            ], 500);
        }
    }

    /**
     * Approve agreement (Coordinator only)
     */
    public function approve(Request $request, $id)
    {
        $coordinatorId = $this->getCoordinatorId($request);
        $userId = auth()->id();
        
        if (!$coordinatorId) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized',
            ], 401);
        }

        $agreement = Agreement::forCoordinator($coordinatorId)
            ->whereIn('status', ['pending', 'under_review'])
            ->find($id);

        if (!$agreement) {
            return response()->json([
                'success' => false,
                'message' => 'Agreement not found or not awaiting approval',
            ], 404);
        }

        $validator = Validator::make($request->all(), [
            'notes' => 'nullable|string|max:500',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'errors' => $validator->errors(),
            ], 422);
        }

        try {
            $agreement->approve($userId, $request->notes);

            // Notify HTI
            $this->notifyHti($agreement, 'agreement_approved');

            return response()->json([
                'success' => true,
                'message' => 'Agreement approved successfully',
                'data' => $this->formatAgreement($agreement->fresh()),
            ]);

        } catch (\Exception $e) {
            Log::error('Error approving agreement: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to approve agreement',
            ], 500);
        }
    }

    /**
     * Reject agreement (Coordinator only)
     */
    public function reject(Request $request, $id)
    {
        $coordinatorId = $this->getCoordinatorId($request);
        $userId = auth()->id();
        
        if (!$coordinatorId) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized',
            ], 401);
        }

        $agreement = Agreement::forCoordinator($coordinatorId)
            ->whereIn('status', ['pending', 'under_review'])
            ->find($id);

        if (!$agreement) {
            return response()->json([
                'success' => false,
                'message' => 'Agreement not found or not awaiting review',
            ], 404);
        }

        $validator = Validator::make($request->all(), [
            'reason' => 'required|string|min:10|max:500',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'errors' => $validator->errors(),
            ], 422);
        }

        try {
            $agreement->reject($request->reason, $userId);

            // Notify HTI
            $this->notifyHti($agreement, 'agreement_rejected');

            return response()->json([
                'success' => true,
                'message' => 'Agreement rejected',
                'data' => $this->formatAgreement($agreement->fresh()),
            ]);

        } catch (\Exception $e) {
            Log::error('Error rejecting agreement: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to reject agreement',
            ], 500);
        }
    }

    /**
     * Mark agreement as under review (Coordinator only)
     */
    public function markUnderReview(Request $request, $id)
    {
        $coordinatorId = $this->getCoordinatorId($request);
        $userId = auth()->id();
        
        if (!$coordinatorId) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized',
            ], 401);
        }

        $agreement = Agreement::forCoordinator($coordinatorId)
            ->where('status', 'pending')
            ->find($id);

        if (!$agreement) {
            return response()->json([
                'success' => false,
                'message' => 'Agreement not found or not pending',
            ], 404);
        }

        try {
            $agreement->markUnderReview($userId);

            // Notify HTI
            $this->notifyHti($agreement, 'agreement_under_review');

            return response()->json([
                'success' => true,
                'message' => 'Agreement marked as under review',
                'data' => $this->formatAgreement($agreement->fresh()),
            ]);

        } catch (\Exception $e) {
            Log::error('Error marking agreement under review: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to update agreement',
            ], 500);
        }
    }

    /**
     * Delete agreement (HTI only if draft, Coordinator can delete their own)
     */
    public function destroy(Request $request, $id)
    {
        $htiId = $this->getHtiId($request);
        $coordinatorId = $this->getCoordinatorId($request);
        
        if (!$htiId && !$coordinatorId) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized',
            ], 401);
        }

        // Find agreement based on user type
        if ($htiId) {
            $agreement = Agreement::forHti($htiId)->find($id);
            // HTI can only delete draft agreements
            if ($agreement && $agreement->status !== 'draft') {
                return response()->json([
                    'success' => false,
                    'message' => 'Only draft agreements can be deleted',
                ], 403);
            }
        } else {
            // Coordinator can delete agreements they created
            $agreement = Agreement::where('id', $id)
                ->where('coordinator_id', $coordinatorId)
                ->first();
        }

        if (!$agreement) {
            return response()->json([
                'success' => false,
                'message' => 'Agreement not found',
            ], 404);
        }

        try {
            // Delete file if exists
            if ($agreement->file_path && Storage::disk('public')->exists($agreement->file_path)) {
                Storage::disk('public')->delete($agreement->file_path);
            }

            $agreement->delete();

            return response()->json([
                'success' => true,
                'message' => 'Agreement deleted successfully',
            ]);

        } catch (\Exception $e) {
            Log::error('Error deleting agreement: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to delete agreement',
            ], 500);
        }
    }

    /**
     * Download agreement file
     */
    public function download(Request $request, $id)
    {
        $userId = $this->getHtiId($request) ?? $this->getCoordinatorId($request);
        
        if (!$userId) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized',
            ], 401);
        }

        // Check if user has access to this agreement
        // User can access if they are: the creator (coordinator), the HTI, or a recipient
        $agreement = Agreement::where(function ($query) use ($userId) {
                $query->where('hti_id', $userId)
                      ->orWhere('coordinator_id', $userId);
            })
            ->orWhereHas('recipients', function ($query) use ($userId) {
                $query->where('company_id', $userId);
            })
            ->find($id);

        if (!$agreement || !$agreement->file_path) {
            return response()->json([
                'success' => false,
                'message' => 'File not found',
            ], 404);
        }

        if (!Storage::disk('public')->exists($agreement->file_path)) {
            return response()->json([
                'success' => false,
                'message' => 'File not found on storage',
            ], 404);
        }

        $filePath = Storage::disk('public')->path($agreement->file_path);
        $mimeType = Storage::disk('public')->mimeType($agreement->file_path) ?: 'application/octet-stream';

        $response = response()->file($filePath, [
            'Content-Type' => $mimeType,
            'Content-Disposition' => 'attachment; filename="' . ($agreement->original_filename ?? 'agreement.pdf') . '"',
            'Cache-Control' => 'public, max-age=86400',
        ]);

        // Add CORS headers for cross-domain compatibility
        $response->headers->set('Access-Control-Allow-Origin', '*');
        $response->headers->set('Access-Control-Allow-Methods', 'GET, OPTIONS');
        $response->headers->set('Access-Control-Allow-Headers', 'Content-Type, Authorization, X-CSRF-TOKEN');
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        return $response;
    }

    /**
     * Preview agreement file (inline display without download)
     */
    public function preview(Request $request, $id)
    {
        $userId = $this->getHtiId($request) ?? $this->getCoordinatorId($request);

        if (!$userId) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized',
            ], 401);
        }

        // Check if user has access to this agreement
        $agreement = Agreement::where(function ($query) use ($userId) {
                $query->where('hti_id', $userId)
                      ->orWhere('coordinator_id', $userId);
            })
            ->orWhereHas('recipients', function ($query) use ($userId) {
                $query->where('company_id', $userId);
            })
            ->find($id);

        if (!$agreement || !$agreement->file_path) {
            return response()->json([
                'success' => false,
                'message' => 'File not found',
            ], 404);
        }

        if (!Storage::disk('public')->exists($agreement->file_path)) {
            return response()->json([
                'success' => false,
                'message' => 'File not found on storage',
            ], 404);
        }

        $path = Storage::disk('public')->path($agreement->file_path);
        $mimeType = Storage::disk('public')->mimeType($agreement->file_path);

        $response = response()->file($path, [
            'Content-Type' => $mimeType,
            'Content-Disposition' => 'inline; filename="' . ($agreement->original_filename ?? 'document.pdf') . '"',
            'Cache-Control' => 'public, max-age=86400',
        ]);

        // Add CORS headers for cross-domain compatibility
        $response->headers->set('Access-Control-Allow-Origin', '*');
        $response->headers->set('Access-Control-Allow-Methods', 'GET, OPTIONS');
        $response->headers->set('Access-Control-Allow-Headers', 'Content-Type, Authorization, X-CSRF-TOKEN');
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        return $response;
    }

    /**
     * Create a new agreement (Coordinator) with multiple HTI recipients
     */
    public function coordinatorStore(Request $request)
    {
        $coordinatorId = $this->getCoordinatorId($request);

        if (!$coordinatorId) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized',
            ], 401);
        }

        $validator = Validator::make($request->all(), [
            'company_ids' => 'required|array|min:1',
            'company_ids.*' => 'exists:companies,id',
            'title' => 'required|string|max:255',
            'description' => 'nullable|string|max:1000',
            'type' => 'required|in:moa,mou,contract,partnership',
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
            'terms_conditions' => 'nullable|string',
            'file' => 'nullable|file|max:10240|mimes:pdf,doc,docx', // 10MB max
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation failed',
                'errors' => $validator->errors(),
            ], 422);
        }

        try {
            DB::beginTransaction();

            // Create the agreement
            $agreementData = [
                'coordinator_id' => $coordinatorId,
                'direction' => 'coordinator_to_hti',
                'title' => $request->title,
                'description' => $request->description,
                'agreement_number' => Agreement::generateAgreementNumber(),
                'type' => $request->type,
                'status' => 'pending',
                'start_date' => $request->start_date,
                'end_date' => $request->end_date,
                'terms_conditions' => $request->terms_conditions,
                'submitted_at' => now(),
            ];

            // Handle file upload
            if ($request->hasFile('file')) {
                $file = $request->file('file');
                $fileName = time() . '_' . $file->getClientOriginalName();
                $path = $file->storeAs('agreements', $fileName, 'public');

                $agreementData['file_path'] = $path;
                $agreementData['original_filename'] = $file->getClientOriginalName();
                $agreementData['file_size'] = $file->getSize();
            }

            $agreement = Agreement::create($agreementData);

            // Create recipients for each selected company
            foreach ($request->company_ids as $companyId) {
                AgreementRecipient::create([
                    'agreement_id' => $agreement->id,
                    'company_id' => $companyId,
                    'status' => 'pending',
                ]);
            }

            DB::commit();

            // Load relationships
            $agreement->load(['coordinator', 'recipients.company']);

            // Notify each HTI
            foreach ($agreement->recipients as $recipient) {
                $this->notifyCompany($recipient->company, $agreement, 'new_agreement');
            }

            return response()->json([
                'success' => true,
                'message' => 'Form sent to ' . count($request->company_ids) . ' HTI(s) successfully',
                'data' => $this->formatAgreement($agreement),
            ], 201);

        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Error creating coordinator agreement: ' . $e->getMessage());
            Log::error($e->getTraceAsString());
            return response()->json([
                'success' => false,
                'message' => 'Failed to send agreement: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Get available HTI companies for Coordinator
     */
    public function getAvailableHtiCompanies(Request $request)
    {
        $coordinatorId = $this->getCoordinatorId($request);
        
        if (!$coordinatorId) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized',
            ], 401);
        }

        try {
            $companies = Company::select('id', 'company_code', 'name', 'email', 'address', 'phone', 'industry', 'available_slots', 'total_slots')
                ->where(function ($query) {
                    $query->where('is_active', true)
                          ->orWhereNull('is_active');
                })
                ->orderBy('name')
                ->get();

            return response()->json([
                'success' => true,
                'data' => $companies,
            ]);

        } catch (\Exception $e) {
            Log::error('Error fetching HTI companies: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch HTI companies',
            ], 500);
        }
    }

    /**
     * Get available coordinators for HTI
     */
    public function getAvailableCoordinators(Request $request)
    {
        $htiId = $this->getHtiId($request);
        
        if (!$htiId) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized',
            ], 401);
        }

        try {
            $coordinators = Coordinator::select('id', 'name', 'email', 'department', 'program')
                ->where('is_active', true)
                ->orderBy('name')
                ->get();

            return response()->json([
                'success' => true,
                'data' => $coordinators,
            ]);

        } catch (\Exception $e) {
            Log::error('Error fetching coordinators: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch coordinators',
            ], 500);
        }
    }

    /**
     * Format agreement for API response
     */
    private function formatAgreement(Agreement $agreement): array
    {
        return [
            'id' => $agreement->id,
            'agreement_number' => $agreement->agreement_number,
            'title' => $agreement->title,
            'description' => $agreement->description,
            'type' => $agreement->type,
            'type_label' => $agreement->type_label,
            'type_icon' => $agreement->type_icon,
            'direction' => $agreement->direction,
            'direction_label' => $agreement->direction_label,
            'is_from_hti' => $agreement->is_from_hti,
            'is_from_coordinator' => $agreement->is_from_coordinator,
            'status' => $agreement->status,
            'status_label' => $agreement->status_label,
            'status_color' => $agreement->status_color,
            'is_editable' => $agreement->is_editable,
            'is_awaiting_coordinator' => $agreement->is_awaiting_coordinator,
            'file' => $agreement->file_path ? [
                'path' => $agreement->file_path,
                'name' => $agreement->original_filename,
                'size' => $agreement->formatted_file_size,
            ] : null,
            'start_date' => $agreement->start_date?->format('Y-m-d'),
            'end_date' => $agreement->end_date?->format('Y-m-d'),
            'terms_conditions' => $agreement->terms_conditions,
            'rejection_reason' => $agreement->rejection_reason,
            'notes' => $agreement->notes,
            'hti' => $agreement->hti ? [
                'id' => $agreement->hti->id,
                'name' => $agreement->hti->name,
            ] : null,
            'coordinator' => $agreement->coordinator ? [
                'id' => $agreement->coordinator->id,
                'name' => $agreement->coordinator->name,
                'email' => $agreement->coordinator->email,
                'department' => $agreement->coordinator->department,
            ] : null,
            'reviewer' => $agreement->reviewer ? [
                'id' => $agreement->reviewer->id,
                'name' => $agreement->reviewer->name,
            ] : null,
            'submitted_at' => $agreement->submitted_at?->format('Y-m-d H:i:s'),
            'reviewed_at' => $agreement->reviewed_at?->format('Y-m-d H:i:s'),
            'created_at' => $agreement->created_at->format('Y-m-d H:i:s'),
            'updated_at' => $agreement->updated_at->format('Y-m-d H:i:s'),
        ];
    }

    /**
     * Notify coordinator about agreement
     */
    private function notifyCoordinator(Agreement $agreement, string $type): void
    {
        try {
            $messages = [
                'new_agreement' => "A new {$agreement->type_label} ({$agreement->agreement_number}) has been submitted for your review.",
                'agreement_updated' => "{$agreement->type_label} ({$agreement->agreement_number}) has been updated.",
            ];

            // Create notification in database if you have a notifications table
            // This depends on your existing notification system
            
            $message = $messages[$type] ?? $type;
            Log::info("Coordinator notification: " . $message);

        } catch (\Exception $e) {
            Log::error('Failed to notify coordinator: ' . $e->getMessage());
        }
    }

    /**
     * Notify HTI about agreement status change
     */
    private function notifyHti(Agreement $agreement, string $type): void
    {
        try {
            $messages = [
                'agreement_approved' => "Your {$agreement->type_label} ({$agreement->agreement_number}) has been approved!",
                'agreement_rejected' => "Your {$agreement->type_label} ({$agreement->agreement_number}) has been rejected. Reason: " . ($agreement->rejection_reason ?? 'Not specified'),
                'agreement_under_review' => "Your {$agreement->type_label} ({$agreement->agreement_number}) is now under review.",
                'coordinator_uploaded_agreement' => "New {$agreement->type_label} ({$agreement->agreement_number}) received from " . ($agreement->coordinator?->name ?? 'a coordinator') . " for your review.",
            ];

            $message = $messages[$type] ?? $type;
            Log::info("HTI notification: " . $message);

        } catch (\Exception $e) {
            Log::error('Failed to notify HTI: ' . $e->getMessage());
        }
    }

    /**
     * Notify a company (HTI) about an agreement
     */
    private function notifyCompany(Company $company, Agreement $agreement, string $type): void
    {
        try {
            $messages = [
                'new_agreement' => "New {$agreement->type_label} ({$agreement->agreement_number}) received from " . ($agreement->coordinator?->name ?? 'a coordinator') . ".",
                'agreement_updated' => "{$agreement->type_label} ({$agreement->agreement_number}) has been updated.",
            ];

            // Note: Notification model currently only supports student_id
            // For now, we just log the notification. In the future, 
            // a separate notifications table for companies could be created.
            Log::info("Company notification for {$company->name}: " . ($messages[$type] ?? $type));

        } catch (\Exception $e) {
            Log::error('Failed to notify company: ' . $e->getMessage());
        }
    }

    /**
     * Get HTI ID from request
     */
    private function getHtiId(Request $request): ?int
    {
        if ($request->session()->get('hti_authenticated', false)) {
            return $request->session()->get('hti_company_id') ?? $request->session()->get('hti_id');
        }

        if (auth()->check() && auth()->user() instanceof Company) {
            return auth()->id();
        }

        return null;
    }

    /**
     * Get Coordinator ID from request
     */
    private function getCoordinatorId(Request $request): ?int
    {
        // First, check session for coordinator_id (how CoordinatorController does it)
        $sessionCoordinatorId = $request->session()->get('coordinator_id');
        if ($sessionCoordinatorId) {
            // Verify this coordinator exists in the database
            $coordinator = Coordinator::find($sessionCoordinatorId);
            if ($coordinator) {
                return $coordinator->id;
            }
            // Session has invalid ID, clear it
            $request->session()->forget('coordinator_id');
        }

        // Fall back to auth check for users with coordinator role
        if (auth()->check()) {
            $user = auth()->user();

            // If user is logged in with coordinator role
            if ($user->role === 'coordinator') {
                // First, try to find existing coordinator by email
                $coordinator = Coordinator::where('email', $user->email)->first();
                if ($coordinator) {
                    // Store in session for future requests
                    $request->session()->put('coordinator_id', $coordinator->id);
                    return $coordinator->id;
                }

                // Create coordinator record if doesn't exist
                try {
                    $coordinator = Coordinator::create([
                        'user_id' => $user->id,
                        'name' => $user->name,
                        'email' => $user->email,
                        'employee_id' => $user->employee_id ?? null,
                        'department' => $user->department ?? null,
                        'is_active' => true,
                    ]);
                    $request->session()->put('coordinator_id', $coordinator->id);
                    return $coordinator->id;
                } catch (\Exception $e) {
                    Log::error('Failed to create coordinator record: ' . $e->getMessage());
                    return null;
                }
            }
        }

        return null;
    }

    /**
     * Mark agreement as viewed by HTI
     */
    public function markAsViewed(Request $request, $id)
    {
        $htiId = $this->getHtiId($request);

        if (!$htiId) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized',
            ], 401);
        }

        try {
            $recipient = AgreementRecipient::where('agreement_id', $id)
                ->where('company_id', $htiId)
                ->first();

            if (!$recipient) {
                return response()->json([
                    'success' => false,
                    'message' => 'Agreement not found for your company',
                ], 404);
            }

            $recipient->markAsViewed();

            return response()->json([
                'success' => true,
                'message' => 'Marked as viewed',
            ]);

        } catch (\Exception $e) {
            Log::error('Error marking agreement as viewed: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to mark as viewed',
            ], 500);
        }
    }

    /**
     * Mark agreement as downloaded by HTI
     */
    public function markAsDownloaded(Request $request, $id)
    {
        $htiId = $this->getHtiId($request);

        if (!$htiId) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized',
            ], 401);
        }

        try {
            $recipient = AgreementRecipient::where('agreement_id', $id)
                ->where('company_id', $htiId)
                ->first();

            if (!$recipient) {
                return response()->json([
                    'success' => false,
                    'message' => 'Agreement not found for your company',
                ], 404);
            }

            $recipient->markAsDownloaded();

            return response()->json([
                'success' => true,
                'message' => 'Marked as downloaded',
            ]);

        } catch (\Exception $e) {
            Log::error('Error marking agreement as downloaded: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to mark as downloaded',
            ], 500);
        }
    }

    /**
     * Mark agreement as acknowledged by HTI
     */
    public function acknowledgeAgreement(Request $request, $id)
    {
        $htiId = $this->getHtiId($request);

        if (!$htiId) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized',
            ], 401);
        }

        $validator = Validator::make($request->all(), [
            'notes' => 'nullable|string|max:500',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'errors' => $validator->errors(),
            ], 422);
        }

        try {
            $recipient = AgreementRecipient::where('agreement_id', $id)
                ->where('company_id', $htiId)
                ->first();

            if (!$recipient) {
                return response()->json([
                    'success' => false,
                    'message' => 'Agreement not found for your company',
                ], 404);
            }

            $recipient->markAsAcknowledged($request->notes);

            return response()->json([
                'success' => true,
                'message' => 'Agreement acknowledged successfully',
            ]);

        } catch (\Exception $e) {
            Log::error('Error acknowledging agreement: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to acknowledge agreement',
            ], 500);
        }
    }
}
