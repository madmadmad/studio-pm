<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Project;
use App\Models\ProjectFile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

// A project's files (the Files tab) and its Bonsai proposals (PDFs, under
// the Proposals tab): on the private disk, only ever handed out through the
// app, to staff who can see the project.
class ProjectFileTest extends TestCase
{
    use RefreshDatabase;

    private function project(): Project
    {
        return Company::create(['name' => 'Alder & Finch Design'])->projects()->create(['name' => 'Brand refresh']);
    }

    private function bonsaiProposal(Project $project, string $status): ProjectFile
    {
        Storage::disk('local')->put("project-files/{$status}.pdf", '%PDF-1.4');

        return $project->files()->create([
            'disk' => 'local', 'path' => "project-files/{$status}.pdf", 'filename' => "{$status}.pdf", 'size' => 8,
            'bonsai_proposal_id' => crc32($status), 'bonsai' => ['title' => ucfirst($status), 'status' => $status, 'total' => '1200.00', 'created_at' => '2026-01-05T10:00:00Z'],
        ]);
    }

    public function test_someone_on_the_project_adds_a_file_and_it_shows_on_the_files_tab(): void
    {
        Storage::fake('local');
        $member = User::factory()->teamMember()->create();
        $project = $this->project();
        $project->users()->attach($member->id, ['assigned_at' => now()]);

        $response = $this->actingAs($member)->postJson("/api/projects/{$project->id}/files", ['file' => UploadedFile::fake()->create('brief.pdf', 300)]);

        $response->assertCreated()
            ->assertJsonPath('filename', 'brief.pdf')
            ->assertJsonPath('user.name', $member->name)
            ->assertJsonPath('url', route('project-files.show', $response->json('id')))
            ->assertJsonMissingPath('path');
        $file = ProjectFile::findOrFail($response->json('id'));
        Storage::disk('local')->assertExists($file->path);

        $this->actingAs($member, 'web')->get("/projects/{$project->id}")
            ->assertInertia(fn ($page) => $page->where('project.files.0.filename', 'brief.pdf'));
        $this->actingAs($member, 'web')->get("/project-files/{$file->id}")->assertOk();
    }

    public function test_someone_not_on_the_project_cant_add_or_download(): void
    {
        Storage::fake('local');
        $project = $this->project();
        $outsider = User::factory()->teamMember()->create();
        $file = $this->actingAs(User::factory()->create())->postJson("/api/projects/{$project->id}/files", ['file' => UploadedFile::fake()->create('brief.pdf', 10)])->json('id');

        $this->actingAs($outsider)->postJson("/api/projects/{$project->id}/files", ['file' => UploadedFile::fake()->create('x.pdf', 10)])->assertForbidden();
        $this->actingAs($outsider, 'web')->get("/project-files/{$file}")->assertForbidden();
        $this->actingAs($outsider)->deleteJson("/api/project-files/{$file}")->assertForbidden();
    }

    public function test_an_upload_can_be_removed_and_a_bonsai_proposal_cant(): void
    {
        Storage::fake('local');
        $admin = User::factory()->create();
        $project = $this->project();
        $id = $this->actingAs($admin)->postJson("/api/projects/{$project->id}/files", ['file' => UploadedFile::fake()->create('brief.pdf', 10)])->json('id');
        $path = ProjectFile::find($id)->path;
        $bonsai = $this->bonsaiProposal($project, 'accepted');

        $this->actingAs($admin)->deleteJson("/api/project-files/{$id}")->assertNoContent();
        Storage::disk('local')->assertMissing($path);
        $this->actingAs($admin)->deleteJson("/api/project-files/{$bonsai->id}")->assertForbidden();
    }

    public function test_bonsai_proposals_show_under_proposals_by_the_same_rule_as_the_apps_own(): void
    {
        Storage::fake('local');
        $project = $this->project();
        $accepted = $this->bonsaiProposal($project, 'accepted');
        $sent = $this->bonsaiProposal($project, 'sent');
        $member = User::factory()->teamMember()->create();
        $project->users()->attach($member->id, ['assigned_at' => now()]);

        $this->actingAs(User::factory()->create(), 'web')->get("/projects/{$project->id}")
            ->assertInertia(fn ($page) => $page->has('project.bonsai_proposals', 2)->has('project.files', 0));

        // Without the Proposals permission: the accepted one only.
        $this->actingAs($member, 'web')->get("/projects/{$project->id}")
            ->assertInertia(fn ($page) => $page->has('project.bonsai_proposals', 1)->where('project.bonsai_proposals.0.bonsai.status', 'accepted'));
        $this->actingAs($member, 'web')->get("/project-files/{$accepted->id}")->assertOk();
        $this->actingAs($member, 'web')->get("/project-files/{$sent->id}")->assertForbidden();
    }
}
