<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Company;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\Payment;
use App\Models\Transaction;
use App\Services\BonsaiImport\BonsaiImport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

// bonsai:import against a small sample of Bonsai's exports
// (tests/Fixtures/bonsai), one row for each rule in BonsaiRules.
class BonsaiImportTest extends TestCase
{
    use RefreshDatabase;

    private function import(bool $commit = true)
    {
        $dir = base_path('tests/Fixtures/bonsai');

        return app(BonsaiImport::class)->run("{$dir}/expenses.csv", "{$dir}/invoices.csv", "{$dir}/items.jsonl", '2025-01-01', $commit);
    }

    private function balance(string $key): int
    {
        return Account::forKey($key)->netDebitCents();
    }

    public function test_a_dry_run_reports_and_saves_nothing(): void
    {
        $report = $this->import(commit: false);

        $this->assertSame(1, $report->counts['Clients']);
        $this->assertSame(0, Company::count());
        $this->assertSame(0, Expense::count());
        $this->assertSame(0, JournalEntry::count());
        $this->assertDatabaseCount('import_records', 0);
    }

    public function test_expenses_follow_the_rules(): void
    {
        $report = $this->import();

        $this->assertSame(7, $report->counts['Expenses']);
        $this->assertCount(1, $report->skipped['Masked bank-feed copy of a Google Ads charge']);
        $this->assertCount(1, $report->skipped['Receipt-less copy of a charge with a receipt (bank feed)']);
        $this->assertCount(1, $report->skipped['Bonsai payment fee (posted with its payment)']);
        $this->assertCount(1, $report->skipped['Before 2025-01-01']);
        $this->assertCount(1, $report->skipped['Second copy of the ICHRA premium of 2025-02-21 (the bank paid it once)']);
        $this->assertNull(Expense::firstWhere('name', 'HNB-ECHO SPECIAL ACH'));
        $this->assertArrayNotHasKey('Wages to split out officer compensation', $report->review, 'all gross pay stays in Wages (CPA)');

        $this->assertSame('capital_one_card', Expense::firstWhere('name', 'Spectrum')->paidFrom->system_key);
        $this->assertSame('checking', Expense::firstWhere('name', 'Columbia Gas')->paidFrom->system_key);
        $this->assertSame('payroll_clearing', Expense::firstWhere('name', 'Data Service Payroll')->paidFrom->system_key);
        $this->assertSame('Hosting', Expense::firstWhere('name', 'SQSP* WEBSIT#233029694')->category->name, 'Squarespace is hosting, though Bonsai tagged it a meal');
        $printing = Expense::firstWhere('name', 'GOTPRINT.COM');
        $this->assertSame('Printing', $printing->category->name);
        $this->assertSame('25.00', $printing->markup_percent);
        $this->assertStringContainsString('Bonsai receipt: https://app.hellobonsai.com/expenses/4/receipt', $printing->notes);
    }

    public function test_sales_tax_payments_and_draws_are_journal_entries_not_expenses(): void
    {
        $this->import();

        $this->assertNull(Expense::firstWhere('name', 'Ohio Sales Tax Liability'));
        $this->assertNull(Expense::firstWhere('name', 'Draw'));
        $this->assertSame(775, $this->balance('sales_tax_payable'));
        $this->assertSame(100000, $this->balance('shareholder_distributions'));
    }

    public function test_what_was_paid_from_a_personal_account_is_shareholder_capital(): void
    {
        $report = $this->import();

        $this->assertSame(1, $report->counts['Paid from a personal account (to Shareholder Capital)']);
        $this->assertNull(Expense::firstWhere('name', 'HNB-ECHO SPECIAL ACH'));
        $this->assertSame(-450000, $this->balance('shareholder_capital'));
        $this->assertSame(450000, Account::where('name', 'Health & Life Insurance')->sole()->netDebitCents());
    }

