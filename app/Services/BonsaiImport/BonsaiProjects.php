<?php

namespace App\Services\BonsaiImport;

use App\Models\Company;
use App\Models\Project;
use App\Models\Tag;
use Illuminate\Support\Facades\DB;
use Throwable;

// Bonsai's project list onto the app's projects (bonsai:projects; run after
// bonsai:import and bonsai:proposals): each project's name, status and tags
// as Bonsai has them now. A project the import made from the same Bonsai
// project is updated; one with no invoices or proposals is made now under
// its client. Bonsai's archived projects are archived here, its completed
// ones completed, and an active one's status comes from its board column
// (STATUS_BY_COLUMN). Tags are matched by name; one the app doesn't have yet
// is made with Bonsai's color.
// Running it again skips projects it has already done. A dry run saves
// nothing.
class BonsaiProjects
{
    // An active Bonsai project's board column → the app's status. A column
    // not listed (or none) leaves the status the import gave it.
    public const STATUS_BY_COLUMN = [
        'New Lead' => 'estimated',
        'Proposal Sent' => 'estimated',
        'Proposal Accepted' => 'active',
        'In Progress' => 'active',
        'In Review' => 'active',
        // Work with no end: website maintenance, retainers.
        'Ongoing' => 'ongoing',
        'Finished' => 'completed',
    ];

    // Bonsai's built-in example client, not a real one.
    private const SAMPLE_CLIENT = 'Sample Client';

    private ImportRecords $records;

    private ImportReport $report;

    /** @var array<string, Tag> lowercase name => tag */
    private array $tags = [];

    /** @param list<array<string, mixed>> $projects Bonsai's project list (its /api/v1/projects rows, archived ones included) */
    public function run(array $projects, bool $commit = false): ImportReport
    {
        $this->report = new ImportReport;

        DB::beginTransaction();
        try {
            $this->records = new ImportRecords;
            $this->tags = Tag::all()->keyBy(fn (Tag $tag) => mb_strtolower($tag->name))->all();
            foreach ($projects as $row) {
                $this->bring($row['project'] ?? $row);
            }
            $commit ? DB::commit() : DB::rollBack();
        } catch (Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        return $this->report;
    }

    private function bring(array $p): void
    {
        $column = $p['board_card_group']['name'] ?? null;
        $line = sprintf('%s · %s (%s%s)', $p['client_or_company_name'], $p['title'], $p['status'], $column ? ", {$column}" : '');
        $done = "project-details:{$p['id']}";
        if ($this->records->has($done)) {
            $this->report->count('Projects already done (skipped)');

            return;
        }
        if (trim((string) $p['client_or_company_name']) === self::SAMPLE_CLIENT) {
            $this->report->skip('Bonsai\'s sample client', $line);

            return;
        }
        // Costs billed on to Madhouse Films, and hosting: invoice
        // categories here, not projects.
        if (preg_match(BonsaiRules::SHARED_COSTS, (string) $p['title'])) {
            $this->report->skip('Shared Costs (an invoice category here, not a project)', $line);

            return;
        }
        if ($column === 'Hosting' || str_starts_with((string) $p['title'], 'Hosting')) {
            $this->report->skip('Hosting (an invoice category here, not a project)', $line);

            return;
        }

        $name = trim((string) $p['title']);
        $status = $this->status($p, $column);
        $project = $this->records->find("project:{$p['id']}", Project::class);
        if ($project) {
            if ($project->name !== $name) {
                $this->report->count('Projects renamed to their Bonsai name');
            }
            if ($status && $status !== 'active' && $project->invoices()->where('status', 'sent')->exists()) {
                $this->report->review("Open invoice, but {$status} in Bonsai", $line);
            }
            $project->update(array_filter(['name' => $name, 'status' => $status]));
            $this->report->count('Projects updated');
        } else {
            $company = $this->company($p, $line);
            $project = $company->projects()->create(['name' => $name, 'status' => $status ?? 'completed']);
            $this->records->remember("project:{$p['id']}", $project);
            $this->report->count('Projects made (no invoices or proposals)');
        }
        $this->report->count('Projects, '.($status ?? $project->status));

        $project->tags()->sync(collect($p['company_tags'] ?? [])->map(fn (array $tag) => $this->tag($tag)->id)->unique()->all());
        $this->records->remember($done, $project);
    }

    // The app's status for it: archived and completed as Bonsai has them;
    // an active one's from its board column (null: leave it be).
    private function status(array $p, ?string $column): ?string
    {
        return match ($p['status']) {
            'archived' => 'archived',
            'completed' => 'completed',
            default => self::STATUS_BY_COLUMN[$column] ?? null,
        };
    }

    // The app's tag by that name, made with Bonsai's color if there isn't one.
    private function tag(array $bonsai): Tag
    {
        $name = trim((string) $bonsai['name']);

        return $this->tags[mb_strtolower($name)] ??= tap(Tag::create([
            'name' => $name,
            'color' => preg_match(Tag::COLOR_PATTERN, (string) ($bonsai['color'] ?? '')) ? strtoupper($bonsai['color']) : Tag::DEFAULT_COLORS[0],
        ]), fn () => $this->report->count('Tags made'));
    }

    // Its client by name; one the app doesn't have yet is made, inactive (a
    // project with no invoices or proposals for anyone we know).
    private function company(array $p, string $line): Company
    {
        $name = trim((string) $p['client_or_company_name']);
        $company = Company::all()->first(fn (Company $company) => $this->norm($company->name) === $this->norm($name));
        if (! $company) {
            $company = Company::create(['name' => $name, 'status' => 'inactive']);
            $this->records->remember('company-name:'.$this->norm($name), $company);
            $this->report->count('Clients made for them');
            $this->report->review('Client only in a project (made now, inactive)', $line);
        }

        return $company;
    }

    private function norm(string $value): string
    {
        return preg_replace('/[^a-z0-9]/', '', strtolower($value));
    }
}
