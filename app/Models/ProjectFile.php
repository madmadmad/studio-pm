<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// A file on a project, on the private disk: one the team uploaded (the
// Files tab), or a proposal from Bonsai kept as its PDF (`bonsai` holds its
// title, status, total and dates; shown on the Proposals tab). Never a raw
// storage URL -- downloads go through ProjectFileController, which checks
// who's asking first.
class ProjectFile extends Model
{
    protected $fillable = ['project_id', 'user_id', 'disk', 'path', 'filename', 'mime_type', 'size', 'bonsai_proposal_id', 'bonsai'];

    protected $hidden = ['disk', 'path'];

    protected $appends = ['url'];

    protected $casts = [
        'bonsai' => 'array',
    ];

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function scopeUploads(Builder $query): void
    {
        $query->whereNull('bonsai_proposal_id');
    }

    public function scopeBonsaiProposals(Builder $query): void
    {
        $query->whereNotNull('bonsai_proposal_id');
    }

    public function getUrlAttribute(): string
    {
        return route('project-files.show', $this);
    }
}