    public function test_invoices_come_in_with_their_lines_payments_and_attached_expenses(): void
    {
        $report = $this->import();

        $this->assertSame(2, $report->counts['Invoices, paid']);
        $this->assertSame(1, $report->counts['Invoices, open']);
        $this->assertCount(1, $report->skipped['Invoice scheduled in Bonsai']);

        // The unpaid one is still Bonsai's to collect (no reminders from here).
        $this->assertTrue(Invoice::where('status', 'sent')->sole()->collecting_in_bonsai);
        $this->assertSame(0, Invoice::where('status', 'paid')->where('collecting_in_bonsai', true)->count());
        // Every one is marked as from Bonsai, for good (no reminders).
        $this->assertSame(0, Invoice::where('from_bonsai', false)->count());

        $invoice = Invoice::where('invoice_number', 1001)->first();
        $this->assertSame('paid', $invoice->status);
        $this->assertSame(1010.0, $invoice->total());
        $this->assertSame(['Project Management', 'Google ADS111111111', 'GOTPRINT.COM'], $invoice->items->pluck('description')->all());
        $this->assertSame("Client calls\n2 hours at \$130.00/hour", $invoice->items[0]->details);
        $this->assertSame('billed_and_paid', Expense::firstWhere('name', 'Google ADS111111111')->billing_status);
        $this->assertSame($invoice->items[1]->id, Expense::firstWhere('name', 'Google ADS111111111')->invoice_item_id, 'the first row of the export is matched too');
        $this->assertSame($invoice->items[2]->id, Expense::firstWhere('name', 'GOTPRINT.COM')->invoice_item_id, 'rebuilt from the expense Bonsai attached');
        $this->assertEqualsWithDelta(10.0, (float) Payment::where('invoice_id', $invoice->id)->sole()->late_fee, 0.001);

        $income = Transaction::where('invoice_id', $invoice->id)->sole();
        $this->assertSame(Transaction::CLIENT_INVOICE, $income->category);
        $this->assertEqualsWithDelta(1010.0, (float) $income->amount, 0.001, 'what the income charts read');
        $this->assertSame(Payment::count(), Transaction::count());
    }

    public function test_a_future_invoice_bonsai_shows_as_sent_is_left_out(): void
    {
        // #1004, a 2027 hosting renewal, un-marked paid in Bonsai: outstanding.
        $dir = base_path('tests/Fixtures/bonsai');
        $csv = tempnam(sys_get_temp_dir(), 'invoices-');
        $items = tempnam(sys_get_temp_dir(), 'items-');
        file_put_contents($csv, str_replace('scheduled,100.0', 'outstanding,100.0', file_get_contents("{$dir}/invoices.csv")));
        file_put_contents($items, str_replace('"status": "scheduled"', '"status": "outstanding"', file_get_contents("{$dir}/items.jsonl")));

        try {
            $report = app(BonsaiImport::class)->run("{$dir}/expenses.csv", $csv, $items, '2025-01-01', true);
        } finally {
            @unlink($csv);
            @unlink($items);
        }

        $this->assertCount(1, $report->skipped['Issued in the future (not billed yet)']);
        $this->assertArrayNotHasKey('Invoice scheduled in Bonsai', $report->skipped);
        $this->assertFalse(Invoice::where('issued_on', '2027-03-09')->exists());
    }

    // The exports again, as Bonsai has them some days later.
    private function later(callable $invoices, callable $expenses): array
    {
        $dir = base_path('tests/Fixtures/bonsai');
        $csv = tempnam(sys_get_temp_dir(), 'invoices-');
        $exp = tempnam(sys_get_temp_dir(), 'expenses-');
        file_put_contents($csv, $invoices(file_get_contents("{$dir}/invoices.csv")));
        file_put_contents($exp, $expenses(file_get_contents("{$dir}/expenses.csv")));

        return [$exp, $csv, "{$dir}/items.jsonl"];
    }

