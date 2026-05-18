<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Agreement extends Model
{
    use HasFactory;

    protected $fillable = [
        'hti_id',
        'coordinator_id',
        'direction',
        'title',
        'description',
        'agreement_number',
        'type',
        'status',
        'file_path',
        'original_filename',
        'file_size',
        'start_date',
        'end_date',
        'terms_conditions',
        'rejection_reason',
        'submitted_at',
        'reviewed_at',
        'reviewed_by',
        'notes',
        'metadata',
    ];

    protected $casts = [
        'start_date' => 'date',
        'end_date' => 'date',
        'submitted_at' => 'datetime',
        'reviewed_at' => 'datetime',
        'metadata' => 'array',
        'file_size' => 'integer',
    ];

    /**
     * Get the HTI company associated with this agreement.
     */
    public function hti(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'hti_id');
    }

    /**
     * Get the coordinator associated with this agreement.
     */
    public function coordinator(): BelongsTo
    {
        return $this->belongsTo(Coordinator::class, 'coordinator_id');
    }

    /**
     * Get the user who reviewed this agreement.
     */
    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    /**
     * Get the recipients (companies) for this agreement.
     */
    public function recipients(): HasMany
    {
        return $this->hasMany(AgreementRecipient::class);
    }

    /**
     * Scope: Get agreements for a specific HTI
     */
    public function scopeForHti($query, $htiId)
    {
        return $query->where('hti_id', $htiId);
    }

    /**
     * Scope: Get agreements for a specific coordinator
     */
    public function scopeForCoordinator($query, $coordinatorId)
    {
        return $query->where('coordinator_id', $coordinatorId);
    }

    /**
     * Scope: Get agreements by status
     */
    public function scopeByStatus($query, $status)
    {
        return $query->where('status', $status);
    }

    /**
     * Scope: Get active (non-expired) agreements
     */
    public function scopeActive($query)
    {
        return $query->whereIn('status', ['approved', 'pending', 'under_review'])
                     ->where(function ($q) {
                         $q->whereNull('end_date')
                           ->orWhere('end_date', '>=', now());
                     });
    }

    /**
     * Scope: Get agreements sent by HTI to Coordinator
     */
    public function scopeHtiToCoordinator($query)
    {
        return $query->where('direction', 'hti_to_coordinator');
    }

    /**
     * Scope: Get agreements sent by Coordinator to HTI
     */
    public function scopeCoordinatorToHti($query)
    {
        return $query->where('direction', 'coordinator_to_hti');
    }

    /**
     * Get direction label
     */
    public function getDirectionLabelAttribute(): string
    {
        return match($this->direction) {
            'hti_to_coordinator' => 'Sent by HTI',
            'coordinator_to_hti' => 'Received from Coordinator',
            default => 'Unknown',
        };
    }

    /**
     * Check if agreement was sent by HTI
     */
    public function getIsFromHtiAttribute(): bool
    {
        return $this->direction === 'hti_to_coordinator';
    }

    /**
     * Check if agreement was sent by Coordinator
     */
    public function getIsFromCoordinatorAttribute(): bool
    {
        return $this->direction === 'coordinator_to_hti';
    }

    /**
     * Scope: Get pending agreements requiring action
     */
    public function scopePendingAction($query)
    {
        return $query->whereIn('status', ['pending', 'under_review']);
    }

    /**
     * Get formatted file size
     */
    public function getFormattedFileSizeAttribute(): string
    {
        if (!$this->file_size) return 'N/A';
        
        $units = ['B', 'KB', 'MB', 'GB'];
        $size = $this->file_size;
        $unitIndex = 0;
        
        while ($size >= 1024 && $unitIndex < count($units) - 1) {
            $size /= 1024;
            $unitIndex++;
        }
        
        return round($size, 2) . ' ' . $units[$unitIndex];
    }

    /**
     * Get status badge color
     */
    public function getStatusColorAttribute(): string
    {
        return match($this->status) {
            'draft' => 'gray',
            'pending' => 'yellow',
            'under_review' => 'blue',
            'approved' => 'green',
            'rejected' => 'red',
            'expired' => 'orange',
            default => 'gray',
        };
    }

    /**
     * Get status label
     */
    public function getStatusLabelAttribute(): string
    {
        return match($this->status) {
            'draft' => 'Draft',
            'pending' => 'Pending',
            'under_review' => 'Under Review',
            'approved' => 'Approved',
            'rejected' => 'Rejected',
            'expired' => 'Expired',
            default => ucfirst($this->status),
        };
    }

    /**
     * Get type label
     */
    public function getTypeLabelAttribute(): string
    {
        return match($this->type) {
            'moa' => 'Memorandum of Agreement',
            'mou' => 'Memorandum of Understanding',
            'contract' => 'Contract',
            'partnership' => 'Partnership Agreement',
            default => ucfirst($this->type),
        };
    }

    /**
     * Get type icon
     */
    public function getTypeIconAttribute(): string
    {
        return match($this->type) {
            'moa' => 'fa-file-contract',
            'mou' => 'fa-handshake',
            'contract' => 'fa-file-signature',
            'partnership' => 'fa-users',
            default => 'fa-file',
        };
    }

    /**
     * Check if agreement is editable
     */
    public function getIsEditableAttribute(): bool
    {
        return in_array($this->status, ['draft', 'rejected']);
    }

    /**
     * Check if agreement is awaiting coordinator action
     */
    public function getIsAwaitingCoordinatorAttribute(): bool
    {
        return in_array($this->status, ['pending', 'under_review']);
    }

    /**
     * Generate unique agreement number
     */
    public static function generateAgreementNumber(): string
    {
        $prefix = 'MOA';
        $year = date('Y');
        $count = self::whereYear('created_at', $year)->count() + 1;
        return sprintf('%s-%s-%05d', $prefix, $year, $count);
    }

    /**
     * Submit the agreement for review
     */
    public function submit(): void
    {
        $this->update([
            'status' => 'pending',
            'submitted_at' => now(),
        ]);
    }

    /**
     * Approve the agreement
     */
    public function approve($reviewerId = null, $notes = null): void
    {
        $updateData = [
            'status' => 'approved',
            'reviewed_at' => now(),
            'notes' => $notes ? $this->notes . "\n\nApproval notes: " . $notes : $this->notes,
        ];
        
        if ($reviewerId) {
            $updateData['reviewed_by'] = $reviewerId;
        }
        
        $this->update($updateData);
    }

    /**
     * Reject the agreement
     */
    public function reject($reason, $reviewerId = null): void
    {
        $updateData = [
            'status' => 'rejected',
            'rejection_reason' => $reason,
            'reviewed_at' => now(),
        ];
        
        if ($reviewerId) {
            $updateData['reviewed_by'] = $reviewerId;
        }
        
        $this->update($updateData);
    }

    /**
     * Mark as under review
     */
    public function markUnderReview($reviewerId = null): void
    {
        $updateData = [
            'status' => 'under_review',
            'reviewed_at' => now(),
        ];
        
        if ($reviewerId) {
            $updateData['reviewed_by'] = $reviewerId;
        }
        
        $this->update($updateData);
    }
}
