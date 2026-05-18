<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Section extends Model
{
    use HasFactory;

    protected $fillable = [
        'department_id',
        'name',
        'code',
        'passkey',
        'max_students',
        'enrolled_count',
        'is_active',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'max_students' => 'integer',
        'enrolled_count' => 'integer',
    ];

    protected $hidden = [
        'passkey', // Hide passkey from serialization
    ];

    /**
     * Get department for this section
     */
    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    /**
     * Get enrollments for this section
     */
    public function enrollments(): HasMany
    {
        return $this->hasMany(StudentEnrollment::class);
    }

    /**
     * Get students enrolled in this section
     */
    public function students(): HasMany
    {
        return $this->hasMany(User::class, 'section_id');
    }

    /**
     * Scope for active sections
     */
    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    /**
     * Check if section has available slots
     */
    public function hasAvailableSlots(): bool
    {
        return $this->enrolled_count < $this->max_students;
    }

    /**
     * Get available slots count
     */
    public function getAvailableSlotsAttribute(): int
    {
        return max(0, $this->max_students - $this->enrolled_count);
    }

    /**
     * Increment enrolled count
     */
    public function incrementEnrolledCount(): void
    {
        $this->increment('enrolled_count');
    }

    /**
     * Decrement enrolled count
     */
    public function decrementEnrolledCount(): void
    {
        if ($this->enrolled_count > 0) {
            $this->decrement('enrolled_count');
        }
    }

    /**
     * Verify passkey
     */
    public function verifyPasskey(string $passkey): bool
    {
        return $this->passkey === $passkey && $this->is_active;
    }

    /**
     * Generate a new random passkey
     */
    public static function generatePasskey(): string
    {
        $characters = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789'; // Removed similar looking characters
        $passkey = '';
        for ($i = 0; $i < 6; $i++) {
            $passkey .= $characters[random_int(0, strlen($characters) - 1)];
        }
        return strtoupper($passkey);
    }

    /**
     * Get full section name
     */
    public function getFullNameAttribute(): string
    {
        return "{$this->department->name} - {$this->name}";
    }
}