    public function test_catching_up_records_payments_and_lists_edits_without_copying_them(): void
    {
        $this->import();
        $open = Invoice::where('status', 'sent')->sole();
        $expenses = Expense::count();

        // Since: the open invoice paid by card in Bonsai ($1.50 surcharge,
        // $1.75 fee); Spectrum's note edited; Columbia Gas deleted; a new
        // expense entered.
        [$exp, $csv, $items] = $this->later(
            fn ($c) => str_replace(
                'outstanding,50.0,50.0,0.0,0.0,0.0,0.0,1.5,true,"",USD,2026-09-30,2026-10-30,""',
                'paid,50.0,0,0.0,0.0,51.5,49.75,1.5,true,credit_card,USD,2026-09-30,2026-10-30,2026-12-02 15:00:00 UTC',
                $c,
            ),
            fn ($c) => str_replace(
                // The project renamed: the same expenses, nothing to do.
                ['Digital Advertising', '2025-03-05,Spectrum,USD,120.0,0,120.0,0.0,"","","","","",Internet', "2025-03-06,Columbia Gas,USD,80.0,0,80.0,0.0,\"\",\"\",\"\",\"\",\"\",Utilities,https://app.hellobonsai.com/expenses/3/receipt,false\n"],
                ['Acme Digital Advertising', '2025-03-05,Spectrum,USD,120.0,0,120.0,0.0,"","","","","Office line",Internet', ''],
                $c,
            )."2026-12-01,Staples,USD,42.0,0,42.0,0.0,\"\",\"\",\"\",\"\",\"\",Office Supplies,\"\",false\n",
        );

        try {
            $report = app(BonsaiImport::class)->withCatchUp()->run($exp, $csv, $items, '2025-01-01', true);
            // Running it again finds nothing more to do.
            $again = app(BonsaiImport::class)->withCatchUp()->run($exp, $csv, $items, '2025-01-01', true);
        } finally {
            @unlink($exp);
            @unlink($csv);
        }

        $open->refresh();
        $this->assertSame('paid', $open->status);
        $this->assertFalse($open->collecting_in_bonsai);
        $this->assertSame(1, $open->payments()->count());
        $this->assertSame('card', $open->payments()->value('method'));
        $this->assertSame(1, $report->counts['Paid in Bonsai since the last import']);

        // Only Staples is new: the edited Spectrum isn't copied, and Columbia
        // Gas stays until someone deletes it here.
        $this->assertSame($expenses + 1, Expense::count());
        $this->assertSame(1, Expense::where('name', 'Spectrum')->count());
        $this->assertCount(1, $report->review['Changed in Bonsai since the last import (not imported again: update it here by hand)']);
        $this->assertGreaterThan(0, $report->counts['Expenses whose project or client was renamed in Bonsai (no change here)']);
        $this->assertStringContainsString('Columbia Gas', $report->review['Gone from Bonsai since the last import (still here: delete it if it was deleted)'][0]);

        $this->assertArrayNotHasKey('Paid in Bonsai since the last import', $again->counts);
        $this->assertArrayNotHasKey('Changed in Bonsai since the last import (not imported again: update it here by hand)', $again->review);
        $this->assertSame($expenses + 1, Expense::count());
        $this->assertSame(1, Payment::where('invoice_id', $open->id)->count());
    }

    // Paid late by card: $50 + a $0.75 late fee, and a $1.52 surcharge that
    // covers Bonsai's fee.
    public function test_a_late_fee_paid_by_card_is_kept_apart_from_the_surcharge(): void
    {
        $this->import();
        $open = Invoice::where('status', 'sent')->sole();
        [$exp, $csv, $items] = $this->later(
            fn ($c) => str_replace(
                'outstanding,50.0,50.0,0.0,0.0,0.0,0.0,1.5,true,"",USD,2026-09-30,2026-10-30,""',
                'paid,50.0,0,0.0,0.0,52.27,50.75,1.5,true,credit_card,USD,2026-09-30,2026-10-30,2026-12-02 15:00:00 UTC',
                $c,
            ),
            fn ($c) => $c,
        );
        try {
            app(BonsaiImport::class)->withCatchUp()->run($exp, $csv, $items, '2025-01-01', true);
        } finally {
            @unlink($exp);
            @unlink($csv);
        }

        $payment = $open->payments()->sole();
        $this->assertEqualsWithDelta(0.75, (float) $payment->late_fee, 0.001);
        $this->assertEqualsWithDelta(1.52, (float) $payment->surcharge_amount, 0.001);
        $this->assertEqualsWithDelta(1.52, (float) $payment->stripe_fee, 0.001);
    }

