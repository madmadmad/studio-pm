<?php

namespace App\Services\BonsaiImport;

use App\Models\Project;
use App\Models\Proposal;
use App\Models\Service;
use App\Support\RichText;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

// Bonsai proposals still out with the client, made again as the app's own
// proposals on their projects (bonsai:proposal-drafts) -- so one the client
// accepts can be marked accepted here, budget and hours with it. Each is
// Sent, on Bonsai's date: its scope (the text before the fees), its line
// items and its estimate wording (as the disclaimer). Bonsai's closing
// "Madhouse" section is left out: the app adds the About section itself.
// Hourly lines take the studio's service by that name, so their hours
// count; flat ones take none. Running it again skips what's there.
class BonsaiProposalDrafts
{
    private ImportRecords $records;

    private ImportReport $report;

    /**
     * @param  list<array<string, mixed>>  $proposals  Bonsai's proposal list (its /api/v1/proposals rows)
     * @param  list<int>  $ids  the Bonsai proposals to make
     */
    public function run(array $proposals, array $ids, bool $commit = false): ImportReport
    {
        $this->report = new ImportReport;
        $byId = collect($proposals)->keyBy('id');
        $services = Service::where('unit', 'hourly')->get()->keyBy(fn (Service $s) => Str::lower($s->name));

        DB::beginTransaction();
        try {
            $this->records = new ImportRecords;
            foreach ($ids as $id) {
                $p = $byId->get($id);
                $p ? $this->make($p, $services) : $this->report->review('Not in the proposal list', (string) $id);
            }
            $commit ? DB::commit() : DB::rollBack();
        } catch (Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        return $this->report;
    }

    private function make(array $p, $services): void
    {
        $line = sprintf('%s · %s · %s (Bonsai %s)', $p['client_company_name'], $p['project_title'], $p['title'], $p['id']);
        $key = "proposal-draft:{$p['id']}";
        if ($this->records->has($key)) {
            $this->report->count('Already made (skipped)');

            return;
        }
        $project = $this->records->find("project:{$p['project_id']}", Project::class);
        if (! $project) {
            $this->report->review('No project here for it (not made)', $line);

            return;
        }

        $sections = collect($p['proposal_sections'])->sortBy('position')->values();
        $fees = $sections->firstWhere('kind', 'fees');
        $package = $fees['proposal_item_packages'][0] ?? null;
        if (! $package) {
            $this->report->review('No priced items in it (not made)', $line);

            return;
        }
        if (count($fees['proposal_item_packages']) > 1) {
            $this->report->review('Several options in Bonsai (only the first made)', $line);
        }
        $scope = $sections->first(fn ($s) => $s['kind'] === 'text' && $s['position'] < $fees['position']);

        $email = Str::lower(trim((string) ($p['client_email'] ?? '')));
        $contactId = $email !== '' ? $project->company->contacts()->whereRaw('lower(email) = ?', [$email])->value('id') : null;

        $proposal = Proposal::create([
            'company_id' => $project->company_id,
            'project_id' => $project->id,
            'contact_id' => $contactId,
            'title' => $p['title'],
            'body' => RichText::toSafeHtml($scope['body_html'] ?? null),
            'disclaimer' => RichText::toPlainText($package['body_html'] ?? null) ?: null,
            'status' => 'sent',
            'sent_at' => $p['sent_at'] ? Carbon::parse($p['sent_at']) : now(),
        ]);
        foreach (collect($package['proposal_items'])->sortBy('position') as $item) {
            $notes = trim((string) ($item['description'] ?? ''));
            $proposal->items()->create([
                'description' => Str::limit($item['name'], 250),
                'details' => $notes !== '' ? RichText::toSafeHtml(Str::markdown($notes, ['html_input' => 'strip', 'allow_unsafe_links' => false])) : null,
                'quantity' => (float) $item['amount'],
                'rate' => (float) $item['rate'],
                'service_id' => $item['unit_type'] === 'per_hour' ? $services->get(Str::lower(trim($item['name'])))?->id : null,
            ]);
        }
        $proposal->load('items');
        $proposal->update(['estimate_amount' => $proposal->items->isEmpty() ? null : $proposal->itemsTotal()]);
        $this->records->remember($key, $proposal);

        $this->report->count('Proposals made (sent)');
        if (abs($proposal->itemsTotal() - (float) $package['total_amount']) > 0.01) {
            $this->report->review('Total differs from Bonsai', "{$line}: here {$proposal->itemsTotal()}, Bonsai {$package['total_amount']}");
        }
        if (! $contactId) {
            $this->report->review('No contact with Bonsai\'s email (none set)', $line);
        }
    }
}
