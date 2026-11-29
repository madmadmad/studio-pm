<?php

namespace App\Console\Commands;

use App\Exceptions\LedgerException;
use App\Models\Account;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\InvoiceCategory;
use App\Models\Transaction;
use App\Services\Posting\PaymentPoster;
use App\Services\Posting\RefundPoster;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

// Moves a client's invoices on the named projects into an invoice
// category, books included: each line (late fees aside) to the category's
// account, and the payments reposted. Into a cost-recovery category
// (Shared Costs, an expense account), their income records go too -- they
// were never income. A dry run unless --force.
class RecategorizeInvoices extends Command
{
    protected $signature = 'invoices:recategorize
        {category : The invoice category to move them into, e.g. "Shared Costs"}
        {--company= : The client, by name}
        {--project=* : Their projects, by name (one --project for each)}
        {--force : Move them for real}';

    protected $description = 'Move a client\'s invoices on some projects into an invoice category, reposting their payments (a dry run unless --force)';

    public function handle(PaymentPoster $payments, RefundPoster $refunds): int
    {
        $category = InvoiceCategory::where('name', $this->argument('category'))->with('revenueAccount')->first();
        $company = Company::where('name', $this->option('company'))->first();
        if (! $category || ! $category->revenueAccount) {
            $this->error('No such invoice category, or it has no account.');

            return self::FAILURE;
        }
        if (! $company || ! $this->option('project')) {
            $this->error('--company needs a client by name, and at least one --project.');

            return self::FAILURE;
        }

        $invoices = Invoice::where('company_id', $company->id)
            ->whereHas('project', fn ($q) => $q->whereIn('name', $this->option('project')))
            ->with('items', 'payments', 'refunds', 'project:id,name')
            ->orderBy('issued_on')->get();
        $account = $category->revenueAccount;
        $recovers = $account->type === Account::EXPENSE;
        $lateFee = Account::forKey('late_fee_income')->id;
        $commit = (bool) $this->option('force');

        $this->line(($commit ? 'Moving ' : 'Dry run: would move ').$invoices->count()." invoices to {$category->name} ({$account->code} {$account->name}).");
        $problems = 0;

        DB::beginTransaction();
        try {
            foreach ($invoices as $invoice) {
                $invoice->update(['category_id' => $category->id]);
                $invoice->items()->where(fn ($q) => $q->whereNull('revenue_account_id')->orWhere('revenue_account_id', '!=', $lateFee))
                    ->update(['revenue_account_id' => $account->id]);
                $gone = $recovers ? Transaction::where('type', 'income')->where('invoice_id', $invoice->id)->delete() : 0;

                foreach ([[$payments, $invoice->payments], [$refunds, $invoice->refunds]] as [$poster, $records]) {
                    foreach ($records as $record) {
                        try {
                            $poster->sync($record->fresh());
                        } catch (LedgerException $e) {
                            $problems++;
                            $this->warn("  #{$invoice->invoice_number}: couldn't repost ".class_basename($record)." #{$record->id}: {$e->getMessage()}");
                        }
                    }
                }

                $this->line(sprintf('  #%s %s %s $%s %s · %d payment(s) reposted%s',
                    $invoice->invoice_number, $invoice->issued_on?->toDateString(), $invoice->project?->name,
                    number_format($invoice->total(), 2), $invoice->status, $invoice->payments->count(),
                    $gone ? " · {$gone} income record(s) removed" : ''));
            }
            $commit && $problems === 0 ? DB::commit() : DB::rollBack();
        } catch (Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        if ($problems > 0) {
            $this->error("{$problems} payment(s) couldn't be reposted, so nothing was changed.");

            return self::FAILURE;
        }
        $this->info($commit ? 'Moved.' : 'Dry run finished; nothing was changed. Run again with --force.');

        return self::SUCCESS;
    }
}
