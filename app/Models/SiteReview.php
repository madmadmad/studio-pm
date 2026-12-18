<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

// A project's dev site opened for client comments (see the migration).
class SiteReview extends Model
{
    protected $fillable = ['project_id', 'name', 'dev_url', 'allowed_origins', 'token', 'is_active', 'created_by'];

    protected $casts = [
        'allowed_origins' => 'array',
        'is_active' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::creating(function (SiteReview $review) {
            $review->token ??= static::newToken();
        });
    }

    public static function newToken(): string
    {
        return Str::random(40);
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function comments(): HasMany
    {
        return $this->hasMany(ReviewComment::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    // "https://dev.example.com/some/page" → "https://dev.example.com": the
    // scheme, host and any port, the way a browser sends Origin.
    public static function originOf(string $url): ?string
    {
        $parts = parse_url(trim($url));
        if (empty($parts['scheme']) || empty($parts['host']) || ! in_array(strtolower($parts['scheme']), ['http', 'https'], true)) {
            return null;
        }

        return strtolower($parts['scheme']).'://'.strtolower($parts['host']).(isset($parts['port']) ? ':'.$parts['port'] : '');
    }

    public function allowsOrigin(?string $origin): bool
    {
        return $origin !== null && in_array(strtolower(rtrim($origin, '/')), $this->allowed_origins ?? [], true);
    }

    // The link a client opens to start reviewing: the dev site with the
    // review's token on it (the embed keeps it from there).
    public function reviewLink(): string
    {
        $url = $this->dev_url;
        $glue = str_contains($url, '?') ? '&' : '?';

        return $url.$glue.'review='.$this->token;
    }

    // The page a pin is on, as one key, whichever of the review's origins
    // it was opened on: its path and query (sorted, without `review`).
    public static function pageKey(string $url): string
    {
        return sha1(static::normalizePage($url));
    }

    public static function normalizePage(string $url): string
    {
        $parts = parse_url($url);
        $path = '/'.trim($parts['path'] ?? '/', '/');

        parse_str($parts['query'] ?? '', $query);
        unset($query['review']);
        ksort($query);

        return $path.($query ? '?'.http_build_query($query) : '');
    }
}
