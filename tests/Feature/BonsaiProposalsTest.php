<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Project;
use App\Models\ProjectFile;
use App\Services\BonsaiImport\BonsaiImport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

// bonsai:proposals, after bonsai:import: each Bonsai proposal's PDF onto its
// project (tests/Fixtures/bonsai/proposals*).
class BonsaiProposalsTest extends TestCase
{
    use RefreshDatabase;

    private string $json;

    protected function setUp(): void
    {
        parent::setUp();
        config(['filesystems.private_disk' => 'private']);
        Storage::fake('private');
        Storage::fake('local');

        $dir = base_path('tests/Fixtures/bonsai');
        app(BonsaiImport::class)->run("{$dir}/expenses.csv", "{$dir}/invoices.csv", "{$dir}/items.jsonl", '2025-01-01', true);

        // The third proposal went out ten days ago: still awaiting an answer.
        $this->json = tempnam(sys_get_temp_dir(), 'proposals-');
        file_put_contents($this->json, str_replace('__RECENT__', now()->subDays(10)->toIso8601ZuluString(), file_get_contents("{$dir}/proposals.json")));
    }

    protected function tearDown(): void
    {
        @unlink($this->json);
        parent::tearDown();
    }

    private function bring(bool $force = true)
    {
        return $this->artisan('bonsai:proposals', array_filter([
            '--proposals' => $this->json,
            '--pdfs' => base_path('tests/Fixtures/bonsai/proposals'),
            '--force' => $force,
        ]));
    }

    public function test_a_dry_run_stores_nothing(): void
    {
        $projects = Project::count();

        $this->bring(force: false)->assertSuccessful();

        $this->assertSame(0, ProjectFile::count());
        $this->assertSame($projects, Project::count());
        $this->assertSame([], Storage::disk('private')->files('project-files'));
    }

    public function test_each_proposal_goes_onto_its_project(): void
    {
        $this->bring()->assertSuccessful();

        // From its invoices' Bonsai project.
        $ads = ProjectFile::firstWhere('bonsai_proposal_id', 7001);
        $this->assertSame('Digital Advertising', $ads->project->name);
        $this->assertSame('4200.00', $ads->bonsai['total']);
        $this->assertSame('accepted', $ads->bonsai['status']);
        $this->assertSame('Ads plan (Bonsai proposal).pdf', $ads->filename);
        $this->assertSame(file_get_contents(base_path('tests/Fixtures/bonsai/proposals/7001.pdf')), Storage::disk('private')->get($ads->path));

        // Never invoiced, long ago: a new archived project under the client
        // (matched despite "ACME Co." vs "Acme Co"); no total in its PDF.
        $logo = ProjectFile::firstWhere('bonsai_proposal_id', 7002);
        $this->assertSame('Logo', $logo->project->name);
        $this->assertSame('archived', $logo->project->status);
        $this->assertSame('Acme Co', $logo->project->company->name);
        $this->assertNull($logo->bonsai['total']);

        // Still out with someone who never became a client: Estimated, and
        // the client is made inactive.
        $site = ProjectFile::firstWhere('bonsai_proposal_id', 7003);
        $this->assertSame('estimated', $site->project->status);
        $this->assertSame('inactive', $site->project->company->status);
        $this->assertSame(1, Company::where('name', 'Birch Bakery')->count());
    }

    public function test_running_it_again_skips_what_is_there(): void
    {
        $this->bring()->assertSuccessful();
        $projects = Project::count();

        $this->bring()->assertSuccessful();

        $this->assertSame(3, ProjectFile::count());
        $this->assertSame($projects, Project::count());
        $this->assertCount(3, Storage::disk('private')->files('project-files'));
    }
}
