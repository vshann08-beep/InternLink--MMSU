<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class JournalEntry extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'title',
        'content',
        'category',
        'tags',
        'entry_date',
        'word_count',
    ];

    protected $casts = [
        'tags' => 'array',
        'entry_date' => 'date',
        'word_count' => 'integer',
    ];

    /**
     * Get the user that owns this journal entry.
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Calculate word count from content before saving.
     */
    protected static function boot(): void
    {
        parent::boot();

        static::saving(function ($entry) {
            if ($entry->content) {
                $entry->word_count = str_word_count(strip_tags($entry->content));
            }
        });
    }
}
