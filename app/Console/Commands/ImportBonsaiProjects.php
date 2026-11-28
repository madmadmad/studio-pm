<?php

namespace App\Console\Commands;

use App\Services\BonsaiImport\BonsaiProjects;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

// Bonsai's projects -- names, statuses (archived ones too) and tags -- onto
// the app's, after bonsai:import and bonsai:proposals. A dry run unless
// --force; the full report is saved under bonsai-import/ like the import's.
class ImportBonsaiProjects extends Command
{
    protected $signature = 'bonsai:projects
        {--projects= : Bonsai\'s project list, archived ones included (JSON, from its /api/v1/projects)}
        {--disk= : Read the file from this storage disk (a path on it) and save the report there}
        {--force : Update them for real}';

    protected $description = 'Bring over Bonsai\'s project names, statuses and tags (a dry run unless --force)';

    public function handle(BonsaiProjects $import): int
    {
        $diskName = $this->option('disk') ?: null;
        $disk = $diskName ? Storage::disk($diskName) : null;
        $path = (string) $this->option('projects');
        $json = $path === '' ? null : ($disk ? ($disk->exists($path) ? $disk->get($path) : null) : (is_readable($path) ? file_get_contents($path) : null));
        $projects = $json ? json_decode($json, true) : null;
        if (! is_array($projects)) {
            $this->error('--projects needs a readable JSON file of Bonsai\'s projects.');

            return self::FAILURE;
        }
        $this->line(count($projects).' projects.');

        $commit = (bool) $this->option('force');
        $report = $import->run($projects, $commit);

        $reportPath = 'bonsai-import/projects-'.now()->format('Y-m-d-His').($commit ? '' : '-dry-run').'.txt';
        $reportDisk = Storage::disk($diskName ?: 'local');
        $reportDisk->put($reportPath, $report->render(full: true));

        $this->line($report->render(full: false));
        $this->info('Full report: '.($diskName ? "{$reportPath} on the {$diskName} disk" : $reportDisk->path($reportPath)));
        $this->info($commit ? 'Updated.' : 'Dry run finished; nothing was saved. Run again with --force.');

        return self::SUCCESS;
    }
}
