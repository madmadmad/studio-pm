<?php

namespace App\Services\BonsaiImport;

use App\Models\Company;
use App\Models\Contact;
use App\Models\Project;
use App\Models\ProjectFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

// Bonsai's proposals onto their projects, each kept as Bonsai's PDF
// (bonsai:proposals; run after bonsai:import). A proposal goes to the
// project the import made from the same Bonsai project; one whose project
// was never invoiced gets that project now under its client: Estimated
// while the proposal is still out, archived otherwise.
// Running it again skips what's already there. A dry run stores nothing.
class BonsaiProposals
{
    // How recently a proposal still awaiting an answer was sent for its new
    // project to be Estimated rather than archived.
    private const OPEN_DAYS = 90;

    private ImportRecords $records;

    private ImportReport $report;

    /** @var list<string> PDFs stored this run, removed again if it doesn't commit */
    private array $stored = [];

    /**
     * @param  list<array<string, mixed>>  $proposals  Bonsai's proposal list (its /api/v1/proposals rows)
     * @param  array<string, array{disk: ?string, path: string, total: ?string}>  $pdfs  by Bonsai proposal id; $disk null is a path on this machine
     */
    public function run(array $proposals, array $pdfs, bool $commit = false): ImportReport
    {
        $this->report = new ImportReport;
        $this->stored = [];

        DB::beginTransaction();
        try {
            $this->records = new ImportRecords;
            usort($proposals, fn ($a, $b) => strcmp($a['created_at'] ?? '', $b['created_at'] ?? ''));
            foreach ($proposals as $proposal) {
                $this->bring($proposal, $pdfs[(string) $proposal['id']] ?? null, $commit);
            }
            $commit ? DB::commit() : DB::rollBack();
        } catch (Throwable $e) {
            DB::rollBack();
            Storage::disk(config('filesystems.private_disk'))->delete($this->stored);
            throw $e;
        }

        return $this->report;
    }

    private function bring(array $p, ?array $pdf, bool $commit): void
    {
        $line = sprintf('%s %s · %s · %s (%s)', substr((string) $p['created_at'], 0, 10), $p['client_company_name'], $p['project_title'], $p['title'], $p['status']);
        $key = "proposal:{$p['id']}";
        if ($this->records->has($key) || ProjectFile::where('bonsai_proposal_id', $p['id'])->exists()) {
            $this->report->count('Proposals already brought in (skipped)');

            return;
        }
        if (! $pdf) {
            $this->report->review('No PDF saved for it (not brought in)', $line);

            return;
        }

        $project = $this->project($p, $line);
        $total = $pdf['total'] ?? null;
        if ($total === null || $total === '') {
            $this->report->review('No total found in its PDF (shown without one)', $line);
        }

        $disk = config('filesystems.private_disk');
        $path = 'project-files/'.Str::random(40).'.pdf';
        if ($commit) {
            if ($pdf['disk'] === $disk) {
                Storage::disk($disk)->copy($pdf['path'], $path);
            } else {
                $stream = $pdf['disk'] ? Storage::disk($pdf['disk'])->readStream($pdf['path']) : fopen($pdf['path'], 'r');
                Storage::disk($disk)->writeStream($path, $stream);
                is_resource($stream) && fclose($stream);
            }
            $this->stored[] = $path;
        }
        $size = $pdf['disk'] ? Storage::disk($pdf['disk'])->size($pdf['path']) : filesize($pdf['path']);

        $file = $project->files()->create([
            'disk' => $disk,
            'path' => $path,
            'filename' => Str::limit(trim(preg_replace('/[\\\\\/:*?"<>|]+/', ' ', "{$p['title']}")), 120, '').' (Bonsai proposal).pdf',
            'mime_type' => 'application/pdf',
            'size' => $size,
            'bonsai_proposal_id' => $p['id'],
            'bonsai' => [
                'title' => $p['title'],
                'status' => $p['status'],
                'total' => $total !== '' ? $total : null,
                'project_number' => $p['project_number'] ?? null,
                'created_at' => $p['created_at'],
                'sent_at' => $p['sent_at'] ?? null,
                'accepted_at' => $p['accepted_at'] ?? null,
                'rejected_at' => $p['rejected_at'] ?? null,
                'client_email' => $p['client_email'] ?? null,
            ],
        ]);
        $this->records->remember($key, $file);
        $this->report->count("Proposals, {$p['status']}");
    }

    // The project the import made from the same Bonsai project (from its
    // invoices), or one by that name under the client (from its expenses);
    // otherwise a new one, archived: a proposal that never went on to be
    // invoiced.
    private function project(array $p, string $line): Project
    {
        $key = "project:{$p['project_id']}";
        if ($project = $this->records->find($key, Project::class)) {
            $this->report->count('Matched to the project from its invoices');

            return $project;
        }

        $company = $this->company($p, $line);
        $name = trim((string) $p['project_title']) ?: trim((string) $p['title']);
        $project = $company->projects()->get()->first(fn (Project $project) => $this->norm($project->name) === $this->norm($name));
        if ($project) {
            $this->report->count('Matched to a project by name');
        } else {
            // Still out with the client (sent in the last 90 days): Estimated,
            // the status for a proposal awaiting an answer. Older: archived.
            $open = in_array($p['status'], ['sent', 'drafted'], true)
                && (string) ($p['sent_at'] ?? $p['created_at']) >= now()->subDays(self::OPEN_DAYS)->toIso8601ZuluString();
            $project = Project::create(['company_id' => $company->id, 'name' => $name, 'status' => $open ? 'estimated' : 'archived']);
            if ($open) {
                $this->report->count('Projects made for them (estimated: proposal still out)');
                $this->report->review('Proposal still out with the client (project made Estimated)', $line);
            } else {
                $this->report->count('Projects made for them (archived)');
            }
        }
        $this->records->remember($key, $project);

        return $project;
    }

    private function company(array $p, string $line): Company
    {
        $name = trim((string) $p['client_company_name']);
        $company = Company::all()->first(fn (Company $company) => $this->norm($company->name) === $this->norm($name));
        if (! $company && ($email = strtolower(trim((string) ($p['client_email'] ?? ''))))) {
            $company = Contact::whereRaw('lower(email) = ?', [$email])->first()?->company;
        }
        if (! $company) {
            // Someone we proposed to who never became a client.
            $company = Company::create(['name' => $name, 'status' => 'inactive']);
            $this->records->remember('company-name:'.$this->norm($name), $company);
            $this->report->count('Clients made for them');
            $this->report->review('Client only in a proposal (made now, inactive)', $line);
        }

        return $company;
    }

    private function norm(string $value): string
    {
        return preg_replace('/[^a-z0-9]/', '', strtolower($value));
    }
}
