<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// A reply on a pin's thread: a reviewer on the site, or the team (user_id).
class ReviewReply extends Model
{
    protected $fillable = ['review_comment_id', 'user_id', 'body', 'author_name', 'author_email'];

    public function comment(): BelongsTo
    {
        return $this->belongsTo(ReviewComment::class, 'review_comment_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
