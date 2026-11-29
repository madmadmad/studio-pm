<?php

namespace App\Console\Commands;

use App\Services\BonsaiImport\BonsaiProposalDrafts;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

// Bonsai proposals still out with the client, made again as the app's own
// (BonsaiProposalDrafts) -- after bonsai:import, which makes the projects.
// A dry run unless --force.
class ImportBonsaiProposalDrafts extends Command
{
    protected $signature = 'bonsai:proposal-drafts
        {--proposals= : Bonsai\'s proposal list (JSON, from its /api/v1/proposals)}
        {--id=* : The Bonsai proposal ids to make (one --id for each)}
        {--disk= : Read the file from this storage disk (a path on it)}
        {--accept : Projects already underway: make them Accepted, adding each estimate to its project\'s budget (no notification)}
        {--without-scope : Only the line items: no scope of work or disclaimer}
        {--force : Make them for real}';

    protected $description = 'Make Bonsai proposals still out with the client again as the app\'s own (a dry run unless --force)';

    public function handle(BonsaiProposalDrafts $drafts): int
    {
        $path = (string) $this->option('proposals');
        $disk = $this->option('disk') ? Storage::disk($this->option('disk')) : null;
        $json = $path === '' ? null : ($disk ? ($disk->exists($path) ? $disk->get($path) : null) : (is_readable($path) ? file_get_contents($path) : null));
        $proposals = $json ? json_decode($json, true) : null;
        if (! is_array($proposals) || ! $this->option('id')) {
            $this->error('--proposals needs a readable JSON file of Bonsai\'s proposals, and at least one --id.');

            return self::FAILURE;
        }

        $commit = (bool) $this->option('force');
        $report = $drafts->run($proposals, array_map('intval', $this->option('id')), $commit, (bool) $this->option('accept'), ! $this->option('without-scope'));

        $this->line($report->render(full: true));
        $this->info($commit ? 'Made.' : 'Dry run finished; nothing was saved. Run again with --force.');

        return self::SUCCESS;
    }
}
