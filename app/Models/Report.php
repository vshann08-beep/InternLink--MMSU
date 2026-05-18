<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

class Report extends Model
{
    use HasFactory;

    protected $fillable = [
        'title',
        'type',
        'generated_by',
        'generated_by_type', // 'hti', 'coordinator', 'admin'
        'company_id',
        'department',
        'parameters',
        'data',
        'file_url',
        'file_size',
        'start_date',
        'end_date',
        'is_public',
        'synced_to_coordinators',
        'synced_at',
    ];

    protected $casts = [
        'parameters' => 'array',
        'data' => 'array',
        'start_date' => 'date',
        'end_date' => 'date',
        'synced_at' => 'datetime',
        'is_public' => 'boolean',
        'synced_to_coordinators' => 'boolean',
        'file_size' => 'integer',
    ];

    /**
     * Boot method to clear cache on changes
     */
    protected static function boot()
    {
        parent::boot();

        static::created(function () {
            self::clearCache();
        });

        static::updated(function () {
            self::clearCache();
        });

        static::deleted(function () {
            self::clearCache();
        });
    }

    /**
     * Clear all report caches
     */
    public static function clearCache(): void
    {
        Cache::forget('reports:hti');
        Cache::forget('reports:coordinator');
        Cache::forget('reports:summary');
        Cache::forget('reports:analytics');
        Cache::flush();
    }

    /**
     * Relationship: Report belongs to company
     */
    public function company()
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * Relationship: Report belongs to user who generated it
     */
    public function generator()
    {
        return $this->belongsTo(User::class, 'generated_by');
    }

    /**
     * Scope: Reports accessible by HTI
     */
    public function scopeAccessibleByHTI($query, $companyId)
    {
        return $query->where('company_id', $companyId)
                    ->where(function ($q) {
                        $q->where('generated_by_type', 'hti')
                          ->orWhere('is_public', true);
                    })
                    ->orderBy('created_at', 'desc');
    }

    /**
     * Scope: Reports accessible by Coordinator
     */
    public function scopeAccessibleByCoordinator($query, $department = null)
    {
        $query = $query->where('synced_to_coordinators', true)
                      ->where('is_public', true);
        
        if ($department) {
            $query->where(function ($q) use ($department) {
                $q->where('department', $department)
                  ->orWhereNull('department');
            });
        }
        
        return $query->orderBy('synced_at', 'desc')
                     ->orderBy('created_at', 'desc');
    }

    /**
     * Scope: By report type
     */
    public function scopeByType($query, $type)
    {
        return $query->where('type', $type);
    }

    /**
     * Scope: Recent reports
     */
    public function scopeRecent($query, $days = 30)
    {
        return $query->where('created_at', '>=', now()->subDays($days));
    }

    /**
     * Get report type display name
     */
    public function getTypeDisplayAttribute(): string
    {
        return match($this->type) {
            'summary' => 'Program Summary Report',
            'students' => 'Student Performance Report',
            'companies' => 'Partner Company Report',
            'analytics' => 'Detailed Analytics Report',
            'attendance' => 'Attendance Report',
            'custom' => 'Custom Report',
            default => ucfirst($this->type) . ' Report',
        };
    }

    /**
     * Get report icon
     */
    public function getIconAttribute(): string
    {
        return match($this->type) {
            'summary' => 'fas fa-chart-pie',
            'students' => 'fas fa-users',
            'companies' => 'fas fa-building',
            'analytics' => 'fas fa-chart-line',
            'attendance' => 'fas fa-clock',
            'custom' => 'fas fa-file-alt',
            default => 'fas fa-file',
        };
    }

    /**
     * Get file size in human readable format
     */
    public function getFileSizeFormattedAttribute(): string
    {
        $size = $this->file_size;
        
        if ($size < 1024) return $size . ' B';
        if ($size < 1048576) return round($size / 1024, 2) . ' KB';
        return round($size / 1048576, 2) . ' MB';
    }

    /**
     * Mark as synced to coordinators
     */
    public function markAsSynced(): void
    {
        $this->synced_to_coordinators = true;
        $this->synced_at = now();
        $this->save();
    }

    /**
     * Get cached HTI reports
     */
    public static function getCachedHTIReports(int $companyId, int $minutes = 5): array
    {
        return Cache::remember("reports:hti:{$companyId}", $minutes * 60, function () use ($companyId) {
            return self::accessibleByHTI($companyId)
                ->limit(50)
                ->get()
                ->map(function ($report) {
                    return [
                        'id' => $report->id,
                        'title' => $report->title,
                        'type' => $report->type,
                        'type_display' => $report->type_display,
                        'icon' => $report->icon,
                        'generated_at' => $report->created_at->toISOString(),
                        'date_range' => [
                            'start' => $report->start_date?->format('Y-m-d'),
                            'end' => $report->end_date?->format('Y-m-d'),
                        ],
                        'file_url' => $report->file_url,
                        'file_size' => $report->file_size_formatted,
                        'is_public' => $report->is_public,
                        'synced' => $report->synced_to_coordinators,
                        'parameters' => $report->parameters,
                    ];
                })
                ->toArray();
        });
    }

    /**
     * Get cached Coordinator reports
     */
    public static function getCachedCoordinatorReports(?string $department = null, int $minutes = 5): array
    {
        $cacheKey = "reports:coordinator:" . ($department ?? 'all');
        
        return Cache::remember($cacheKey, $minutes * 60, function () use ($department) {
            return self::accessibleByCoordinator($department)
                ->limit(50)
                ->get()
                ->map(function ($report) {
                    return [
                        'id' => $report->id,
                        'title' => $report->title,
                        'type' => $report->type,
                        'type_display' => $report->type_display,
                        'icon' => $report->icon,
                        'generated_at' => $report->synced_at?->toISOString() ?? $report->created_at->toISOString(),
                        'date_range' => [
                            'start' => $report->start_date?->format('Y-m-d'),
                            'end' => $report->end_date?->format('Y-m-d'),
                        ],
                        'file_url' => $report->file_url,
                        'file_size' => $report->file_size_formatted,
                        'company_name' => $report->company?->name ?? 'Unknown Company',
                        'department' => $report->department,
                    ];
                })
                ->toArray();
        });
    }
}