    public function test_catching_up_lists_an_open_invoice_bonsai_no_longer_has(): void
    {
        $this->import();

        [$exp, $csv, $items] = $this->later(
            fn ($c) => preg_replace('/^outstanding,.*\n/m', '', $c),
            fn ($c) => $c,
        );
        try {
            $report = app(BonsaiImport::class)->withCatchUp()->run($exp, $csv, $items, '2025-01-01', true);
        } finally {
            @unlink($exp);
            @unlink($csv);
        }

        $this->assertCount(1, $report->review['Open here, but no longer outstanding in Bonsai (deleted or voided there?)']);
        $this->assertSame('sent', Invoice::where('collecting_in_bonsai', true)->sole()->status);
    }

    public function test_a_reused_invoice_number_keeps_it_as_a_reference(): void
    {
        $this->import();

        $second = Invoice::where('legacy_number', '1002-1')->sole();
        // At the top of Bonsai's range, clear of the numbers it goes on to use.
        $this->assertSame(1999, $second->invoice_number);
        $this->assertSame('sent', $second->status);
    }

    public function test_the_ledger_splits_revenue_by_line_with_fees_surcharges_and_late_fees(): void
    {
        $this->import();

        $this->assertSame(-26000, $this->balance('ad_management_revenue'), 'time on an ad invoice');
        $this->assertSame(-50000, $this->balance('client_media_revenue'));
        $this->assertSame(-25000, $this->balance('printing_revenue'));
        $this->assertSame(-10000, $this->balance('hosting_revenue'));
        $this->assertSame(-300, $this->balance('surcharge_income'));
        $this->assertSame(300, $this->balance('merchant_fees'));
        $this->assertSame(-1000, $this->balance('late_fee_income'));
        $this->assertSame(102000 + 10000 - 8000 - 775 - 100000, $this->balance('checking'));
        $this->assertSame(-500000, $this->balance('payroll_clearing'), 'until the bank pays it out');
        $this->assertSame(-(50000 + 12000 + 20000 + 53870 + 14870), $this->balance('capital_one_card'));
    }

    public function test_running_again_skips_what_is_already_in(): void
    {
        $this->import();
        $counts = [Company::count(), Expense::count(), Invoice::count(), Payment::count(), JournalEntry::count()];

        $report = $this->import();

        $this->assertSame($counts, [Company::count(), Expense::count(), Invoice::count(), Payment::count(), JournalEntry::count()]);
        $this->assertSame(10, $report->counts['Expenses already imported (skipped)'], 'seven expenses, the sales tax payment, the draw, the one paid personally');
        $this->assertSame(3, $report->counts['Invoices already imported (skipped)']);
    }

    public function test_opening_balances_and_card_payments_from_the_bank_check_against_its_balance(): void
    {
        $dir = base_path('tests/Fixtures/bonsai');
        $report = app(BonsaiImport::class)->run("{$dir}/expenses.csv", "{$dir}/invoices.csv", "{$dir}/items.jsonl", '2025-01-01', true, "{$dir}/bank.csv", ['checking' => '200000.00', 'shareholder_note_payable' => '200000.00']);

        $this->assertSame(2, $report->counts['Opening balances']);
        $this->assertSame(1, $report->counts['Card payments from checking (transfers)']);
        $this->assertSame(['2024-12-31'], JournalEntry::where('memo', 'like', 'Opening balance%')->get()->map(fn ($e) => $e->entry_date->toDateString())->unique()->values()->all());
        // The $200,000 the shareholders put in is a note payable (CPA), so
        // nothing is left in Opening Balance Equity.
        $this->assertSame(-20000000, $this->balance('shareholder_note_payable'));
        $this->assertSame(0, $this->balance('opening_balance_equity'));
        $this->assertSame(-(50000 + 12000 + 20000 + 53870 + 14870) + 100000, $this->balance('capital_one_card'));
        $this->assertStringContainsString('2025-03-26  bank $1,234.56', implode("\n", $report->ledger));
    }

