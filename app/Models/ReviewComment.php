<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

// A pin on a review's dev site, and the start of its thread.
class ReviewComment extends Model
{
    public const OPEN = 'open';

    public const RESOLVED = 'resolved';

    protected $fillable = [
        'site_review_id', 'page_url', 'page_key', 'page_title',
        'selector', 'offset_x', 'offset_y', 'doc_x', 'doc_y', 'viewport_width', 'viewport_height',
        'element_tag', 'element_text', 'body', 'author_name', 'author_email', 'status', 'resolved_at', 'resolved_by',
    ];

    protected $casts = [
        'offset_x' => 'float',
        'offset_y' => 'float',
        'doc_x' => 'float',
        'doc_y' => 'float',
        'viewport_width' => 'integer',
        'viewport_height' => 'integer',
        'resolved_at' => 'datetime',
    ];

    public function review(): BelongsTo
    {
        return $this->belongsTo(SiteReview::class, 'site_review_id');
    }

    public function replies(): HasMany
    {
        return $this->hasMany(ReviewReply::class)->orderBy('id');
    }

    public function isResolved(): bool
    {
        return $this->status === self::RESOLVED;
    }

    // Checked off (by `$by`, a name) or reopened.
    public function markStatus(string $status, ?string $by = null): void
    {
        if ($this->status === $status) {
            return;
        }

        $this->forceFill([
            'status' => $status,
            'resolved_at' => $status === self::RESOLVED ? now() : null,
            'resolved_by' => $status === self::RESOLVED ? $by : null,
        ])->save();
    }
}
