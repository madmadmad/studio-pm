<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Project;
use App\Models\Tag;
use App\Services\BonsaiImport\BonsaiImport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

// bonsai:projects, after bonsai:import: Bonsai's project names, statuses and
// tags onto the app's projects (tests/Fixtures/bonsai/projects.json).
class BonsaiProjectsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['filesystems.private_disk' => 'private']);
        Storage::fake('private');
        Storage::fake('local');

        $dir = base_path('tests/Fixtures/bonsai');
        app(BonsaiImport::class)->run("{$dir}/expenses.csv", "{$dir}/invoices.csv", "{$dir}/items.jsonl", '2025-01-01', true);
    }

    private function bring(bool $force = true)
    {
        return $this->artisan('bonsai:projects', array_filter([
            '--projects' => base_path('tests/Fixtures/bonsai/projects.json'),
            '--force' => $force,
        ]));
    }

    private function project(string $name): Project
    {
        return Project::where('name', $name)->firstOrFail();
    }

    public function test_a_dry_run_changes_nothing(): void
    {
        $before = Project::orderBy('id')->get(['id', 'name', 'status'])->toArray();
        $tags = Tag::count();

        $this->bring(force: false)->assertSuccessful();

        $this->assertSame($before, Project::orderBy('id')->get(['id', 'name', 'status'])->toArray());
        $this->assertSame($tags, Tag::count());
        $this->assertSame(0, DB::table('project_tag')->count());
    }

    public function test_imported_projects_take_their_bonsai_name_status_and_tags(): void
    {
        $advertising = Project::where('name', 'Digital Advertising')->firstOrFail();

        $this->bring()->assertSuccessful();

        // Renamed and archived in Bonsai since the invoices were exported.
        $advertising->refresh();
        $this->assertSame('Acme Digital Advertising', $advertising->name);
        $this->assertSame('archived', $advertising->status);
        $this->assertSame(['Digital Marketing'], $advertising->tags->pluck('name')->all());

        // Several tags; Ongoing is active.
        $maintenance = $this->project('Acme Website Maintenance');
        $this->assertSame('active', $maintenance->status);
        $this->assertSame(['Website', 'Website Maintenance'], $maintenance->tags->pluck('name')->all());
    }

    public function test_projects_with_no_invoices_or_proposals_are_made_under_their_client(): void
    {
        $acme = Company::where('name', 'Acme Co')->firstOrFail();

        $this->bring()->assertSuccessful();

        // Hosting invoices have no project, so the Hosting project is new: active.
        $hosting = $this->project('Acme Hosting');
        $this->assertSame($acme->id, $hosting->company_id);
        $this->assertSame('active', $hosting->status);
        $this->assertSame(['Hosting'], $hosting->tags->pluck('name')->all());
        // Its invoices stay Hosting invoices, on no project.
        $this->assertSame(0, $hosting->invoices()->count());

        // Matched to Acme Co despite "ACME Co."; Proposal Sent is Estimated,
        // and its new tag is made with Bonsai's color.
        $brochure = $this->project('Brochure');
        $this->assertSame($acme->id, $brochure->company_id);
        $this->assertSame('estimated', $brochure->status);
        $this->assertSame('#123ABC', Tag::where('name', 'Packaging')->value('color'));

        // An unknown client is made, inactive, with the project archived.
        $old = $this->project('Old Campaign');
        $this->assertSame('archived', $old->status);
        $this->assertSame('inactive', $old->company->status);

        // Bonsai's sample client is left out.
        $this->assertFalse(Project::where('name', 'Test Project')->exists());
        $this->assertFalse(Company::where('name', 'Sample Client')->exists());
    }

    public function test_running_it_again_changes_nothing_and_keeps_edits_made_since(): void
    {
        $this->bring()->assertSuccessful();
        $this->project('Acme Website Maintenance')->update(['status' => 'inactive']);
        $count = Project::count();

        $this->bring()->assertSuccessful();

        $this->assertSame($count, Project::count());
        $this->assertSame('inactive', $this->project('Acme Website Maintenance')->status);
    }

    public function test_the_existing_tag_colors_are_kept(): void
    {
        Tag::where('name', 'Website')->update(['color' => '#000000']);

        $this->bring()->assertSuccessful();

        $this->assertSame('#000000', Tag::where('name', 'Website')->value('color'));
        $this->assertSame(1, Tag::where('name', 'Website')->count());
    }
}
