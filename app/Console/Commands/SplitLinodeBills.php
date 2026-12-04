<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Services\LinodeBillSplit;
use Illuminate\Console\Command;

// Splits the year's Linode hosting charges by their own invoices
// (LinodeBillSplit), and puts Laravel Cloud -- studio-pm's own hosting --
// all to Not billed. Runs daily; bills already split are left alone
// unless --force (which redoes ones split another way, like the old
// fixed weights of hosting:split).
class SplitLinodeBills extends Command
{
    protected $signature = 'hosting:split-linode {--year= : The charges\' year (this year by default)} {--force : Re-split bills that already have a split} {--dry-run : Show the splits, change nothing}';

    protected $description = 'Split Linode hosting charges across clients by their invoice lines.';

    public function handle(LinodeBillSplit $splitter): int
    {
        if (! config('services.linode.tokens')) {
            $this->warn('No Linode API token: nothing to do.');

            return self::SUCCESS;
        }
        $hosting = ExpenseCategory::where('name', 'Hosting')->value('id');
        $year = (int) ($this->option('year') ?: now()->year);
        $names = Company::pluck('name', 'id');

        $bills = Expense::where('category_id', $hosting)->whereYear('date', $year)
            ->where(fn ($q) => $q->where('name', 'like', 'LINODE%')->orWhere('name', 'like', 'LARAVEL CLOUD%'))
            ->withCount('splits')->orderBy('date')->get();

        foreach ($bills as $bill) {
            $line = "{$bill->date->toDateString()} {$bill->name} \${$bill->amount}";
            if ($bill->splits_count > 0 && ! $this->option('force')) {
                continue;
            }
            if (str_starts_with($bill->name, 'LARAVEL CLOUD')) {
                $plan = ['status' => 'split', 'shares' => ['' => (int) round((float) $bill->amount * 100)]];
            } else {
                $plan = $splitter->plan($bill);
            }

            if ($plan['status'] === 'no_invoice') {
                $this->warn("{$line}: no Linode invoice of that total in the week before -- left alone");

                continue;
            }
            if ($plan['status'] === 'unassigned') {
                $this->warn("{$line}: waiting -- say who these servers are for (Bookkeeping > Hosting > Servers): ".implode(', ', $plan['unassigned']));

                continue;
            }
            $invoice = isset($plan['invoice']) ? " (Linode #{$plan['invoice']['id']}, {$plan['account']})" : '';
            $this->info("{$line}{$invoice}");
            arsort($plan['shares']);
            foreach ($plan['shares'] as $company => $cents) {
                $this->line(sprintf('    %-52s %10s', $company === '' ? 'Not billed' : $names[$company], number_format($cents / 100, 2)));
            }
            if (! $this->option('dry-run')) {
                $splitter->save($bill, $plan['shares']);
            }
        }

        if ($this->option('dry-run')) {
            $this->info('Dry run: nothing changed.');
        }

        return self::SUCCESS;
    }
}
