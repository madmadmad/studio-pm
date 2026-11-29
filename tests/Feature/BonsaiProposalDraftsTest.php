<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Proposal;
use App\Models\Service;
use App\Services\BonsaiImport\BonsaiProposalDrafts;
use App\Services\BonsaiImport\ImportRecords;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

// bonsai:proposal-drafts: a Bonsai proposal still out with the client,
// made again as the app's own on its project.
class BonsaiProposalDraftsTest extends TestCase
{
    use RefreshDatabase;

    private function bonsai(): array
    {
        return [[
            'id' => 481940, 'title' => 'ProTurf SAP Feed Updates', 'status' => 'sent',
            'client_company_name' => 'Acme', 'client_email' => 'Pat@acme.test',
            'project_id' => 777, 'project_title' => 'ProTurf SAP Feed Updates', 'sent_at' => '2026-11-16T15:00:00.000Z',
            'proposal_sections' => [
                ['kind' => 'text', 'position' => 1, 'title' => null, 'body_html' => '<h2>Scope</h2><p>New products <script>x()</script>from the feed.</p>', 'proposal_item_packages' => []],
                ['kind' => 'fees', 'position' => 2, 'title' => 'Fee Summary', 'body_html' => null, 'proposal_item_packages' => [[
                    'title' => 'Estimate', 'body_html' => '<p>This estimate outlines the scope of work.</p>', 'total_amount' => '1150.0',
                    'proposal_items' => [
                        ['name' => 'Development', 'description' => "- non-core products\n- feed mapping", 'amount' => '5', 'rate' => '130.0', 'unit_type' => 'per_hour', 'position' => 1],
                        ['name' => 'Design', 'description' => '', 'amount' => '1', 'rate' => '500.0', 'unit_type' => 'flat', 'position' => 2],
                    ],
                ]]],
                ['kind' => 'text', 'position' => 3, 'title' => null, 'body_html' => '<h2>Madhouse</h2><p>About us.</p>', 'proposal_item_packages' => []],
            ],
        ]];
    }

    public function test_it_makes_a_sent_proposal_on_the_project_with_its_items(): void
    {
        $company = Company::create(['name' => 'Acme']);
        $contact = $company->contacts()->create(['name' => 'Pat', 'email' => 'pat@acme.test']);
        $project = $company->projects()->create(['name' => 'ProTurf SAP Feed Updates', 'status' => 'estimated']);
        (new ImportRecords)->remember('project:777', $project);
        $development = Service::create(['name' => 'Development', 'default_rate' => 140, 'unit' => 'hourly']);
        Service::create(['name' => 'Design', 'default_rate' => 140, 'unit' => 'hourly']);

        $dry = app(BonsaiProposalDrafts::class)->run($this->bonsai(), [481940], false);
        $this->assertSame(1, $dry->counts['Proposals made (sent)']);
        $this->assertSame(0, Proposal::count());

        app(BonsaiProposalDrafts::class)->run($this->bonsai(), [481940], true);
        app(BonsaiProposalDrafts::class)->run($this->bonsai(), [481940], true); // again: skipped

        $proposal = Proposal::with('items')->sole();
        $this->assertSame('sent', $proposal->status);
        $this->assertSame('2026-11-16', $proposal->sent_at->toDateString());
        $this->assertSame($project->id, $proposal->project_id);
        $this->assertSame($contact->id, $proposal->contact_id);
        $this->assertStringContainsString('<h2>Scope</h2>', $proposal->body);
        $this->assertStringNotContainsString('script', $proposal->body);
        $this->assertStringNotContainsString('About us', $proposal->body);
        $this->assertSame('This estimate outlines the scope of work.', $proposal->disclaimer);
        $this->assertEquals(1150, $proposal->estimate_amount);
        // Hourly lines take the service (their hours count); flat ones don't.
        $this->assertSame([$development->id, null], $proposal->items->pluck('service_id')->all());
        $this->assertStringContainsString('<li>feed mapping</li>', $proposal->items[0]->details);

        // Accepted later: its five hours count on the project.
        $proposal->update(['status' => 'accepted']);
        $this->assertEquals(5, $project->fresh()->proposedHours());
    }

    public function test_underway_projects_get_accepted_line_items_and_their_budget(): void
    {
        $company = Company::create(['name' => 'Acme']);
        $project = $company->projects()->create(['name' => 'ProTurf SAP Feed Updates', 'status' => 'ongoing', 'budget' => 100]);
        (new ImportRecords)->remember('project:777', $project);
        $bonsai = $this->bonsai();
        $bonsai[0]['status'] = 'accepted';
        $bonsai[0]['accepted_at'] = '2026-11-18T14:00:00.000Z';
        Notification::fake();

        $report = app(BonsaiProposalDrafts::class)->run($bonsai, [481940], true, accept: true, scope: false);

        $proposal = Proposal::sole();
        $this->assertSame('accepted', $proposal->status);
        $this->assertSame('2026-11-18', $proposal->accepted_at->toDateString());
        $this->assertSame('', $proposal->body);
        $this->assertNull($proposal->disclaimer);
        $this->assertCount(2, $proposal->items);
        $this->assertEquals(1250, $project->fresh()->budget);
        $this->assertSame('ongoing', $project->fresh()->status, 'the project\'s status is left alone');
        $this->assertSame(1, $report->counts['Proposals made (accepted, as in Bonsai)']);
        Notification::assertNothingSent();
    }

    public function test_one_with_no_project_here_is_left_out(): void
    {
        $report = app(BonsaiProposalDrafts::class)->run($this->bonsai(), [481940], true);

        $this->assertSame(0, Proposal::count());
        $this->assertCount(1, $report->review['No project here for it (not made)']);
    }
}
