<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProjectDefaultTeamTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_new_project_starts_with_everyone_set_to_join_new_projects(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_SUPER_ADMIN]);
        $designer = User::factory()->create(['role' => User::ROLE_TEAM_MEMBER]);
        $partTime = User::factory()->create(['role' => User::ROLE_TEAM_MEMBER, 'joins_new_projects' => false]);
        $gone = User::factory()->create(['role' => User::ROLE_TEAM_MEMBER]);
        $gone->forceFill(['deactivated_at' => now()])->save();
        $cpa = User::factory()->create(['role' => User::ROLE_ACCOUNTANT]);
        $company = Company::create(['name' => 'Alder & Finch Design']);

        $this->actingAs($admin)->postJson("/api/companies/{$company->id}/projects", ['name' => 'Brand refresh'])
            ->assertCreated();

        $team = Project::where('name', 'Brand refresh')->first()->activeUsers()->pluck('users.id')->sort()->values()->all();
        $this->assertSame([$admin->id, $designer->id], $team);
    }

    public function test_existing_projects_are_left_alone(): void
    {
        $company = Company::create(['name' => 'Alder & Finch Design']);
        $existing = $company->projects()->create(['name' => 'Old site']);
        User::factory()->create(['role' => User::ROLE_TEAM_MEMBER]);

        $this->assertSame(0, $existing->activeUsers()->count());
    }

    public function test_the_team_page_switch_saves(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_SUPER_ADMIN]);
        $designer = User::factory()->create(['role' => User::ROLE_TEAM_MEMBER]);

        $this->actingAs($admin)->patchJson("/api/users/{$designer->id}", ['joins_new_projects' => false])
            ->assertOk()
            ->assertJsonPath('joins_new_projects', false);

        $this->assertFalse($designer->fresh()->joins_new_projects);
    }
}
