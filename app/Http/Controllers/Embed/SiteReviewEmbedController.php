<?php

namespace App\Http\Controllers\Embed;

use App\Http\Controllers\Controller;
use App\Models\ReviewComment;
use App\Models\SiteReview;
use App\Services\SiteReviews;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

// What the embed script (resources/js/embed) asks of a review: the review
// itself, a page's pins, and adding pins and replies and checking them off.
// AuthenticateSiteReview has found the review from the token already.
class SiteReviewEmbedController extends Controller
{
    public function __construct(private SiteReviews $reviews) {}

    public function show(Request $request): JsonResponse
    {
        $review = $this->review($request);

        return response()->json([
            'name' => $review->name,
            'project' => $review->project->name,
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['url' => ['required', 'string', 'max:2048']]);

        $comments = $this->review($request)->comments()
            ->where('page_key', SiteReview::pageKey($data['url']))
            ->with('replies')->orderBy('id')->get();

        return response()->json([
            'comments' => $comments->map(fn (ReviewComment $comment) => $this->reviews->forEmbed($comment))->values(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'page_url' => ['required', 'string', 'max:2048', 'url'],
            'page_title' => ['nullable', 'string', 'max:255'],
            'selector' => ['nullable', 'string', 'max:2000'],
            'offset_x' => ['nullable', 'numeric', 'between:0,100'],
            'offset_y' => ['nullable', 'numeric', 'between:0,100'],
            'doc_x' => ['required', 'numeric', 'between:0,100'],
            'doc_y' => ['required', 'numeric', 'between:0,100'],
            'viewport_width' => ['required', 'integer', 'min:1', 'max:20000'],
            'viewport_height' => ['nullable', 'integer', 'min:1', 'max:20000'],
            'element_tag' => ['nullable', 'string', 'max:32'],
            'element_text' => ['nullable', 'string', 'max:255'],
            'body' => ['required', 'string', 'max:5000'],
            'author_name' => ['required', 'string', 'max:255'],
            'author_email' => ['required', 'email', 'max:255'],
        ]);

        $comment = $this->reviews->comment($this->review($request), $data);

        return response()->json(['comment' => $this->reviews->forEmbed($comment)], 201);
    }

    public function reply(Request $request, ReviewComment $comment): JsonResponse
    {
        $this->ownComment($request, $comment);

        $data = $request->validate([
            'body' => ['required', 'string', 'max:5000'],
            'author_name' => ['required', 'string', 'max:255'],
            'author_email' => ['required', 'email', 'max:255'],
        ]);

        $this->reviews->reply($comment, $data['body'], $data['author_name'], $data['author_email']);

        return response()->json(['comment' => $this->reviews->forEmbed($comment->fresh())], 201);
    }

    public function update(Request $request, ReviewComment $comment): JsonResponse
    {
        $this->ownComment($request, $comment);

        $data = $request->validate([
            'status' => ['required', Rule::in([ReviewComment::OPEN, ReviewComment::RESOLVED])],
            'author_name' => ['nullable', 'string', 'max:255'],
        ]);

        $this->reviews->setStatus($comment, $data['status'], $data['author_name'] ?? null);

        return response()->json(['comment' => $this->reviews->forEmbed($comment->fresh())]);
    }

    private function review(Request $request): SiteReview
    {
        return $request->attributes->get('siteReview');
    }

    private function ownComment(Request $request, ReviewComment $comment): void
    {
        abort_unless($comment->site_review_id === $this->review($request)->id, 404);
    }
}
