<?php

namespace App\Services;

use App\Events\SiteReviewActivity;
use App\Models\Project;
use App\Models\ReviewComment;
use App\Models\ReviewReply;
use App\Models\SiteReview;
use App\Models\User;

// The work behind site reviews: a new pin, replies, checking pins off and
// reopening them, and how a review and its pins are shown -- to the embed
// (forEmbed) and to the team (forAdmin). Pins live here only: no tasks.
class SiteReviews
{
    // `$data` is validated by the embed controller.
    public function comment(SiteReview $review, array $data): ReviewComment
    {
        $comment = $review->comments()->create([
            ...$data,
            'page_key' => SiteReview::pageKey($data['page_url']),
            'status' => ReviewComment::OPEN,
        ]);

        static::changed($review->project_id);

        return $comment;
    }

    public function reply(ReviewComment $comment, string $body, string $name, ?string $email, ?User $user = null): ReviewReply
    {
        $reply = $comment->replies()->create([
            'body' => $body,
            'author_name' => $name,
            'author_email' => $email,
            'user_id' => $user?->id,
        ]);

        static::changed($comment->review->project_id);

        return $reply;
    }

    // A comment and its replies (they cascade).
    public function delete(ReviewComment $comment): void
    {
        $projectId = $comment->review->project_id;
        $comment->delete();

        static::changed($projectId);
    }

    // Checked off or reopened, from the tab or the site; `$by` is who.
    public function setStatus(ReviewComment $comment, string $status, ?string $by = null): void
    {
        $comment->markStatus($status, $by);

        static::changed($comment->review->project_id);
    }

    // Tell open Site Reviews tabs. A broadcast that can't be sent (Reverb
    // down) is logged, never a failed comment.
    public static function changed(int $projectId): void
    {
        rescue(fn () => SiteReviewActivity::dispatch($projectId));
    }

    // The page the pin is on, opened in review mode with the pin's thread
    // open (the embed reads #review-pin-…).
    public function pinLink(SiteReview $review, ReviewComment $comment): string
    {
        $url = preg_replace('/#.*$/', '', $comment->page_url);
        $parts = parse_url($url);
        parse_str($parts['query'] ?? '', $query);
        $query['review'] = $review->token;

        $base = ($parts['scheme'] ?? 'https').'://'.($parts['host'] ?? '').(isset($parts['port']) ? ':'.$parts['port'] : '').($parts['path'] ?? '/');

        return $base.'?'.http_build_query($query).'#review-pin-'.$comment->id;
    }

    public function forEmbed(ReviewComment $comment): array
    {
        $comment->loadMissing('replies');

        return [
            'id' => $comment->id,
            'page_key' => $comment->page_key,
            'anchor' => [
                'selector' => $comment->selector,
                'offset_x' => $comment->offset_x,
                'offset_y' => $comment->offset_y,
                'doc_x' => $comment->doc_x,
                'doc_y' => $comment->doc_y,
                'viewport_width' => $comment->viewport_width,
            ],
            'body' => $comment->body,
            'author_name' => $comment->author_name,
            'status' => $comment->status,
            'resolved_by' => $comment->resolved_by,
            'created_at' => $comment->created_at?->toIso8601String(),
            'replies' => $comment->replies->map(fn (ReviewReply $reply) => [
                'id' => $reply->id,
                'body' => $reply->body,
                'author_name' => $reply->author_name,
                'is_team' => $reply->user_id !== null,
                'created_at' => $reply->created_at?->toIso8601String(),
            ])->values(),
        ];
    }

    // A project's reviews for its Site Reviews tab: each with its links and
    // its pins grouped by page, newest page first.
    public function forAdmin(Project $project): array
    {
        $reviews = $project->siteReviews()
            ->with(['comments' => fn ($q) => $q->with('replies')->orderBy('id')])
            ->orderByDesc('id')
            ->get();

        return $reviews->map(fn (SiteReview $review) => [
            'id' => $review->id,
            'name' => $review->name,
            'dev_url' => $review->dev_url,
            'allowed_origins' => $review->allowed_origins,
            'is_active' => $review->is_active,
            'review_link' => $review->reviewLink(),
            'script_tag' => self::scriptTag(),
            'open_count' => $review->comments->where('status', ReviewComment::OPEN)->count(),
            'pages' => $review->comments->groupBy('page_key')
                ->map(fn ($comments) => [
                    'key' => $comments->first()->page_key,
                    'path' => SiteReview::normalizePage($comments->first()->page_url),
                    'title' => $comments->last()->page_title,
                    'comments' => $comments->map(fn (ReviewComment $comment) => [
                        'id' => $comment->id,
                        'body' => $comment->body,
                        'author_name' => $comment->author_name,
                        'author_email' => $comment->author_email,
                        'status' => $comment->status,
                        'created_at' => $comment->created_at?->toIso8601String(),
                        'pin_link' => $this->pinLink($review, $comment),
                        'resolved_at' => $comment->resolved_at?->toIso8601String(),
                        'resolved_by' => $comment->resolved_by,
                        'replies' => $comment->replies->map(fn (ReviewReply $reply) => [
                            'id' => $reply->id,
                            'body' => $reply->body,
                            'author_name' => $reply->author_name,
                            'is_team' => $reply->user_id !== null,
                            'created_at' => $reply->created_at?->toIso8601String(),
                        ])->values(),
                    ])->values(),
                    'latest' => $comments->max('id'),
                ])
                ->sortByDesc('latest')->values(),
        ])->all();
    }

    // The one tag every dev site gets: the token in the review link picks
    // the review, so it's the same everywhere.
    public static function scriptTag(): string
    {
        return '<script src="'.url('/embed/review.js').'" defer></script>';
    }
}
