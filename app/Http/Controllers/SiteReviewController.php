<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Models\ReviewComment;
use App\Models\SiteReview;
use App\Services\SiteReviews;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

// A project's Site Reviews tab: its reviews (links, origins, on or off)
// and their pins, with the team's replies and resolving. Who may is the
// project's own question -- seeing it to look, working in it to change.
class SiteReviewController extends Controller
{
    public function __construct(private SiteReviews $reviews) {}

    public function index(Request $request, Project $project): JsonResponse
    {
        $this->authorize('view', $project);

        return response()->json([
            'reviews' => $this->reviews->forAdmin($project),
            'can_delete_comments' => $request->user()->isSuperAdmin(),
        ]);
    }

    public function store(Request $request, Project $project): JsonResponse
    {
        $this->authorize('update', $project);

        $data = $this->validated($request);

        $project->siteReviews()->create([...$data, 'created_by' => $request->user()->id]);

        return response()->json(['reviews' => $this->reviews->forAdmin($project)], 201);
    }

    public function update(Request $request, SiteReview $siteReview): JsonResponse
    {
        $this->authorize('update', $siteReview->project);

        $data = $this->validated($request, partial: true);
        if ($request->has('is_active')) {
            $data['is_active'] = $request->boolean('is_active');
        }

        $siteReview->update($data);

        return response()->json(['reviews' => $this->reviews->forAdmin($siteReview->project)]);
    }

    // A new link: the old one stops working for everyone who had it.
    public function regenerateToken(SiteReview $siteReview): JsonResponse
    {
        $this->authorize('update', $siteReview->project);

        $siteReview->update(['token' => SiteReview::newToken()]);

        return response()->json(['reviews' => $this->reviews->forAdmin($siteReview->project)]);
    }

    // The review goes, with all its pins and replies.
    public function destroy(SiteReview $siteReview): Response
    {
        $this->authorize('update', $siteReview->project);

        $siteReview->delete();

        return response()->noContent();
    }

    public function reply(Request $request, ReviewComment $reviewComment): JsonResponse
    {
        $project = $reviewComment->review->project;
        $this->authorize('update', $project);

        $data = $request->validate(['body' => ['required', 'string', 'max:5000']]);
        $user = $request->user();

        $this->reviews->reply($reviewComment, $data['body'], $user->name, $user->email, $user);

        return response()->json(['reviews' => $this->reviews->forAdmin($project)], 201);
    }

    // A comment and its replies, gone from the tab and (on its next check)
    // the site. Super admins only.
    public function destroyComment(Request $request, ReviewComment $reviewComment): JsonResponse
    {
        $project = $reviewComment->review->project;
        $this->authorize('view', $project);
        abort_unless($request->user()->isSuperAdmin(), 403, 'Only a super admin can delete comments.');

        $this->reviews->delete($reviewComment);

        return response()->json(['reviews' => $this->reviews->forAdmin($project)]);
    }

    public function setStatus(Request $request, ReviewComment $reviewComment): JsonResponse
    {
        $project = $reviewComment->review->project;
        $this->authorize('update', $project);

        $data = $request->validate(['status' => ['required', Rule::in([ReviewComment::OPEN, ReviewComment::RESOLVED])]]);

        $this->reviews->setStatus($reviewComment, $data['status'], $request->user()->name);

        return response()->json(['reviews' => $this->reviews->forAdmin($project)]);
    }

    // The dev site's own origin is always allowed; more (www and not, a
    // staging host) can be added as one per line.
    private function validated(Request $request, bool $partial = false): array
    {
        $sometimes = $partial ? ['sometimes'] : ['required'];

        $data = $request->validate([
            'name' => [...$sometimes, 'string', 'max:255'],
            'dev_url' => [...$sometimes, 'string', 'max:2048', 'url:http,https'],
            'allowed_origins' => ['sometimes', 'nullable', 'array', 'max:10'],
            'allowed_origins.*' => ['nullable', 'string', 'max:255'],
        ]);

        if (! array_key_exists('dev_url', $data) && ! array_key_exists('allowed_origins', $data)) {
            return $data;
        }

        $devUrl = $data['dev_url'] ?? $request->route('siteReview')?->dev_url;
        $origins = collect([$devUrl, ...($data['allowed_origins'] ?? $request->route('siteReview')?->allowed_origins ?? [])])
            ->filter(fn ($value) => is_string($value) && trim($value) !== '')
            ->map(function (string $value) {
                $origin = SiteReview::originOf($value);
                if (! $origin) {
                    throw ValidationException::withMessages(['allowed_origins' => "“{$value}” isn’t a web address (like https://dev.example.com)."]);
                }

                return $origin;
            })
            ->unique()->values()->all();

        return [...$data, 'allowed_origins' => $origins];
    }
}
