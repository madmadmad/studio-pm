<?php

namespace App\Http\Controllers;

use App\Models\Company;
use App\Models\Project;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ProjectController extends Controller
{
    public function __construct()
    {
        $this->authorizeResource(Project::class, 'project');
    }

    public function index(Request $request, Company $company)
    {
        return $company->projects()->with('tasks')->visibleTo($request->user())->get();
    }

    public function store(Request $request, Company $company)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'contact_id' => ['nullable', Rule::exists('contacts', 'id')->where('company_id', $company->id)],
        ]);

        $project = $company->projects()->create($data);
        $project->addDefaultTeam();

        return $project;
    }

    public function show(Project $project)
    {
        return $project->load('tasks', 'notes', 'messages', 'invoices', 'transactions', 'company', 'contact', 'activeUsers');
    }

    public function update(Request $request, Project $project)
    {
        // Its details and status take Manage projects, not just being on it.
        $this->authorize('manage', $project);

        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'po_number' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'status' => ['sometimes', 'in:estimated,active,ongoing,inactive,completed,archived'],
            'contact_id' => ['nullable', Rule::exists('contacts', 'id')->where('company_id', $project->company_id)],
            'team_names' => ['sometimes', 'array'],
            'team_names.*' => ['string', 'max:255'],
            // Its tags, the whole set (any left out come off).
            'tag_ids' => ['sometimes', 'array'],
            'tag_ids.*' => ['integer', 'exists:tags,id'],
        ]);

        $project->update(collect($data)->except('tag_ids')->all());
        if (array_key_exists('tag_ids', $data)) {
            $project->tags()->sync($data['tag_ids']);
        }

        return $project->load('tags');
    }

    public function destroy(Project $project)
    {
        $project->delete();

        return response()->noContent();
    }
}