    public function test_vendor_refunds_on_the_card_statement_come_in_and_net_charges_are_put_back(): void
    {
        $dir = sys_get_temp_dir().'/bonsai-card-credits-'.uniqid();
        mkdir($dir);
        $header = 'date,name,currency,amount_after_tax,tax_rate,amount_pre_tax,markup_percentage,sales_price,project,member,client,notes,tags,receipt,billable';
        file_put_contents("{$dir}/expenses.csv", implode("\n", [
            $header,
            // Entered net of the sales tax Moo gives back...
            '2025-10-10,MOO PRINT,USD,337.75,0,337.75,0.0,337.75,"","","","",Professional Services,"",false',
            // ...and at the full charge, its refund never entered.
            '2025-01-14,MOO PRINT,USD,213.08,0,213.08,0.0,213.08,"","","","",Professional Services,"",false',
        ])."\n");
        file_put_contents("{$dir}/card.csv", implode("\n", [
            'Transaction Date,Posted Date,Card No.,Description,Category,Debit,Credit',
            '2025-10-09,2025-10-10,7790,MOO PRINT,Other Services,360.55,',
            '2025-10-14,2025-10-15,7790,MOO PRINT,Other Services,,22.80',
            '2025-01-13,2025-01-14,7790,MOO PRINT,Other Services,213.08,',
            '2025-01-14,2025-01-15,7790,MOO PRINT,Other Services,,15.33',
            '2025-10-20,2025-10-20,7790,CAPITAL ONE ONLINE PYMT,Payment/Credit,,500.00',
        ])."\n");

        // The usual invoices (they're paid into checking, not the card).
        $fixtures = base_path('tests/Fixtures/bonsai');
        $report = app(BonsaiImport::class)->run("{$dir}/expenses.csv", "{$fixtures}/invoices.csv", "{$fixtures}/items.jsonl", '2025-01-01', true, null, [], ["{$dir}/card.csv"]);

        $this->assertSame(2, $report->counts['Card refunds and credits (from the card statement)'], 'not the card payment');
        $printing = ExpenseCategory::where('name', 'Printing')->value('id');
        $moo = Expense::where('name', 'MOO PRINT')->orderBy('date')->get();
        $this->assertSame(['213.08', '-15.33', '360.55', '-22.80'], $moo->pluck('amount')->all());
        $this->assertSame([$printing], $moo->pluck('category_id')->unique()->values()->all(), 'refunds go where the charge went');
        $this->assertCount(1, $report->review['Charge entered net of a refund, put back to the card charge']);
        // The card in the ledger matches its statement: charges less refunds.
        $this->assertSame(-(21308 - 1533 + 36055 - 2280), $this->balance('capital_one_card'));
        $this->assertArrayNotHasKey("On the card's statement, not in the ledger", array_filter($report->review, fn ($rows) => collect($rows)->contains(fn ($r) => str_contains($r, 'MOO'))));
    }

    public function test_the_statements_are_matched_and_an_expense_the_bank_paid_moves_to_checking(): void
    {
        $dir = base_path('tests/Fixtures/bonsai');
        $report = app(BonsaiImport::class)->run("{$dir}/expenses.csv", "{$dir}/invoices.csv", "{$dir}/items.jsonl", '2025-01-01', true, "{$dir}/checking.csv", [], ["{$dir}/card.csv"]);

        $this->assertSame('checking', Expense::firstWhere('name', 'Spectrum')->paidFrom->system_key, 'the bank paid it, though Bonsai put it on the card');
        $this->assertCount(1, $report->review['Moved to paid from checking (the bank paid it, not the card)']);
        $this->assertSame(0, JournalEntry::whereNotNull('reverses_entry_id')->count(), 'posted again from scratch, not reversed');
        $this->assertSame(-(50000 + 20000 + 53870 + 14870) + 100000, $this->balance('capital_one_card'));

        $this->assertSame(3, $report->counts['Statement rows matched to the ledger (the card)']);
        $this->assertStringContainsString('AMEX', implode("\n", $report->review["On checking's statement, not in the ledger"]));
        $this->assertStringContainsString('NETLIFY', implode("\n", $report->review["On the card's statement, not in the ledger"]));
        $this->assertArrayNotHasKey('In the ledger for the card, not on its statement', $report->review, 'Adobe and Squarespace are after the statements end');
    }

