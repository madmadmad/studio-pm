<?php

namespace App\Console\Commands;

use App\Services\BonsaiImport\BonsaiProposals;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

// Bonsai's proposals, as their PDFs, onto their projects -- after
// bonsai:import, which makes the projects. A dry run unless --force; the
// full report is saved under bonsai-import/ like the import's.
class ImportBonsaiProposals extends Command
{
    protected $signature = 'bonsai:proposals
        {--proposals= : Bonsai\'s proposal list (JSON, from its /api/v1/proposals)}
        {--pdfs= : The folder of proposal PDFs, each named by its Bonsai proposal id (12345.pdf), with manifest.csv for the totals}
        {--disk= : Read the files from this storage disk (paths on it) and save the report there}
        {--force : Bring them in for real}';

    protected $description = 'Put Bonsai\'s proposals (PDFs) on their projects (a dry run unless --force)';

    public function handle(BonsaiProposals $import): int
    {
        $diskName = $this->option('disk') ?: null;
        $disk = $diskName ? Storage::disk($diskName) : null;
        $read = fn (string $path) => $disk ? ($disk->exists($path) ? $disk->get($path) : null) : (is_readable($path) ? file_get_contents($path) : null);

        $json = $this->option('proposals') ? $read($this->option('proposals')) : null;
        $proposals = $json ? json_decode($json, true) : null;
        if (! is_array($proposals)) {
            $this->error('--proposals needs a readable JSON file of Bonsai\'s proposals.');

            return self::FAILURE;
        }
        $dir = rtrim((string) $this->option('pdfs'), '/');
        if ($dir === '') {
            $this->error('--pdfs needs the folder of proposal PDFs.');

            return self::FAILURE;
        }

        $totals = [];
        if ($manifest = $read("{$dir}/manifest.csv")) {
            $rows = array_map(fn ($line) => str_getcsv($line, escape: ''), preg_split('/\R/', trim($manifest)));
            $header = array_shift($rows);
            foreach ($rows as $row) {
                $row = array_combine($header, array_pad($row, count($header), ''));
                $totals[$row['id']] = $row['total'] ?? '';
            }
        }
        $pdfs = [];
        foreach ($disk ? $disk->files($dir) : (glob("{$dir}/*.pdf") ?: []) as $path) {
            $id = pathinfo($path, PATHINFO_FILENAME);
            if (ctype_digit($id) && str_ends_with(strtolower($path), '.pdf')) {
                $pdfs[$id] = ['disk' => $diskName, 'path' => $path, 'total' => $totals[$id] ?? null];
            }
        }
        $this->line(count($proposals).' proposals, '.count($pdfs).' PDFs.');

        $commit = (bool) $this->option('force');
        $report = $import->run($proposals, $pdfs, $commit);

        $path = 'bonsai-import/proposals-'.now()->format('Y-m-d-His').($commit ? '' : '-dry-run').'.txt';
        $reportDisk = Storage::disk($diskName ?: 'local');
        $reportDisk->put($path, $report->render(full: true));

        $this->line($report->render(full: false));
        $this->info('Full report: '.($diskName ? "{$path} on the {$diskName} disk" : $reportDisk->path($path)));
        $this->info($commit ? 'Brought in.' : 'Dry run finished; nothing was saved. Run again with --force.');

        return self::SUCCESS;
    }
}
