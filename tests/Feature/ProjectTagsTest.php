<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Tag;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProjectTagsTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_studios_bonsai_tags_are_there_to_start(): void
    {
        $this->assertSame(10, Tag::count());
        $this->assertSame('#1F4A9E', Tag::where('name', 'Website')->value('color'));
    }

    public function test_settings_adds_renames_recolors_and_removes_tags(): void
    {
        $admin = User::factory()->create();

        $tag = $this->actingAs($admin)->postJson('/api/tags', ['name' => ' Packaging '])->assertCreated()->json();
        $this->assertSame('Packaging', $tag['name']);
        $this->assertMatchesRegularExpression(Tag::COLOR_PATTERN, $tag['color']);

        $this->actingAs($admin)->postJson('/api/tags', ['name' => 'Packaging'])->assertUnprocessable();

        $this->actingAs($admin)->patchJson("/api/tags/{$tag['id']}", ['name' => 'Package design', 'color' => '#aa3300'])
            ->assertOk()
            ->assertJsonPath('name', 'Package design')
            ->assertJsonPath('color', '#AA3300');

        $this->actingAs($admin)->patchJson("/api/tags/{$tag['id']}", ['color' => 'red'])->assertUnprocessable();

        $this->actingAs($admin)->deleteJson("/api/tags/{$tag['id']}")->assertNoContent();
        $this->assertNull(Tag::find($tag['id']));
    }

    public function test_only_settings_manages_the_list_but_everyone_sees_it(): void
    {
        $member = User::factory()->teamMember()->create();

        $this->actingAs($member)->getJson('/api/tags')->assertOk()->assertJsonCount(10);
        $this->actingAs($member)->postJson('/api/tags', ['name' => 'Packaging'])->assertForbidden();
        $this->actingAs($member)->deleteJson('/api/tags/'.Tag::first()->id)->assertForbidden();
    }

    public function test_a_project_takes_several_tags_and_saving_the_set_replaces_them(): void
    {
        $project = Company::create(['name' => 'Alder & Finch Design'])->projects()->create(['name' => 'Rebrand']);
        $admin = User::factory()->create();
        [$brand, $website, $hosting] = [Tag::where('name', 'Brand')->first(), Tag::where('name', 'Website')->first(), Tag::where('name', 'Hosting')->first()];

        $this->actingAs($admin)->patchJson("/api/projects/{$project->id}", ['tag_ids' => [$website->id, $brand->id]])
            ->assertOk()
            ->assertJsonPath('tags.0.name', 'Brand')
            ->assertJsonPath('tags.1.name', 'Website');

        // Other edits leave the tags alone.
        $this->actingAs($admin)->patchJson("/api/projects/{$project->id}", ['name' => 'Rebrand 2027'])->assertOk();
        $this->assertSame(['Brand', 'Website'], $project->tags()->pluck('name')->all());

        $this->actingAs($admin)->patchJson("/api/projects/{$project->id}", ['tag_ids' => [$hosting->id]])->assertOk();
        $this->assertSame(['Hosting'], $project->tags()->pluck('name')->all());

        $this->actingAs($admin)->patchJson("/api/projects/{$project->id}", ['tag_ids' => [999999]])->assertUnprocessable();

        // Removing a tag takes it off its projects.
        $hosting->delete();
        $this->assertSame([], $project->tags()->pluck('name')->all());
    }

    public function test_a_team_member_cant_tag_a_project(): void
    {
        $project = Company::create(['name' => 'Alder & Finch Design'])->projects()->create(['name' => 'Rebrand']);
        $member = User::factory()->teamMember()->create();
        $project->users()->attach($member->id, ['assigned_at' => now()]);

        $this->actingAs($member)->patchJson("/api/projects/{$project->id}", ['tag_ids' => [Tag::first()->id]])->assertForbidden();
    }

    public function test_the_projects_list_and_project_page_carry_the_tags(): void
    {
        $project = Company::create(['name' => 'Alder & Finch Design'])->projects()->create(['name' => 'Rebrand', 'status' => 'active']);
        $project->tags()->attach(Tag::where('name', 'Brand')->value('id'));
        $admin = User::factory()->create();

        $this->actingAs($admin)->get('/projects')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('tags', 10)
                ->where('projects.0.tags.0.name', 'Brand'));

        $this->actingAs($admin)->get("/projects/{$project->id}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('project.tags.0.name', 'Brand')
                ->has('tags', 10));

        $this->actingAs($admin)->get('/settings')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('tags.0.name', 'Brand')->where('tags.0.projects_count', 1));
    }
}
