<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class RfidRegistration extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'student_id',
        'student_name',
        'rfid_tag',
        'rfid_registered_at',
        'company_id',
        'company_name',
        'application_id',
        'status',
        'metadata',
        'registered_by',
    ];

    protected $casts = [
        'rfid_registered_at' => 'datetime',
        'metadata' => 'array',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    /**
     * Get the student user record
     */
    public function user()
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Get the company this RFID is linked to
     */
    public function company()
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * Get the application that linked this RFID to company
     */
    public function application()
    {
        return $this->belongsTo(CompanyApplication::class, 'application_id');
    }

    /**
     * Get the user who registered this RFID
     */
    public function registeredBy()
    {
        return $this->belongsTo(User::class, 'registered_by');
    }

    /**
     * Scope for registered RFIDs
     */
    public function scopeRegistered($query)
    {
        return $query->where('status', 'registered');
    }

    /**
     * Scope for RFIDs linked to companies
     */
    public function scopeLinkedToCompany($query)
    {
        return $query->where('status', 'linked_to_company');
    }

    /**
     * Scope by company
     */
    public function scopeForCompany($query, $companyId)
    {
        return $query->where('company_id', $companyId);
    }

    /**
     * Scope by student
     */
    public function scopeForStudent($query, $studentId)
    {
        return $query->where('student_id', $studentId);
    }

    /**
     * Check if RFID is linked to a company
     */
    public function isLinkedToCompany(): bool
    {
        return $this->status === 'linked_to_company' && !is_null($this->company_id);
    }

    /**
     * Link RFID to company when student gets accepted
     */
    public function linkToCompany($companyId, $companyName, $applicationId = null): void
    {
        $this->update([
            'company_id' => $companyId,
            'company_name' => $companyName,
            'application_id' => $applicationId,
            'status' => 'linked_to_company',
            'metadata' => array_merge($this->metadata ?? [], [
                'linked_at' => now()->toDateTimeString(),
            ]),
        ]);

        // Also update the company_interns record if exists
        $companyIntern = CompanyIntern::where('student_id', $this->student_id)
            ->where('company_id', $companyId)
            ->first();
        
        if ($companyIntern && empty($companyIntern->rfid_tag)) {
            $companyIntern->registerRfid($this->rfid_tag);
        }
    }

    /**
     * Unlink RFID from company
     */
    public function unlinkFromCompany(): void
    {
        $this->update([
            'company_id' => null,
            'company_name' => null,
            'application_id' => null,
            'status' => 'registered',
            'metadata' => array_merge($this->metadata ?? [], [
                'unlinked_at' => now()->toDateTimeString(),
            ]),
        ]);
    }

    /**
     * Register RFID tag
     */
    public static function registerRfid($userId, $studentId, $studentName, $rfidTag, $registeredBy = null): self
    {
        // Check if RFID already exists (but allow updating if it's the same student's record)
        $existing = self::where('rfid_tag', $rfidTag)
            ->where('student_id', '!=', $studentId)
            ->first();
        if ($existing) {
            throw new \Exception("RFID tag {$rfidTag} is already registered to another student.");
        }

        // Check if student already has an active RFID registration (status = 'registered')
        // Allow updating if status is 'linked_to_company' or 'inactive'
        $studentExisting = self::where('student_id', $studentId)
            ->where('status', 'registered')
            ->first();

        if ($studentExisting) {
            throw new \Exception("Student {$studentId} already has an active RFID registration. Please edit the existing registration instead.");
        }

        // Check if student has a linked/inactive registration - update it instead of creating new
        $linkedExisting = self::where('student_id', $studentId)
            ->whereIn('status', ['linked_to_company', 'inactive'])
            ->first();

        if ($linkedExisting) {
            // Update the existing record with new RFID
            $linkedExisting->update([
                'rfid_tag' => $rfidTag,
                'rfid_registered_at' => now(),
                'registered_by' => $registeredBy,
                'status' => 'linked_to_company', // Keep linked status
            ]);
            return $linkedExisting;
        }

        return self::create([
            'user_id' => $userId,
            'student_id' => $studentId,
            'student_name' => $studentName,
            'rfid_tag' => $rfidTag,
            'rfid_registered_at' => now(),
            'status' => 'registered',
            'registered_by' => $registeredBy,
        ]);
    }

    /**
     * Get status badge color
     */
    public function getStatusBadgeColorAttribute(): string
    {
        return match($this->status) {
            'registered' => 'blue',
            'linked_to_company' => 'green',
            'inactive' => 'gray',
            default => 'gray',
        };
    }

    /**
     * Get status display name
     */
    public function getStatusDisplayNameAttribute(): string
    {
        return match($this->status) {
            'registered' => 'Registered',
            'linked_to_company' => 'Linked to Company',
            'inactive' => 'Inactive',
            default => ucfirst($this->status),
        };
    }

    /**
     * Sync with company interns table
     * Called when application is accepted
     */
    public static function syncWithCompanyInterns($studentId, $companyId, $applicationId): void
    {
        $rfidRegistration = self::where('student_id', $studentId)
            ->where('status', 'registered')
            ->first();

        if (!$rfidRegistration) {
            return;
        }

        $company = Company::find($companyId);
        if (!$company) {
            return;
        }

        $rfidRegistration->linkToCompany($companyId, $company->name, $applicationId);
    }
}
