<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

// A project tag (Brand, Website...): a name and a color, any number to a
// project. For finding projects only -- what an invoice posts to is its
// category (InvoiceCategory), not its project's tags. Managed in Settings.
class Tag extends Model
{
    // A hex color, as the color picker gives it.
    const COLOR_PATTERN = '/^#[0-9A-Fa-f]{6}$/';

    // What a new tag starts as, the next in turn (the theme's chart
    // palette, as for to-do groups), until recolored.
    const DEFAULT_COLORS = TodoCategory::DEFAULT_COLORS;

    protected $fillable = ['name', 'color'];

    protected $hidden = ['pivot'];

    public function projects(): BelongsToMany
    {
        return $this->belongsToMany(Project::class);
    }
}