    public function test_a_pay_run_is_settled_in_payroll_clearing_with_the_health_deduction(): void
    {
        $dir = base_path('tests/Fixtures/bonsai');
        $report = app(BonsaiImport::class)->run("{$dir}/expenses.csv", "{$dir}/invoices.csv", "{$dir}/items.jsonl", '2025-01-01', true, "{$dir}/checking.csv");

        $this->assertSame(2, $report->counts['Payroll debits from checking (to Payroll Clearing)'], 'Data Service and American Funds');
        $this->assertSame(['2025-03-12  Bonsai $5,000.00, bank $4,950.00, health deduction $50.00'], $report->review["Pay runs: employees' health deduction (Bonsai less the bank)"]);
        $this->assertSame(0, $this->balance('payroll_clearing'));
        $this->assertSame(450000 - 5000, Account::where('name', 'Health & Life Insurance')->sole()->netDebitCents());
    }

    public function test_the_command_needs_its_files(): void
    {
        $this->artisan('bonsai:import --expenses=/nope.csv')->assertFailed();
    }

    // Laravel Cloud has no files of its own: the exports go to the private
    // bucket and --disk reads them from there, report saved alongside.
    public function test_the_files_can_come_from_a_storage_disk(): void
    {
        Storage::fake('private');
        $dir = base_path('tests/Fixtures/bonsai');
        foreach (['expenses.csv', 'invoices.csv', 'items.jsonl', 'checking.csv', 'card.csv'] as $file) {
            Storage::disk('private')->put("bonsai/{$file}", file_get_contents("{$dir}/{$file}"));
        }

        $this->artisan('bonsai:import', [
            '--disk' => 'private',
            '--expenses' => 'bonsai/expenses.csv',
            '--invoices' => 'bonsai/invoices.csv',
            '--items' => 'bonsai/items.jsonl',
            '--bank' => 'bonsai/checking.csv',
            '--card' => ['bonsai/card.csv'],
            '--force' => true,
        ])->expectsOutputToContain('on the private disk')->assertSuccessful();

        $this->assertSame(1, Company::count());
        $this->assertCount(1, Storage::disk('private')->files('bonsai-import'));
        $this->artisan('bonsai:import', ['--disk' => 'private', '--expenses' => 'bonsai/missing.csv', '--invoices' => 'bonsai/invoices.csv', '--items' => 'bonsai/items.jsonl'])->assertFailed();
    }

    // The receipts saved from Bonsai go onto their expenses, by the Bonsai
    // expense id in each row's receipt link, in place of that link.
    public function test_saved_receipts_are_attached_to_their_expenses(): void
    {
        config(['filesystems.private_disk' => 'private']);
        Storage::fake('private');
        $dir = base_path('tests/Fixtures/bonsai');
        $args = ['--expenses' => "{$dir}/expenses.csv", '--invoices' => "{$dir}/invoices.csv", '--items' => "{$dir}/items.jsonl", '--receipts' => "{$dir}/receipts"];

        $this->artisan('bonsai:import', $args)->assertSuccessful();
        $this->assertSame([], Storage::disk('private')->files('expense-receipts'), 'a dry run stores no receipts');

        $this->artisan('bonsai:import', [...$args, '--force' => true])->assertSuccessful();

        $printing = Expense::firstWhere('name', 'GOTPRINT.COM');
        $this->assertSame('gotprint-invoice.pdf', $printing->receipt_filename);
        Storage::disk('private')->assertExists($printing->receipt_path);
        $this->assertStringNotContainsString('Bonsai receipt', (string) $printing->notes);
        $this->assertStringContainsString('Bonsai receipt: https://app.hellobonsai.com/expenses/2/receipt', Expense::firstWhere('name', 'Spectrum')->notes, 'no saved file: the link stays');
        $this->assertCount(1, Storage::disk('private')->files('expense-receipts'));
    }

