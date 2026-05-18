<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AgreementRecipient extends Model
{
    use HasFactory;

    protected $fillable = [
        'agreement_id',
        'company_id',
        'status',
        'viewed_at',
        'downloaded_at',
        'acknowledged_at',
        'notes',
    ];

    protected $casts = [
        'viewed_at' => 'datetime',
        'downloaded_at' => 'datetime',
        'acknowledged_at' => 'datetime',
    ];

    /**
     * Get the agreement associated with this recipient.
     */
    public function agreement(): BelongsTo
    {
        return $this->belongsTo(Agreement::class);
    }

    /**
     * Get the company (HTI) associated with this recipient.
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * Mark as viewed
     */
    public function markAsViewed(): void
    {
        if (!$this->viewed_at) {
            $this->update([
                'status' => 'viewed',
                'viewed_at' => now(),
            ]);
        }
    }

    /**
     * Mark as downloaded
     */
    public function markAsDownloaded(): void
    {
        $this->update([
            'status' => 'downloaded',
            'downloaded_at' => now(),
        ]);
    }

    /**
     * Mark as acknowledged
     */
    public function markAsAcknowledged(?string $notes = null): void
    {
        $this->update([
            'status' => 'acknowledged',
            'acknowledged_at' => now(),
            'notes' => $notes ?? $this->notes,
        ]);
    }

    /**
     * Get status label
     */
    public function getStatusLabelAttribute(): string
    {
        return match($this->status) {
            'pending' => 'Pending',
            'viewed' => 'Viewed',
            'downloaded' => 'Downloaded',
            'acknowledged' => 'Acknowledged',
            default => ucfirst($this->status),
        };
    }

    /**
     * Get status color
     */
    public function getStatusColorAttribute(): string
    {
        return match($this->status) {
            'pending' => 'yellow',
            'viewed' => 'blue',
            'downloaded' => 'purple',
            'acknowledged' => 'green',
            default => 'gray',
        };
    }

    /**
     * Scope: Get recipients for a specific agreement
     */
    public function scopeForAgreement($query, $agreementId)
    {
        return $query->where('agreement_id', $agreementId);
    }

    /**
     * Scope: Get recipients for a specific company
     */
    public function scopeForCompany($query, $companyId)
    {
        return $query->where('company_id', $companyId);
    }

    /**
     * Scope: Get pending recipients
     */
    public function scopePending($query)
    {
        return $query->where('status', 'pending');
    }

    /**
     * Scope: Get recipients requiring acknowledgment
     */
    public function scopeRequireAction($query)
    {
        return $query->whereIn('status', ['pending', 'viewed']);
    }
}
