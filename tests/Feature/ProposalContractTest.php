<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Proposal;
use App\Models\StudioProfile;
use App\Models\User;
use App\Services\ProposalPdfRenderer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

// The studio's contract (Settings → Proposals), linked from every proposal:
// accepting a proposal is agreeing to it. Each proposal keeps the version
// its client was sent and accepted.
class ProposalContractTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Mail::fake();
        $this->admin = User::factory()->create();
    }

    private function upload(string $content, string $name = 'Madhouse Studio Contract.pdf'): void
    {
        $this->actingAs($this->admin)->postJson('/api/studio-profile/contract', [
            'contract' => UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n{$content}"),
        ])->assertOk()->assertJsonPath('has_contract', true)->assertJsonPath('contract_filename', $name);
    }

    private function proposal(): Proposal
    {
        $company = Company::create(['name' => 'Alder & Finch Design']);
        $company->contacts()->create(['name' => 'Rosa Alder', 'email' => 'rosa@alderfinch.co', 'is_primary' => true]);

        return $company->proposals()->create(['title' => 'Brand refresh', 'body' => '<p>Scope</p>', 'status' => 'draft']);
    }

    private function send(Proposal $proposal): void
    {
        $this->actingAs($this->admin)->postJson("/api/proposals/{$proposal->id}/send", ['method' => 'link', 'mark_as_sent' => true])->assertOk();
    }

    public function test_the_contract_is_linked_from_the_proposal_page_and_served_by_its_token(): void
    {
        $this->upload('version one');
        $proposal = $this->proposal();
        $this->send($proposal);

        $this->get("/p/{$proposal->accept_token}")->assertInertia(fn ($page) => $page
            ->where('proposal.contract_url', route('proposals.public.contract', $proposal->accept_token))
            ->missing('proposal.contract_path')
            ->missing('studio.contract_path'));
        $this->assertStringContainsString('version one', $this->get("/p/{$proposal->accept_token}/contract")->assertOk()->streamedContent());
        $this->get('/p/not-a-token/contract')->assertNotFound();
    }

    public function test_a_sent_proposal_keeps_the_version_its_client_got_and_accepting_keeps_it(): void
    {
        $this->upload('version one');
        $proposal = $this->proposal();
        $this->send($proposal);

        $this->upload('version two');
        $this->assertStringContainsString('version one', $this->get("/p/{$proposal->accept_token}/contract")->streamedContent());

        $this->postJson("/api/proposals/{$proposal->accept_token}/accept")->assertOk();
        $this->upload('version three');
        $this->assertStringContainsString('version one', $this->get("/p/{$proposal->accept_token}/contract")->streamedContent());

        // A proposal sent now gets the newest.
        $later = $this->proposal();
        $this->send($later);
        $this->assertStringContainsString('version three', $this->get("/p/{$later->accept_token}/contract")->streamedContent());
    }

    public function test_no_contract_means_no_link_and_an_old_accepted_proposal_shows_none(): void
    {
        $proposal = $this->proposal();
        $this->send($proposal);
        $this->get("/p/{$proposal->accept_token}")->assertInertia(fn ($page) => $page->where('proposal.contract_url', null));

        // Accepted before contracts were linked: uploading one now doesn't add it.
        $this->postJson("/api/proposals/{$proposal->accept_token}/accept")->assertOk();
        $this->upload('version one');
        $this->get("/p/{$proposal->accept_token}")->assertInertia(fn ($page) => $page->where('proposal.contract_url', null));
        $this->get("/p/{$proposal->accept_token}/contract")->assertNotFound();
    }

    public function test_the_pdf_says_accepting_is_agreeing_and_links_the_contract(): void
    {
        $this->upload('version one');
        $proposal = $this->proposal();
        $this->send($proposal);

        $html = view('pdfs.proposal', ['proposal' => $proposal->fresh()->load('items', 'company', 'project'), 'team' => collect(), 'about' => null, 'studio' => StudioProfile::current()])->render();

        $this->assertStringContainsString('By accepting this proposal, you agree to', $html);
        $this->assertStringContainsString(route('proposals.public.contract', $proposal->accept_token), $html);
        $this->assertNotNull(ProposalPdfRenderer::render($proposal->fresh()->load('items', 'company', 'project')));
    }

    public function test_only_settings_can_change_it_and_staff_can_view_it(): void
    {
        $member = User::factory()->teamMember()->create();
        $this->actingAs($member)->postJson('/api/studio-profile/contract', ['contract' => UploadedFile::fake()->create('c.pdf', 10, 'application/pdf')])->assertForbidden();
        $this->actingAs($this->admin)->postJson('/api/studio-profile/contract', ['contract' => UploadedFile::fake()->create('c.docx', 10)])->assertUnprocessable();

        $this->upload('version one');
        $this->actingAs($this->admin, 'web')->get('/settings')->assertInertia(fn ($page) => $page->where('contract.has_contract', true));
        $this->actingAs($this->admin, 'web')->get('/settings/contract')->assertOk();

        $this->actingAs($this->admin)->deleteJson('/api/studio-profile/contract')->assertNoContent();
        $this->assertFalse(StudioProfile::current()->contractSummary()['has_contract']);
    }
}