    // Once expenses come from the bank feed and the team, a catch-up reads
    // no expense export: it records Bonsai's invoice payments and leaves
    // expenses alone (nothing new, nothing listed as gone).
    public function test_catching_up_without_expenses_records_payments_only(): void
    {
        $this->import();
        $open = Invoice::where('status', 'sent')->sole();
        $expenses = Expense::count();
        $dir = base_path('tests/Fixtures/bonsai');
        [$exp, $csv] = $this->later(
            fn ($c) => str_replace(
                'outstanding,50.0,50.0,0.0,0.0,0.0,0.0,1.5,true,"",USD,2026-09-30,2026-10-30,""',
                'paid,50.0,0,0.0,0.0,51.5,49.75,1.5,true,credit_card,USD,2026-09-30,2026-10-30,2026-12-02 15:00:00 UTC',
                $c,
            ),
            fn ($c) => $c,
        );

        try {
            $this->artisan('bonsai:import', ['--invoices' => $csv, '--items' => "{$dir}/items.jsonl", '--force' => true])
                ->expectsOutputToContain('--expenses needs a readable file')->assertFailed();

            $this->artisan('bonsai:import', ['--invoices' => $csv, '--items' => "{$dir}/items.jsonl", '--catch-up' => true, '--force' => true])
                ->expectsOutputToContain('invoice payments only')->assertSuccessful();
            $report = app(BonsaiImport::class)->withCatchUp()->run(null, $csv, "{$dir}/items.jsonl", '2025-01-01', false);
        } finally {
            @unlink($exp);
            @unlink($csv);
        }

        $this->assertSame('paid', $open->fresh()->status);
        $this->assertSame(1, $open->payments()->count());
        $this->assertSame($expenses, Expense::count());
        $this->assertArrayNotHasKey('Gone from Bonsai since the last import (still here: delete it if it was deleted)', $report->review);
        $this->assertArrayNotHasKey('Expenses already imported (skipped)', $report->counts);
    }

    // An expense edited in Bonsai, caught up, then edited again is known
    // under both its old rows: matched once, and never also listed as gone.
    public function test_an_expense_edited_twice_is_not_listed_as_gone(): void
    {
        $this->import();
        $expenses = Expense::count();
        $dir = base_path('tests/Fixtures/bonsai');
        $spectrum = '2025-03-05,Spectrum,USD,120.0,0,120.0,0.0,"","","","",""';
        $runs = [];
        foreach (['First note', 'Second note'] as $note) {
            $exp = tempnam(sys_get_temp_dir(), 'expenses-');
            file_put_contents($exp, str_replace($spectrum, substr($spectrum, 0, -2)."\"{$note}\"", file_get_contents("{$dir}/expenses.csv")));
            $runs[] = app(BonsaiImport::class)->withCatchUp()->run($exp, "{$dir}/invoices.csv", "{$dir}/items.jsonl", '2025-01-01', true);
            @unlink($exp);
        }

        $gone = 'Gone from Bonsai since the last import (still here: delete it if it was deleted)';
        $this->assertArrayNotHasKey($gone, $runs[1]->review);
        $this->assertCount(1, $runs[1]->review['Changed in Bonsai since the last import (not imported again: update it here by hand)']);
        $this->assertSame($expenses, Expense::count());
    }

