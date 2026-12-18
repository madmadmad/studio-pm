<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Project;
use App\Models\ReviewComment;
use App\Models\ReviewReply;
use App\Models\SiteReview;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// Site reviews: clients pin comments on a project's dev site through the
// embed, and the team checks them off on the project's Site Reviews tab.
class SiteReviewsTest extends TestCase
{
    use RefreshDatabase;

    private const ORIGIN = 'https://dev.alderfinch.test';

    private User $admin;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create();
        $company = Company::create(['name' => 'Alder & Finch Design']);
        $this->project = Project::create(['company_id' => $company->id, 'name' => 'Website refresh', 'status' => 'active']);
    }

    private function review(array $fields = []): SiteReview
    {
        $this->actingAs($this->admin)->postJson("/api/projects/{$this->project->id}/site-reviews", [
            'name' => 'Homepage review',
            'dev_url' => self::ORIGIN.'/home',
            'allowed_origins' => ['https://www.dev.alderfinch.test'],
            ...$fields,
        ])->assertCreated();

        return SiteReview::latest('id')->firstOrFail();
    }

    private function embed(SiteReview $review, string $origin = self::ORIGIN): static
    {
        // Embed requests carry no session: forget the staff sign-in.
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(['Origin' => $origin, 'X-Review-Token' => $review->token]);
    }

    private function pin(array $fields = []): array
    {
        return [
            'page_url' => self::ORIGIN.'/about?b=2&a=1&review=abc#team',
            'page_title' => 'About us',
            'selector' => 'main > section:nth-child(2) h2',
            'offset_x' => 25.5,
            'offset_y' => 50,
            'doc_x' => 30.1234,
            'doc_y' => 12.5,
            'viewport_width' => 1440,
            'viewport_height' => 900,
            'element_tag' => 'h2',
            'element_text' => 'Our team',
            'body' => "Can this heading be bigger?\nIt gets lost.",
            'author_name' => 'Rosa Alder',
            'author_email' => 'rosa@alderfinch.co',
            ...$fields,
        ];
    }

    public function test_a_review_keeps_the_dev_sites_origin_and_any_others(): void
    {
        $review = $this->review();

        $this->assertSame([self::ORIGIN, 'https://www.dev.alderfinch.test'], $review->allowed_origins);
        $this->assertSame(40, strlen($review->token));
        $this->assertSame(self::ORIGIN.'/home?review='.$review->token, $review->reviewLink());
    }

    public function test_an_address_that_isnt_one_is_refused(): void
    {
        $this->actingAs($this->admin)->postJson("/api/projects/{$this->project->id}/site-reviews", [
            'name' => 'Review', 'dev_url' => self::ORIGIN, 'allowed_origins' => ['not a site'],
        ])->assertUnprocessable()->assertJsonValidationErrors('allowed_origins');
    }

    public function test_a_pin_is_saved_with_its_anchor_and_makes_no_task(): void
    {
        $review = $this->review();

        $response = $this->embed($review)->postJson('/review-api/comments', $this->pin())
            ->assertCreated()
            ->assertHeader('Access-Control-Allow-Origin', self::ORIGIN);

        $comment = ReviewComment::findOrFail($response->json('comment.id'));
        $this->assertSame(SiteReview::pageKey(self::ORIGIN.'/about?a=1&b=2'), $comment->page_key);
        $this->assertSame('main > section:nth-child(2) h2', $comment->selector);
        $this->assertSame(25.5, $comment->offset_x);
        $this->assertSame('open', $comment->status);
        $this->assertSame(0, $this->project->tasks()->count());
        $this->assertSame(0, $this->project->scheduleItems()->count());
    }

    public function test_a_page_lists_its_own_pins_whichever_address_and_order_its_query_has(): void
    {
        $review = $this->review();
        $this->embed($review)->postJson('/review-api/comments', $this->pin())->assertCreated();
        $this->embed($review)->postJson('/review-api/comments', $this->pin(['page_url' => self::ORIGIN.'/contact']))->assertCreated();

        $this->embed($review, 'https://www.dev.alderfinch.test')
            ->getJson('/review-api/comments?url='.urlencode('https://www.dev.alderfinch.test/about?a=1&b=2'))
            ->assertOk()
            ->assertJsonCount(1, 'comments')
            ->assertJsonPath('comments.0.anchor.selector', 'main > section:nth-child(2) h2')
            ->assertJsonPath('comments.0.status', 'open');
    }

    public function test_the_token_and_origin_are_both_needed(): void
    {
        $review = $this->review();

        $this->embed($review, 'https://evil.test')->postJson('/review-api/comments', $this->pin())
            ->assertUnauthorized()
            ->assertHeaderMissing('Access-Control-Allow-Origin');

        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Origin' => self::ORIGIN, 'X-Review-Token' => 'wrong'])
            ->postJson('/review-api/comments', $this->pin())
            ->assertUnauthorized();

        $this->assertSame(0, ReviewComment::count());
    }

    public function test_a_preflight_is_answered_only_for_a_reviews_origin(): void
    {
        $this->review();

        $this->withHeaders(['Origin' => self::ORIGIN, 'Access-Control-Request-Method' => 'POST'])
            ->options('/review-api/comments')
            ->assertNoContent()
            ->assertHeader('Access-Control-Allow-Origin', self::ORIGIN)
            ->assertHeader('Access-Control-Allow-Headers', 'Content-Type, Accept, X-Review-Token');

        $this->withHeaders(['Origin' => 'https://evil.test', 'Access-Control-Request-Method' => 'POST'])
            ->options('/review-api/comments')
            ->assertForbidden()
            ->assertHeaderMissing('Access-Control-Allow-Origin');
    }

    public function test_a_review_turned_off_or_given_a_new_link_shuts_the_old_link_out(): void
    {
        $review = $this->review();

        $this->actingAs($this->admin)->patchJson("/api/site-reviews/{$review->id}", ['is_active' => false])->assertOk();
        $this->embed($review->fresh())->getJson('/review-api/review')->assertForbidden()->assertJsonPath('closed', true);

        $this->actingAs($this->admin)->patchJson("/api/site-reviews/{$review->id}", ['is_active' => true])->assertOk();
        $old = $review->fresh();
        $this->actingAs($this->admin)->postJson("/api/site-reviews/{$review->id}/token")->assertOk();

        $this->embed($old)->getJson('/review-api/review')->assertUnauthorized();
        $this->embed($review->fresh())->getJson('/review-api/review')->assertOk()->assertJsonPath('project', 'Website refresh');
    }

    public function test_checking_a_pin_off_in_the_app_resolves_it_on_the_site(): void
    {
        $review = $this->review();
        $id = $this->embed($review)->postJson('/review-api/comments', $this->pin())->json('comment.id');

        $this->actingAs($this->admin)->patchJson("/api/review-comments/{$id}", ['status' => 'resolved'])
            ->assertOk()
            ->assertJsonPath('reviews.0.open_count', 0)
            ->assertJsonPath('reviews.0.pages.0.comments.0.resolved_by', $this->admin->name);

        $this->embed($review)->getJson('/review-api/comments?url='.urlencode(self::ORIGIN.'/about?a=1&b=2'))
            ->assertJsonPath('comments.0.status', 'resolved');

        $this->actingAs($this->admin)->patchJson("/api/review-comments/{$id}", ['status' => 'open'])->assertOk();
        $comment = ReviewComment::find($id);
        $this->assertSame('open', $comment->status);
        $this->assertNull($comment->resolved_at);
        $this->assertNull($comment->resolved_by);
    }

    public function test_a_reviewer_can_resolve_and_reopen_on_the_site(): void
    {
        $review = $this->review();
        $id = $this->embed($review)->postJson('/review-api/comments', $this->pin())->json('comment.id');

        $this->embed($review)->patchJson("/review-api/comments/{$id}", ['status' => 'resolved', 'author_name' => 'Rosa Alder'])
            ->assertOk()
            ->assertJsonPath('comment.status', 'resolved')
            ->assertJsonPath('comment.resolved_by', 'Rosa Alder');

        $this->embed($review)->patchJson("/review-api/comments/{$id}", ['status' => 'open'])->assertOk();
        $this->assertSame('open', ReviewComment::find($id)->status);
    }

    public function test_replies_from_the_site_and_the_team_share_the_thread(): void
    {
        $review = $this->review();
        $id = $this->embed($review)->postJson('/review-api/comments', $this->pin())->json('comment.id');

        $this->embed($review)->postJson("/review-api/comments/{$id}/replies", [
            'body' => 'Also the subhead', 'author_name' => 'Priya Sen', 'author_email' => 'priya@alderfinch.co',
        ])->assertCreated()->assertJsonPath('comment.replies.0.author_name', 'Priya Sen');

        $this->actingAs($this->admin)->postJson("/api/review-comments/{$id}/replies", ['body' => 'On it'])
            ->assertCreated()
            ->assertJsonPath('reviews.0.pages.0.comments.0.replies.1.is_team', true);
    }

    public function test_a_pin_from_another_review_cant_be_touched(): void
    {
        $mine = $this->review();
        $theirs = $this->review(['name' => 'Other', 'dev_url' => 'https://other.test']);
        $id = $this->embed($theirs, 'https://other.test')->postJson('/review-api/comments', $this->pin(['page_url' => 'https://other.test/']))->json('comment.id');

        $this->embed($mine)->patchJson("/review-api/comments/{$id}", ['status' => 'resolved'])->assertNotFound();
        $this->embed($mine)->postJson("/review-api/comments/{$id}/replies", ['body' => 'x', 'author_name' => 'A', 'author_email' => 'a@a.co'])->assertNotFound();
    }

    public function test_the_tab_lists_pins_by_page_with_their_tasks(): void
    {
        $review = $this->review();
        $this->embed($review)->postJson('/review-api/comments', $this->pin())->assertCreated();

        $this->actingAs($this->admin)->getJson("/api/projects/{$this->project->id}/site-reviews")
            ->assertOk()
            ->assertJsonPath('reviews.0.open_count', 1)
            ->assertJsonPath('reviews.0.pages.0.path', '/about?a=1&b=2')
            ->assertJsonPath('reviews.0.pages.0.comments.0.status', 'open')
            ->assertJsonPath('reviews.0.script_tag', '<script src="'.url('/embed/review.js').'" defer></script>');
    }

    public function test_someone_not_on_the_project_cant_see_or_add_reviews(): void
    {
        $member = User::factory()->teamMember()->create();

        $this->actingAs($member)->getJson("/api/projects/{$this->project->id}/site-reviews")->assertForbidden();
        $this->actingAs($member)->postJson("/api/projects/{$this->project->id}/site-reviews", ['name' => 'X', 'dev_url' => self::ORIGIN])->assertForbidden();

        $this->project->users()->attach($member->id, ['assigned_at' => now()]);
        $this->actingAs($member)->getJson("/api/projects/{$this->project->id}/site-reviews")->assertOk();
    }

    public function test_deleting_a_review_deletes_its_pins(): void
    {
        $review = $this->review();
        $this->embed($review)->postJson('/review-api/comments', $this->pin())->assertCreated();

        $this->actingAs($this->admin)->deleteJson("/api/site-reviews/{$review->id}")->assertNoContent();

        $this->assertSame(0, ReviewComment::count());
    }

    public function test_a_super_admin_can_delete_a_comment_and_its_replies(): void
    {
        $review = $this->review();
        $id = $this->embed($review)->postJson('/review-api/comments', $this->pin())->json('comment.id');
        $this->embed($review)->postJson("/review-api/comments/{$id}/replies", ['body' => 'More', 'author_name' => 'Priya Sen', 'author_email' => 'priya@alderfinch.co'])->assertCreated();

        $this->actingAs($this->admin)->getJson("/api/projects/{$this->project->id}/site-reviews")->assertJsonPath('can_delete_comments', true);
        $this->actingAs($this->admin)->deleteJson("/api/review-comments/{$id}")
            ->assertOk()
            ->assertJsonPath('reviews.0.pages', []);

        $this->assertSame(0, ReviewComment::count());
        $this->assertSame(0, ReviewReply::count());
        $this->embed($review)->getJson('/review-api/comments?url='.urlencode(self::ORIGIN.'/about?a=1&b=2'))->assertJsonCount(0, 'comments');
    }

    public function test_only_a_super_admin_can_delete_a_comment(): void
    {
        $review = $this->review();
        $id = $this->embed($review)->postJson('/review-api/comments', $this->pin())->json('comment.id');

        $member = User::factory()->teamMember()->create();
        $this->project->users()->attach($member->id, ['assigned_at' => now()]);

        $this->actingAs($member)->getJson("/api/projects/{$this->project->id}/site-reviews")->assertJsonPath('can_delete_comments', false);
        $this->actingAs($member)->deleteJson("/api/review-comments/{$id}")->assertForbidden();

        // Nor from the site: the embed has no way to delete.
        $this->embed($review)->deleteJson("/review-api/comments/{$id}")->assertStatus(405);

        $this->assertSame(1, ReviewComment::count());
    }
}