    // Catching up, a receipt saved since goes onto the expense imported
    // without it: one whose file wasn't downloaded then, or one Bonsai only
    // had a receipt for later (its row edited). No second copy either way.
    public function test_catching_up_attaches_receipts_to_expenses_already_imported(): void
    {
        config(['filesystems.private_disk' => 'private']);
        Storage::fake('private');
        $dir = base_path('tests/Fixtures/bonsai');
        $link = 'https://app.hellobonsai.com/expenses/4/receipt';
        $args = ['--expenses' => "{$dir}/expenses.csv", '--invoices' => "{$dir}/invoices.csv", '--items' => "{$dir}/items.jsonl"];

        // Imported with no saved receipts: the link stays in the notes.
        $this->artisan('bonsai:import', [...$args, '--force' => true])->assertSuccessful();
        $printing = Expense::firstWhere('name', 'GOTPRINT.COM');
        $this->assertNull($printing->receipt_path);
        $this->assertStringContainsString("Bonsai receipt: {$link}", $printing->notes);
        $expenses = Expense::count();

        $this->artisan('bonsai:import', [...$args, '--receipts' => "{$dir}/receipts", '--catch-up' => true])->assertSuccessful();
        $this->assertNull($printing->fresh()->receipt_path, 'a dry run attaches nothing');

        $this->artisan('bonsai:import', [...$args, '--receipts' => "{$dir}/receipts", '--catch-up' => true, '--force' => true])->assertSuccessful();
        $printing->refresh();
        $this->assertSame('gotprint-invoice.pdf', $printing->receipt_filename);
        Storage::disk('private')->assertExists($printing->receipt_path);
        $this->assertStringNotContainsString('Bonsai receipt', (string) $printing->notes);
        $this->assertSame($expenses, Expense::count());

        // Again: it has its receipt now, so nothing more is stored.
        $this->artisan('bonsai:import', [...$args, '--receipts' => "{$dir}/receipts", '--catch-up' => true, '--force' => true])->assertSuccessful();
        $this->assertCount(1, Storage::disk('private')->files('expense-receipts'));
    }

    public function test_catching_up_attaches_a_receipt_added_in_bonsai_since(): void
    {
        config(['filesystems.private_disk' => 'private']);
        Storage::fake('private');
        $dir = base_path('tests/Fixtures/bonsai');
        $link = 'https://app.hellobonsai.com/expenses/4/receipt';
        $before = tempnam(sys_get_temp_dir(), 'expenses-');
        file_put_contents($before, str_replace("Subcontractors,{$link},true", 'Subcontractors,"",true', file_get_contents("{$dir}/expenses.csv")));
        $args = ['--invoices' => "{$dir}/invoices.csv", '--items' => "{$dir}/items.jsonl"];

        $this->artisan('bonsai:import', [...$args, '--expenses' => $before, '--force' => true])->assertSuccessful();
        $printing = Expense::firstWhere('name', 'GOTPRINT.COM');
        $this->assertNull($printing->receipt_path);
        $expenses = Expense::count();

        $this->artisan('bonsai:import', [...$args, '--expenses' => "{$dir}/expenses.csv", '--receipts' => "{$dir}/receipts", '--catch-up' => true, '--force' => true])->assertSuccessful();
        $this->assertSame('gotprint-invoice.pdf', $printing->fresh()->receipt_filename);
        $this->assertSame($expenses, Expense::count());
    }

    public function test_receipts_can_come_from_a_storage_disk(): void
    {
        config(['filesystems.private_disk' => 'private']);
        Storage::fake('private');
        $dir = base_path('tests/Fixtures/bonsai');
        Storage::disk('private')->put('bonsai/receipts/4.pdf', file_get_contents("{$dir}/receipts/4.pdf"));
        foreach (['expenses.csv', 'invoices.csv', 'items.jsonl'] as $file) {
            Storage::disk('private')->put("bonsai/{$file}", file_get_contents("{$dir}/{$file}"));
        }

        $this->artisan('bonsai:import', [
            '--disk' => 'private', '--expenses' => 'bonsai/expenses.csv', '--invoices' => 'bonsai/invoices.csv',
            '--items' => 'bonsai/items.jsonl', '--receipts' => 'bonsai/receipts', '--force' => true,
        ])->assertSuccessful();

        $printing = Expense::firstWhere('name', 'GOTPRINT.COM');
        $this->assertSame('4.pdf', $printing->receipt_filename, 'no manifest: the file\'s own name');
        $this->assertSame(Storage::disk('private')->get('bonsai/receipts/4.pdf'), Storage::disk('private')->get($printing->receipt_path));
    }
}
